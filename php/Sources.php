<?php

declare(strict_types=1);

namespace Planner;

use Closure;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionRepository;

/** Everything that runs by itself, from the panel and from the extensions that are there. A question for all servers at once, never one for each. */
final class Sources
{
    /** What takes how long when nothing better is known, in seconds. */
    public const array LENGTH = ['start' => 120, 'stop' => 60, 'restart' => 180, 'backup' => 600, 'update' => 900, 'wipe' => 900];

    /** @var array<int, int> how long the backups of a server took lately */
    private array $backups = [];

    /** @param list<int>|null $servers null: every server of the panel @param Closure(string, int): bool $may */
    private function __construct(private readonly ?array $servers, private readonly Closure $may, private readonly int $from, private readonly int $to) {}

    /** What a person may see of one server. @return list<Series> */
    public static function server(Server $server, User $user, int $from, int $to): array
    {
        $known = [];

        return (new self([$server->id], function (string $right) use ($user, $server, &$known): bool {
            return $known[$right] ??= $user->can($right, $server);
        }, $from, $to))->all();
    }

    /** Everything, for administrators. @param list<int>|null $servers @return list<Series> */
    public static function everywhere(int $from, int $to, ?array $servers = null): array
    {
        return (new self($servers, fn (): bool => true, $from, $to))->all();
    }

    /** @return list<Series> */
    private function all(): array
    {
        $this->backups = self::lengths($this->servers);
        $all = [];
        foreach (['panel' => $this->panel(...), 'planner' => $this->works(...), 'automation' => $this->automation(...), 'backups-plus' => $this->backupsPlus(...), 'rusttools' => $this->rust(...),
            'saves' => $this->saves(...), 'zomboidtools' => $this->zomboid(...), 'terraria' => $this->terraria(...), 'arktools' => $this->ark(...), 'news' => $this->news(...)] as $id => $source) {
            if ($id === 'panel' || $id === 'planner' || self::has($id)) {
                // An extension that has changed its tables costs its own entries, not the calendar.
                array_push($all, ...rescue($source, []));
            }
        }
        $entries = new Entries($this->servers, $this->from, $this->to, $this->may);
        foreach (Event::getListeners('planner.entries') as $listener) {
            rescue(fn () => $listener('planner.entries', [$entries]));
        }

        return [...$all, ...$entries->all()];
    }

    public static function has(string $extension): bool
    {
        return app(ExtensionRepository::class)->enabled()->has($extension);
    }

    /** @param list<int>|null $servers @return array<int, int> seconds by server */
    public static function lengths(?array $servers): array
    {
        $ask = fn (): array => DB::table('backups')->when($servers !== null, fn (Builder $query) => $query->whereIn('server_id', $servers))
            ->where('is_successful', true)->whereNotNull('completed_at')->where('created_at', '>', Timed::stored(time() - 45 * 86400))
            ->groupBy('server_id')->selectRaw('server_id, AVG(TIMESTAMPDIFF(SECOND, created_at, completed_at)) AS took')
            ->pluck('took', 'server_id')->map(fn (mixed $took): int => max(60, min(6 * 3600, (int) $took)))->all();

        return rescue(fn (): array => $servers === null ? cache()->remember('planner:lengths', 600, $ask) : $ask(), [], false);
    }

    /** @return array{int, string, int} */
    private function mark(int $server, string $does, int $after = 0, ?int $takes = null): array
    {
        return [$after, $does, $takes ?? ($does === 'backup' ? $this->backups[$server] ?? self::LENGTH['backup'] : self::LENGTH[$does] ?? 0)];
    }

    private function may(string $right, int $server): bool
    {
        return ($this->may)($right, $server);
    }

    /** Only the lines of the servers it is about. */
    private function rows(string $table, string $column = 'server_id'): Builder
    {
        return DB::table($table)->when($this->servers !== null, fn (Builder $query) => $query->whereIn($column, $this->servers));
    }

    /** What a command of the console comes down to. */
    public static function command(string $text): string
    {
        return preg_match('/^\s*[\/.]?(restart|stop|end|quit|exit|shutdown)\b/i', substr($text, 0, 200), $found) === 1 ? (strtolower($found[1]) === 'restart' ? 'restart' : 'stop') : 'command';
    }

