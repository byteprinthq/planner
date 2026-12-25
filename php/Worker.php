<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Contracts\Backups\InitiatesBackups;
use Pterodactyl\Contracts\Servers\SendsServerCommands;
use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;
use Throwable;

/**
 * Carries a planned work out.
 *
 * One process at a time works on one plan: it holds a lock that is free again when it dies. Before anything is sent to a server that cannot be taken
 * back, "sending" is written down. Whoever finds it afterwards knows that nobody can say whether it arrived, and looks first instead of sending it
 * again. So a step happens once, whatever dies in between.
 */
final class Worker
{
    /** Seconds one turn may take. Short, because whoever presses a button waits for it. */
    private const int BUDGET = 15;

    /** Held for so long, whoever planned it is reminded once. */
    public const int FORGOTTEN = 86400;

    /** Later than this it does not begin by itself: people were told another time. */
    public const int LATE = 1800;

    /** How long things may take before a person has to look, in seconds. */
    private const array PATIENCE = ['stop' => 600, 'start' => 900, 'restart' => 900, 'check' => 900, 'backup' => 6 * 3600];

    /** A machine that starts anew is away for some minutes. */
    private const int SILENT = 900;

    /** So long a server has to stay up before it counts. */
    public const int STAYS = 60;

    private const array NEEDS = ['command' => 'control.console', 'backup' => 'backup.create', 'stop' => 'control.stop', 'start' => 'control.start', 'restart' => 'control.restart'];

    /** @return int|null seconds until it has to be looked at again; null: not until somebody or the clock says so */
    public static function turn(int $id): ?int
    {
        try {
            return Lock::hold("work:$id", function () use ($id): ?int {
                $until = time() + self::BUDGET;
                do {
                    $work = Work::query()->find($id);
                    if ($work?->status === 'planned') {
                        if (! Bell::ring($work)) {
                            return null;
                        }
                        $work->refresh();
                    }
                    if ($work === null || ! in_array($work->status, ['running', 'stopping'], true)) {
                        return null;
                    }
                    if ($work->cancel && $work->status === 'running') {
                        Work::query()->whereKey($id)->update(['status' => 'stopping']);
                        $work->status = 'stopping';
                    }
                    // If this process dies, the clock takes the work up after this.
                    Work::query()->whereKey($id)->update(['wake_at' => time() + 90]);
                    $wait = $work->status === 'stopping' ? self::back($work, $until) : self::round($work, $until);
                } while ($wait !== null && $wait <= 3 && time() + $wait < $until && sleep($wait) === 0);

                return $wait;
            });
        } catch (Refused) {
            // Somebody else is at it.
            return 10;
        }
    }

    /** One look at all servers of the work. */
    private static function round(Work $work, int $until): ?int
    {
        self::quiet($work);
        $steps = $work->steps;
        $parts = $work->parts();
        $servers = self::servers($work, $parts->filter->live());
        $user = $work->user();

        $busy = $parts->where('status', 'busy');
        $look = $busy->filter(fn (Part $part): bool => in_array($steps[$part->step]['type'], ['stop', 'start', 'restart', 'check'], true) || isset($part->data['sending']))->map(fn (Part $part): ?Server => $servers->get($part->server_id))->filter();
        $states = Nodes::states($look->keyBy('id')->all());
        foreach ($busy as $part) {
            $server = $servers->get($part->server_id);
            $server === null ? self::gone($part) : self::go($work, $part, $server, $steps[$part->step], $states[$part->server_id] ?? null);
            $part->save();
        }

        // Who may begin the next step?
        $ready = $parts->where('status', 'ready');
        foreach ($ready->filter(fn (Part $part): bool => $part->step >= count($steps)) as $part) {
            $part->status = 'done';
            $part->save();
        }
        $live = $parts->filter->live();
        $first = $live->min('step');
        $turn = $work->pace === 'each' ? $live->take(1) : $live->where('step', $first);
        $running = $live->where('status', 'busy')->countBy('node_id')->all();
        $begin = $turn->where('status', 'ready');
        // Everybody has arrived at a step that waits for a person.
        if ($begin->isNotEmpty() && $steps[$first]['type'] === 'hold' && $live->every(fn (Part $part): bool => $part->step === $first && $part->status === 'ready')) {
            return self::hold($work, 'wait');
        }
        $begin = $begin->filter(fn (Part $part): bool => $steps[$part->step]['type'] !== 'hold');
        $more = false;
        $asks = $begin->filter(fn (Part $part): bool => in_array($steps[$part->step]['type'], ['stop', 'start', 'restart'], true));
        $states = $asks->isEmpty() ? [] : Nodes::states($asks->map(fn (Part $part): ?Server => $servers->get($part->server_id))->filter()->keyBy('id')->all());
        foreach ($begin as $part) {
            if (time() >= $until || self::stopped($work->id)) {
                $more = true;
                break;
            }
            $server = $servers->get($part->server_id);
            if ($server === null) {
                self::gone($part);
                $part->save();
                $more = true;

                continue;
            }
            // How many at once counts for each machine, and only for what keeps it busy.
            $heavy = in_array($steps[$part->step]['type'], Series::HEAVY, true);
            if ($heavy && ($running[$part->node_id] ?? 0) >= $work->at_once) {
                continue;
            }
            $running[$part->node_id] = ($running[$part->node_id] ?? 0) + ($heavy ? 1 : 0);
            self::begin($work, $part, $server, $user, $steps[$part->step], $states[$part->server_id] ?? null);
            $part->save();
        }

        $live = $work->parts()->filter->live();
        if ($live->isEmpty()) {
            self::finish($work);

            return null;
        }
        $held = $live->where('status', 'held');
        $first = $live->min('step');
        $waits = $work->pace === 'each' ? $live->take(1) : $live->where('step', $first);
        if ($live->where('status', 'busy')->isEmpty() && $waits->where('status', 'ready')->isEmpty() && $held->isNotEmpty()) {
            return self::hold($work, 'trouble');
        }
        $quick = $more || $live->where('status', 'ready')->isNotEmpty() || $live->where('status', 'busy')->contains(fn (Part $part): bool => in_array($steps[$part->step]['type'], ['stop', 'start', 'restart', 'command'], true));

        return $quick ? 3 : 15;
    }

    /** The first moment of a step. */
    private static function begin(Work $work, Part $part, Server $server, mixed $user, array $step, ?array $state): void
    {
        $part->fill(['status' => 'busy', 'note' => null, 'data' => array_intersect_key($part->data, ['was_on' => 1, 'off' => 1]) + ['since' => time()]]);
        if (($why = self::hindered($work, $server, $user, $step)) !== null) {
            $part->hold($step['type'], $why);

            return;
        }
        if (in_array($step['type'], ['stop', 'start', 'restart'], true) && $state === null) {
            // Asked again in go(), with patience.
            return;
        }
        self::act($work, $part, $server, $step, $state);
    }

    private static function act(Work $work, Part $part, Server $server, array $step, ?array $state): void
    {
        $on = $state !== null && in_array($state['state'], ['running', 'starting'], true);
        switch ($step['type']) {
            case 'command':
                self::send($part, $step['type'], fn () => app(SendsServerCommands::class)->send($server, $step['text'])) && $part->next('command');
                break;
            case 'backup':
                self::send($part, 'backup', function () use ($work, $part, $server): void {
                    $part->put('backup', app(InitiatesBackups::class)->setIgnoredFiles([])->initiate($server, self::name($work, $part))->uuid);
                });
                break;
            case 'stop':
                if (! $on && $state['state'] !== 'stopping') {
                    // It was off before we came, so it stays off.
                    $part->put('was_on', $part->data['was_on'] ?? false);
                    $part->next('stop', 'was_off');
                    break;
                }
                $part->put('was_on', true);
                $part->put('off', true);
                self::send($part, 'stop', fn () => app(SendsServerPower::class)->send($server, 'stop'));
                break;
            case 'start':
                if (($part->data['was_on'] ?? true) === false) {
                    $part->next('start', 'was_off');
                } elseif ($on) {
                    $part->put('off', null);
                    $part->put('sent', time() - 5);
                } else {
                    self::send($part, 'start', fn () => app(SendsServerPower::class)->send($server, 'start'));
                }
                break;
            case 'restart':
                if (! $on) {
                    $part->put('was_on', $part->data['was_on'] ?? false);
                    $part->next('restart', 'was_off');
                    break;
                }
                self::send($part, 'restart', fn () => app(SendsServerPower::class)->send($server, 'restart'));
                break;
            default:
                // Waiting and looking need nothing to begin with.
        }
    }