    /** @return list<Series> */
    private function panel(): array
    {
        if ($this->servers !== null && ! $this->may('schedule.read', $this->servers[0] ?? 0)) {
            return [];
        }
        $rows = $this->rows('schedules')->where('is_active', true)->get(['id', 'server_id', 'name', 'cron_minute', 'cron_hour', 'cron_day_of_month', 'cron_month', 'cron_day_of_week', 'next_run_at']);
        $of = fn (Builder $query): Builder => $this->servers === null ? $query : $query->whereIn('schedule_id', $rows->pluck('id')->all());
        $marks = [];
        $after = [];
        foreach ($of(DB::table('tasks'))->orderBy('schedule_id')->orderBy('sequence_id')->selectRaw('schedule_id, action, SUBSTR(payload, 1, 60) AS payload, time_offset')->cursor() as $task) {
            $after[$task->schedule_id] = ($after[$task->schedule_id] ?? 0) + (int) $task->time_offset;
            $marks[$task->schedule_id][] = [$after[$task->schedule_id], match ($task->action) {
                'power' => $task->payload === 'kill' ? 'stop' : $task->payload,
                'command' => self::command($task->payload),
                default => $task->action,
            }];
        }
        $times = $of(DB::table('plnr_times'))->get()->keyBy('schedule_id');
        $zone = Timed::panel();
        $all = [];
        foreach ($rows as $row) {
            // The panel starts nothing for a schedule without tasks.
            if (! isset($marks[$row->id])) {
                continue;
            }
            $cron = "$row->cron_minute $row->cron_hour $row->cron_day_of_month $row->cron_month $row->cron_day_of_week";
            $own = $times->get($row->id);
            $all[] = new Series("s:$row->id", 'panel', $row->server_id, $row->name, array_map(fn (array $mark): array => $this->mark($row->server_id, isset(Series::DOES[$mark[1]]) ? $mark[1] : 'other', $mark[0]), $marks[$row->id]),
                $own !== null && $own->cron === $cron ? json_decode($own->at, true) : ['kind' => 'cron', 'cron' => $cron, 'zone' => $zone], [], Timed::read($row->next_run_at));
        }

        return $all;
    }

    /** @return list<Series> */
    private function works(): array
    {
        $rows = DB::table('plnr_works')->whereIn('status', ['planned', 'running', 'held', 'stopping'])->where('start_at', '<', $this->to)
            ->when($this->servers !== null, fn (Builder $query) => $query->whereExists(fn (Builder $part) => $part->from('plnr_parts')->whereColumn('work_id', 'plnr_works.id')->whereIn('server_id', $this->servers)))
            ->get(['id', 'server_id', 'title', 'start_at', 'minutes']);

        return $rows->map(fn (object $row): Series => new Series("w:$row->id", 'planner', count($this->servers ?? []) === 1 ? $this->servers[0] : (int) $row->server_id, $row->title, [[0, 'work', $row->minutes * 60]], null, [(int) $row->start_at]))->all();
    }

    /** @return list<Series> */
    private function automation(): array
    {
        $crypt = app(Encrypter::class);
        $all = [];
        foreach ($this->rows('automation_rules')->where('on', true)->where('kind', 'time')->whereNotNull('next_at')->get(['id', 'server_id', 'name', 'starts', 'steps', 'next_at']) as $row) {
            if (! $this->may('ext.automation.view', $row->server_id)) {
                continue;
            }
            $at = json_decode($row->starts, true)['at'];
            $after = 0;
            $marks = [];
            foreach (json_decode($crypt->decryptString($row->steps), true) as $step) {
                if ($step['type'] === 'wait') {
                    $after += (int) $step['seconds'];

                    continue;
                }
                $after += (int) ($step['ahead'] ?? 0) * 60;
                $marks[] = $this->mark($row->server_id, match ($step['type']) {
                    'command' => self::command($step['text']),
                    'mail' => 'message',
                    'message', 'start', 'stop', 'restart', 'backup' => $step['type'],
                    default => 'other',
                }, $after);
                // It waits until the backup is there.
                $after += $step['type'] === 'backup' ? end($marks)[2] : 0;
            }
            $all[] = new Series("automation:$row->id", 'automation', $row->server_id, $row->name, $marks, $at, [], Timed::read($row->next_at), 'automation');
        }

        return $all;
    }

    /** @return list<Series> */
    private function backupsPlus(): array
    {
        $rows = DB::table('bakplus_cares')->join('servers', 'servers.uuid', '=', 'bakplus_cares.uuid')->whereNull('bakplus_cares.gone_at')->whereNotNull('bakplus_cares.next_at')
            ->when($this->servers !== null, fn (Builder $query) => $query->whereIn('servers.id', $this->servers))->get(['servers.id', 'bakplus_cares.plan', 'bakplus_cares.next_at']);
        $all = [];
        foreach ($rows as $row) {
            if (! $this->may('ext.backups-plus.view', $row->id)) {
                continue;
            }
            $plan = json_decode((string) $row->plan, true) ?? [];
            $next = Timed::read($row->next_at);
            $zone = $plan['zone'] ?? Timed::panel();
            [$at, $moments] = match ($plan['kind'] ?? 'off') {
                'daily' => [['kind' => 'daily', 'times' => [$plan['at'] ?? '04:00'], 'zone' => $zone], []],
                'weekly' => [['kind' => 'weekly', 'days' => array_map(fn (int $day): int => $day % 7, $plan['days'] ?? [1]), 'times' => [$plan['at'] ?? '04:00'], 'zone' => $zone], []],
                // In step with the one before, not with the clock.
                'hours' => [null, self::steps($next, max(1, (int) ($plan['every'] ?? 6)) * 3600, $this->from, $this->to)],
                default => [null, []],
            };
            $all[] = new Series("backups-plus:$row->id", 'backups-plus', $row->id, null, [$this->mark($row->id, 'backup')], $at, $moments, $next, 'backups-plus');
        }

        return $all;
    }