    /** A step that has begun: is it over? */
    private static function go(Work $work, Part $part, Server $server, array $step, ?array $state): void
    {
        $data = $part->data;
        $since = $data['since'] ?? time();
        $sent = $data['sent'] ?? null;
        $type = $step['type'];
        if ($type === 'wait') {
            time() >= $since + $step['minutes'] * 60 && $part->next('wait');

            return;
        }
        if (isset($data['sending']) && $sent === null) {
            self::recover($work, $part, $server, $step, $state);

            return;
        }
        if ($type === 'backup') {
            self::backup($part, $since);

            return;
        }
        if ($state === null) {
            $silent = $data['silent'] ?? time();
            $part->put('silent', $silent);
            time() - $silent > self::SILENT && $part->hold($type, 'node');

            return;
        }
        $part->put('silent', null);
        if ($sent === null && $type !== 'check') {
            // The machine did not answer when the step began. Now it does.
            self::late($work, $part, $server, $step, $state);

            return;
        }
        // The time a machine was away does not count against the server.
        if (time() - max($since, $sent ?? 0) > self::PATIENCE[$type]) {
            $part->hold($type, match ($type) {
                'stop' => 'stays_on',
                'check' => $state['state'] === 'running' ? 'unsteady' : 'down',
                default => 'down',
            });

            return;
        }
        if ($type === 'stop') {
            $state['state'] === 'offline' && $part->next('stop');

            return;
        }
        if ($type === 'check') {
            if (($part->data['was_on'] ?? true) === false) {
                $part->next('check', 'was_off');
            } elseif ($state['state'] === 'running' && $state['uptime'] >= self::STAYS) {
                $part->next('check');
            } elseif ($state['state'] === 'offline' && time() - $since > 120) {
                $part->hold('check', 'down');
            }

            return;
        }
        // It runs, and it began to run after we said so.
        if ($state['state'] === 'running' && ($type === 'start' || $state['uptime'] <= time() - $sent + 5)) {
            $part->put('off', null);
            $part->next($type);
        } elseif ($state['state'] === 'offline' && time() - $sent > ($type === 'start' ? 45 : 120)) {
            // It was told to start and is off: it fell over, or its machine refused.
            $part->hold($type, 'down');
        }
    }

    /** Writes down that something is about to be sent, then sends it. */
    private static function send(Part $part, string $does, callable $do): bool
    {
        $part->put('sending', true);
        $part->save();
        try {
            $do();
        } catch (Throwable $problem) {
            [$note] = Watch::why($problem);
            // Without an answer nobody knows whether it arrived. A clear no is a no.
            if ($does === 'command' && $problem instanceof DaemonConnectionException && $problem->getStatusCode() === 504) {
                $note = 'unsure';
            }
            $part->hold($does, $note === 'refused' || $note === 'error' ? 'refused' : $note);
            $part->put('sending', null);
            $note === 'error' && report($problem);

            return false;
        }
        $part->put('sending', null);
        $part->put('sent', time());

        return true;
    }