    /** @return list<int> */
    private static function steps(int $first, int $every, int $from, int $to): array
    {
        $first += max(0, (int) ceil(($from - $first) / $every)) * $every;

        $all = [];
        for ($at = $first; $at < $to; $at += $every) {
            $all[] = $at;
        }

        return $all;
    }

    /** @return list<Series> */
    private function rust(): array
    {
        return $this->wipes('rusttools_plans', 'rusttools', \ToolsforRust\Dates::several(...));
    }

    /** @return list<Series> */
    private function saves(): array
    {
        return $this->wipes('savex_plans', 'saves', \Saves\Dates::several(...));
    }

    /** @param callable(array<string, mixed>, \DateTimeImmutable, int): list<\DateTimeImmutable> $several @return list<Series> */
    private function wipes(string $table, string $extension, callable $several): array
    {
        $all = [];
        foreach ($this->rows($table)->where('on', true)->whereNotNull('next_at')->get(['id', 'server_id', 'rule', 'next_at']) as $row) {
            if (! $this->may("ext.$extension.view", $row->server_id)) {
                continue;
            }
            $next = Timed::read($row->next_at);
            // Such rules come once a week at the most.
            $moments = array_map(fn (\DateTimeInterface $one): int => $one->getTimestamp(), $several(json_decode($row->rule, true), new \DateTimeImmutable('@'.(max($next, $this->from) - 1)), max(1, min(60, (int) ceil(($this->to - $this->from) / 604800) + 1))));
            $all[] = new Series("$extension:$row->id", $extension, $row->server_id, null, [$this->mark($row->server_id, 'wipe')], null, $moments, null, $extension);
        }

        return $all;
    }

    /** @return list<Series> */
    private function zomboid(): array
    {
        $rows = $this->rows('zomboidtools_servers')->whereNotNull('at')->get(['server_id', 'at'])->filter(fn (object $row): bool => $this->may('ext.zomboidtools.view', $row->server_id));

        return $rows->map(fn (object $row): Series => new Series("zomboidtools:$row->server_id", 'zomboidtools', $row->server_id, null, [$this->mark($row->server_id, 'restart')], null, [(int) $row->at], null, 'zomboidtools'))->values()->all();
    }

    /** @return list<Series> */
    private function terraria(): array
    {
        $rows = $this->rows('terraria_plans')->whereNotNull('at')->get(['server_id', 'at', 'what', 'daily', 'zone'])->filter(fn (object $row): bool => $this->may('ext.terraria.view', $row->server_id));

        return $rows->map(fn (object $row): Series => new Series("terraria:$row->server_id", 'terraria', $row->server_id, null, [$this->mark($row->server_id, $row->what === 'save' ? 'command' : 'restart')],
            $row->daily === null ? null : ['kind' => 'daily', 'times' => [$row->daily], 'zone' => $row->zone ?? Timed::panel()], [(int) $row->at], (int) $row->at, 'terraria'))->values()->all();
    }

    /** @return list<Series> */
    private function ark(): array
    {
        $rows = $this->rows('arktl_jobs')->where('status', 'waiting')->whereNotNull('due_at')->get(['id', 'server_id', 'kind', 'due_at'])->filter(fn (object $row): bool => $this->may('ext.arktools.view', $row->server_id));

        return $rows->map(fn (object $row): Series => new Series("arktools:$row->id", 'arktools', $row->server_id, null, [$this->mark($row->server_id, match (true) {
            str_contains($row->kind, 'wipe') => 'wipe',
            str_contains($row->kind, 'update') => 'update',
            default => 'restart',
        })], null, [Timed::read($row->due_at)], null, 'arktools'))->values()->all();
    }

    /** @return list<Series> */
    private function news(): array
    {
        $mine = DB::table('plnr_works')->where('start_at', '>', $this->from - 30 * 86400)->pluck('told')->flatMap(fn (string $told): array => json_decode($told, true)['news'] ?? [])->all();
        $server = count($this->servers ?? []) === 1 ? DB::table('servers')->where('id', $this->servers[0])->first(['id', 'node_id', 'egg_id']) : null;
        $all = [];
        foreach (\News\Models\Note::query()->where('published', true)->where('kind', 'work')->whereNotNull('starts_at')->whereNull('solved_at')->limit(200)->get() as $note) {
            $mineToSee = $server === null || match ($note->place) {
                'everywhere', 'list' => true,
                'servers' => in_array($server->id, $note->targets, false),
                'nodes' => in_array($server->node_id, $note->targets, false),
                'eggs' => in_array($server->egg_id, $note->targets, false),
                default => false,
            };
            $turn = $mineToSee && ! in_array($note->id, $mine, true) ? $note->turn() : null;
            if (($turn['start'] ?? null) !== null) {
                $start = $turn['start']->getTimestamp();
                $all[] = new Series("news:$note->id", 'news', $server->id ?? 0, Shape::cut($note->words(app()->getLocale())['title'], 120), [[0, 'work', max(0, ($turn['end']?->getTimestamp() ?? $start) - $start)]], null, [$start]);
            }
        }

        return $all;
    }
}