    /** Whoever sent it died before it could write down how it went. */
    private static function recover(Work $work, Part $part, Server $server, array $step, ?array $state): void
    {
        if ($step['type'] === 'command') {
            // It may have been carried out, and twice could do harm.
            $part->hold('command', 'unsure');

            return;
        }
        if ($step['type'] === 'backup') {
            $made = Backup::query()->where('server_id', $server->id)->where('name', self::name($work, $part))->latest('id')->value('uuid');
            if ($made !== null) {
                $part->put('backup', $made);
                $part->put('sending', null);
                $part->put('sent', time());

                return;
            }
        }
        if ($state === null && $step['type'] !== 'backup') {
            $silent = $part->data['silent'] ?? time();
            $part->put('silent', $silent);
            time() - $silent > self::SILENT && $part->hold($step['type'], 'node');

            return;
        }
        $part->put('silent', null);
        $part->put('sending', null);
        if ($step['type'] === 'restart' && in_array($state['state'], ['running', 'starting', 'stopping'], true) && ($state['state'] !== 'running' || $state['uptime'] <= time() - ($part->data['since'] ?? 0) + 5)) {
            $part->put('sent', $part->data['since']);

            return;
        }
        if ($step['type'] === 'stop' && $state['state'] === 'offline') {
            $part->next('stop');

            return;
        }
        self::late($work, $part, $server, $step, $state);
    }

    /** Something is sent some time after the step began. Rights can have gone in between, so they are asked for again. */
    private static function late(Work $work, Part $part, Server $server, array $step, ?array $state): void
    {
        $why = self::hindered($work, $server, $work->user(), $step);
        $why === null ? self::act($work, $part, $server, $step, $state) : $part->hold($step['type'], $why);
    }

    private static function name(Work $work, Part $part): string
    {
        return mb_substr($work->title, 0, 60)." (#$work->id.$part->step)";
    }

    private static function backup(Part $part, int $since): void
    {
        $backup = DB::table('backups')->where('uuid', $part->data['backup'] ?? '')->first(['completed_at', 'is_successful', 'deleted_at']);
        if ($backup === null || $backup->deleted_at !== null) {
            $part->hold('backup', 'backup');
        } elseif ($backup->completed_at !== null) {
            $backup->is_successful ? $part->next('backup') : $part->hold('backup', 'backup');
        } elseif (time() - $since > self::PATIENCE['backup']) {
            $part->hold('backup', 'slow');
        }
    }

    /** Why nothing may be done to this server right now. */
    public static function hindered(Work $work, Server $server, mixed $user, array $step): ?string
    {
        if ($server->status !== null || $server->transfer !== null) {
            return 'busy';
        }
        if ($work->server_id === null) {
            return $user !== null && Guard::steers($user) ? null : 'rights';
        }
        if (! Allowed::open($server)) {
            return 'closed';
        }
        $right = self::NEEDS[$step['type']] ?? null;

        return $user !== null && $user->can('ext.planner.work', $server) && ($right === null || $user->can($right, $server)) ? null : 'rights';
    }

    private static function gone(Part $part): void
    {
        $part->fill(['status' => 'out', 'note' => 'gone']);
    }

    private static function stopped(int $id): bool
    {
        return (bool) Work::query()->whereKey($id)->value('cancel');
    }

    /** @return \Illuminate\Support\Collection<int, Server> */
    private static function servers(Work $work, mixed $parts): mixed
    {
        return Server::query()->with(['node', 'transfer'])->whereIn('id', $parts->pluck('server_id')->all())->get()->keyBy('id');
    }

    private static function hold(Work $work, string $note): null
    {
        // Only when nobody has called it off in the meantime.
        $held = Work::query()->whereKey($work->id)->where('status', 'running')->where('cancel', false)->update(['status' => 'held', 'note' => $note, 'wake_at' => time() + self::FORGOTTEN]);
        if ($held === 1) {
            Tell::trouble($work->refresh());
        } else {
            Work::query()->whereKey($work->id)->where('status', 'running')->update(['status' => 'stopping', 'wake_at' => time()]);
            Clock::next($work->id);
        }

        return null;
    }

    private static function finish(Work $work): void
    {
        if (Work::query()->whereKey($work->id)->where('status', $work->status)->update(['status' => $work->status === 'stopping' ? 'cancelled' : 'done', 'note' => null, 'ended_at' => time(), 'wake_at' => null]) === 1) {
            Tell::over($work->refresh());
        }
    }

    /** Called off: what this work has stopped is started again, everything else stays as it is. */
    private static function back(Work $work, int $until): ?int
    {
        $parts = $work->parts()->filter->live();
        $servers = self::servers($work, $parts);
        foreach ($parts->where('back', false) as $part) {
            ($part->data['off'] ?? false) === true ? $part->fill(['back' => true, 'status' => 'ready', 'note' => null, 'data' => ['was_on' => true, 'off' => true, 'since' => time()]]) : $part->fill(['status' => 'out', 'note' => 'off']);
            $part->save();
        }
        $parts = $parts->filter->live();
        $states = Nodes::states($servers->only($parts->pluck('server_id')->all())->all());
        $busy = $parts->where('status', 'busy')->countBy('node_id')->all();
        $left = 0;
        foreach ($parts as $part) {
            $server = $servers->get($part->server_id);
            $state = $states[$part->server_id] ?? null;
            if ($server === null) {
                self::gone($part);
            } elseif ($state !== null && $state['state'] === 'running') {
                $part->put('off', null);
                $part->note('start', true);
                $part->fill(['status' => 'out', 'note' => 'off']);
            } elseif (time() - $part->data['since'] > self::PATIENCE['start'] || $server->status !== null) {
                $part->note('start', false, $state === null ? 'node' : 'down');
                $part->fill(['status' => 'out', 'note' => $state === null ? 'node' : 'down']);
            } else {
                $left++;
                if ($part->status === 'busy' && isset($part->data['sending'])) {
                    // Starting twice does no harm.
                    $part->status = 'ready';
                }
                if ($part->status === 'ready' && $state !== null && $state['state'] === 'offline' && time() < $until && ($busy[$part->node_id] ?? 0) < $work->at_once) {
                    $busy[$part->node_id] = ($busy[$part->node_id] ?? 0) + 1;
                    $part->status = 'busy';
                    if (! self::send($part, 'start', fn () => app(SendsServerPower::class)->send($server, 'start'))) {
                        $part->fill(['status' => 'out', 'note' => 'down']);
                        $left--;
                    }
                }
            }
            $part->save();
        }
        if ($left === 0) {
            self::finish($work);

            return null;
        }

        return 3;
    }

    /**
     * While the work goes on, the panel's own schedules of its servers wait. Each is moved on to its following time shortly before it is due, so that
     * nothing has to be switched on again afterwards, whatever happens to this work.
     */
    public static function quiet(Work $work): void
    {
        foreach (array_chunk(self::keeps($work), 1000) as $some) {
            // Before it has begun only what is due from its beginning on.
            Skip::due($some, time() + 90, $work->id, $work->status === 'planned' ? $work->start_at - $work->start_at % 60 : 0);
        }
    }

    /** The servers whose schedules a work keeps from running. None without the rights of whoever planned it. @return list<int> */
    public static function keeps(Work $work): array
    {
        if (! $work->quiet) {
            return [];
        }
        $user = $work->user();
        if ($work->server_id === null) {
            $may = $user !== null && Guard::steers($user);
        } else {
            $server = Server::query()->find($work->server_id);
            $may = $user !== null && $server !== null && Allowed::open($server) && $user->can('ext.planner.work', $server) && $user->can('schedule.update', $server);
        }

        return $may ? Part::query()->where('work_id', $work->id)->whereNotIn('status', ['done', 'out'])->pluck('server_id')->map(intval(...))->all() : [];
    }
}
