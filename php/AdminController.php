<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\User;

/** The same over all servers and machines, for administrators. */
final class AdminController
{
    private const int PAGE = 50;

    private function looks(Request $request): User
    {
        abort_unless(Guard::looks($request->user()), 403);

        return $request->user();
    }

    private function steers(Request $request): User
    {
        $this->looks($request);
        throw_unless(Guard::steers($request->user()), new Refused('right', 403, ['right' => 'admin:servers.update']));

        return $request->user();
    }

    public function about(Request $request): JsonResponse
    {
        $user = $this->looks($request);

        return new JsonResponse(['zone' => Timed::panel(), 'now' => time(), 'steers' => Guard::steers($user), 'full' => Options::full(), 'links' => Options::links(), 'news' => Sources::has('news'),
            'nodes' => DB::table('nodes')->leftJoin('servers', 'servers.node_id', '=', 'nodes.id')->groupBy('nodes.id', 'nodes.name')->orderBy('nodes.name')->get(['nodes.id', 'nodes.name', DB::raw('COUNT(servers.id) AS servers')])]);
    }

    /** @return list<Series> */
    private function all(Request $request, int $from, int $to): array
    {
        $node = $request->integer('node');
        $does = (string) $request->string('does');
        $where = $node > 0 ? DB::table('servers')->where('node_id', $node)->pluck('id')->all() : null;
        $all = $where === [] ? [] : Sources::everywhere($from, $to, $where);

        return $does === '' ? $all : array_values(array_filter($all, fn (Series $one): bool => in_array($does, array_column($one->marks, 1), true)));
    }

    /** Planned work over many servers once for each of them: only so can it get into the way of what runs there. @param list<Series> $all @return list<Series> */
    private function each(array $all, int $node): array
    {
        $many = [];
        foreach ($all as $place => $one) {
            if ($one->server === 0 && str_starts_with($one->key, 'w:')) {
                $many[(int) substr($one->key, 2)] = $one;
                unset($all[$place]);
            }
        }
        foreach (DB::table('plnr_parts')->whereIn('work_id', array_keys($many))->where('status', '!=', 'out')->when($node > 0, fn (Builder $query) => $query->where('node_id', $node))->orderBy('id')->get(['work_id', 'server_id']) as $part) {
            $one = $many[$part->work_id];
            $all[] = new Series($one->key, $one->from, $part->server_id, $one->name, $one->marks, $one->at, $one->moments, $one->next, $one->page);
        }

        return array_values($all);
    }

    /** How much there is on each day. */
    public function month(Request $request): JsonResponse
    {
        $this->looks($request);
        [$from, $to, $zone] = $this->range($request);
        $now = time();
        $days = [];
        $holds = Calendar::holds(null);
        foreach ($this->all($request, max($from, $now), $to) as $one) {
            if ($one->often()) {
                continue;
            }
            $does = $one->does();
            foreach ($one->between(max($from, $now, $one->next ?? 0), $to) as $at) {
                if (Calendar::held($holds, $one, $at)) {
                    continue;
                }
                $day = Days::of($at, $zone);
                $days[$day][$does] = ($days[$day][$does] ?? 0) + 1;
            }
        }
        $ran = [];
        if ($from < $now) {
            foreach (DB::table('plnr_runs')->where('began_at', '>=', $from)->where('began_at', '<', min($to, $now))->get(['began_at', 'status']) as $run) {
                $day = Days::of((int) $run->began_at, $zone);
                $ran[$day][$run->status] = ($ran[$day][$run->status] ?? 0) + 1;
            }
        }

        return new JsonResponse(['now' => $now, 'days' => (object) $this->dated($days), 'ran' => (object) $this->dated($ran)]);
    }

    /** @param array<int, mixed> $days @return array<string, mixed> */
    private function dated(array $days): array
    {
        $all = [];
        foreach ($days as $day => $what) {
            $all[gmdate('Y-m-d', $day * 86400)] = $what;
        }

        return $all;
    }

    /** What comes in some time, a page at a time. */
    public function day(Request $request): JsonResponse
    {
        $this->looks($request);
        [$from, $to] = $this->range($request);
        $all = $this->all($request, max($from, time() - 60), $to);
        $search = mb_strtolower(trim((string) $request->string('search')));
        $servers = DB::table('servers')->get(['id', 'name', 'uuidShort', 'node_id'])->keyBy('id');
        if ($search !== '') {
            $all = array_filter($all, fn (Series $one): bool => str_contains(mb_strtolower($one->name.' '.($servers->get($one->server)->name ?? '')), $search));
        }
        $times = [];
        $often = 0;
        foreach (array_values($all) as $one) {
            if ($one->often()) {
                $often++;

                continue;
            }
            foreach ($one->between(max($from, time() - 60), $to) as $at) {
                $times[] = [$at, $one];
            }
        }
        usort($times, fn (array $a, array $b): int => $a[0] <=> $b[0] ?: $a[1]->server <=> $b[1]->server);
        $holds = Calendar::holds(null);
        $page = max(1, $request->integer('page', 1));

        return new JsonResponse(['count' => count($times), 'often' => $often, 'page' => $page, 'pages' => max(1, (int) ceil(count($times) / self::PAGE)), 'entries' => array_map(function (array $time) use ($servers, $holds): array {
            [$at, $one] = $time;
            $server = $servers->get($one->server);

            return ['key' => $one->key, 'at' => $at, 'skipped' => $one->next !== null && $at < $one->next && $one->at !== null, 'held' => Calendar::held($holds, $one, $at), 'server_name' => $server?->name, 'server_id' => $server?->uuidShort, 'node' => $server?->node_id] + Calendar::shown($one);
        }, array_slice($times, ($page - 1) * self::PAGE, self::PAGE))]);
    }

    /** How many heavy things run at the same time, machine by machine, in each hour of the coming week. */
    public function hours(Request $request): JsonResponse
    {
        $this->looks($request);
        $zone = Shape::zone($request->input('zone'));
        $begin = Days::at(Days::of(time(), $zone), 0, 0, $zone);
        $end = $begin + 7 * 86400;
        $where = DB::table('servers')->pluck('node_id', 'id')->all();
        $hours = [];
        foreach (Sources::everywhere($begin, $end) as $one) {
            $node = $where[$one->server] ?? null;
            if ($node === null || $one->often()) {
                continue;
            }
            foreach ($one->between(max($begin, $one->next ?? 0), $end) as $at) {
                foreach ($one->marks as [$after, $does]) {
                    if (in_array($does, Series::HEAVY, true) && $at + $after < $end) {
                        $hour = intdiv($at + $after - $begin, 3600);
                        $hours[$node][$hour] = ($hours[$node][$hour] ?? 0) + 1;
                    }
                }
            }
        }

        return new JsonResponse(['begin' => $begin, 'full' => Options::full(), 'nodes' => array_map(fn (int $node, array $all): array => ['id' => $node, 'hours' => (object) $all], array_keys($hours), $hours)]);
    }

    public function conflicts(Request $request): JsonResponse
    {
        $this->looks($request);
        $now = time();
        $all = $this->each($this->all($request, $now, $now + 7 * 86400), $request->integer('node'));
        $found = Conflicts::find($all, $now, $now + 7 * 86400, Calendar::quiet());
        $page = max(1, $request->integer('page', 1));
        $some = Calendar::named(array_slice($found, ($page - 1) * self::PAGE, self::PAGE), $all);
        $names = DB::table('servers')->whereIn('id', array_column($some, 'server'))->get(['id', 'name', 'uuidShort'])->keyBy('id');

        return new JsonResponse(['count' => count($found), 'page' => $page, 'pages' => max(1, (int) ceil(count($found) / self::PAGE)), 'conflicts' => array_map(fn (array $one): array => $one + ['server_name' => $names->get($one['server'])?->name, 'server_id' => $names->get($one['server'])?->uuidShort], $some)]);
    }

    /** What stands still, and what went wrong lately. */
    public function troubles(Request $request): JsonResponse
    {
        $this->looks($request);
        $rows = Schedule::query()->without('tasks')->join('servers', 'servers.id', '=', 'schedules.server_id')
            ->where(fn ($query) => $query->where(fn ($stuck) => $stuck->where('schedules.is_processing', true)->where('schedules.updated_at', '<', Timed::stored(time() - Schedules::STUCK)))
                ->orWhere(fn ($late) => $late->where('schedules.is_active', true)->where('schedules.is_processing', false)->where('schedules.next_run_at', '<', Timed::stored(time() - Schedules::LATE))
                    // The panel leaves servers alone that are suspended or being installed.
                    ->whereNull('servers.status')->whereExists(fn ($tasks) => $tasks->from('tasks')->whereColumn('schedule_id', 'schedules.id'))))
            ->orderBy('schedules.id')->limit(200)->get(['schedules.*', 'servers.name as server_name', 'servers.uuidShort as server_short']);
        $failed = DB::table('plnr_runs')->join('servers', 'servers.id', '=', 'plnr_runs.server_id')->where('plnr_runs.status', 'failed')->where('began_at', '>', time() - 86400)->orderByDesc('plnr_runs.id')->limit(100)
            ->get(['plnr_runs.id', 'plnr_runs.name', 'note', 'detail', 'began_at', 'servers.name as server_name', 'servers.uuidShort as server_id']);

        return new JsonResponse(['standing' => $rows->map(fn (Schedule $one): array => ['id' => $one->id, 'name' => $one->name, 'server_name' => $one->getAttribute('server_name'), 'server_id' => $one->getAttribute('server_short'), 'trouble' => Schedules::stuck($one) ? 'stuck' : 'late', 'since' => Schedules::stuck($one) ? $one->updated_at->getTimestamp() : $one->next_run_at?->getTimestamp()])->values(), 'failed' => $failed]);
    }

    public function release(Request $request): JsonResponse
    {
        $this->steers($request);
        $ids = array_slice(array_filter((array) $request->input('schedules'), is_int(...)), 0, 200);
        $done = 0;
        foreach (Schedule::query()->with('server')->whereIn('id', $ids)->get() as $schedule) {
            if (rescue(function () use ($schedule): bool {
                Schedules::release($schedule);
                Activity::event('server:planner.release')->subject($schedule->server, $schedule)->property('name', $schedule->name)->log();

                return true;
            }, false)) {
                $done++;
            }
        }

        return new JsonResponse(['released' => $done]);
    }

    /** For choosing servers. */
    public function servers(Request $request): JsonResponse
    {
        $this->looks($request);
        $search = trim((string) $request->string('search'));
        $like = '%'.addcslashes(mb_substr($search, 0, 100), '%_\\').'%';

        return new JsonResponse(['servers' => DB::table('servers')->when($request->integer('node') > 0, fn (Builder $query) => $query->where('node_id', $request->integer('node')))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $some) => $some->where('name', 'like', $like)->orWhere('uuid', 'like', $like)))->orderBy('name')->orderBy('id')->limit(50)->get(['id', 'name', 'node_id'])]);
    }

    public function works(Request $request): JsonResponse
    {
        $this->looks($request);
        $over = $request->boolean('over');
        $all = Work::query()->when($over, fn ($query) => $query->whereNotIn('status', Work::OPEN)->orderByDesc('start_at'), fn ($query) => $query->whereIn('status', Work::OPEN)->orderBy('start_at'))->limit(100)->get();
        $counts = DB::table('plnr_parts')->whereIn('work_id', $all->modelKeys())->groupBy('work_id', 'status')->get(['work_id', 'status', DB::raw('COUNT(*) AS many')])->groupBy('work_id');
        $names = DB::table('servers')->whereIn('id', $all->pluck('server_id')->filter()->all())->pluck('name', 'id');

        return new JsonResponse(['works' => $all->map(fn (Work $work): array => $work->outline() + ['by' => $work->user_name, 'server_name' => $names[$work->server_id] ?? null, 'counts' => (object) ($counts->get($work->id)?->pluck('many', 'status')->all() ?? [])])->values()]);
    }

    public function work(Request $request, int $work): JsonResponse
    {
        $admin = $this->looks($request);

        // Commands can hold passwords. The panel shows none to an administrator who may only look.
        return new JsonResponse($this->whole(Work::query()->findOrFail($work), max(1, $request->integer('page', 1)), Guard::steers($admin)));
    }

    /** @return array<string, mixed> */
    private function whole(Work $work, int $page = 1, bool $commands = true): array
    {
        // First what needs somebody, then what is going on.
        $parts = Part::query()->where('work_id', $work->id)->orderByRaw("field(status, 'held', 'busy', 'ready', 'out', 'done')")->orderBy('id')->forPage($page, self::PAGE)->get();
        $counts = DB::table('plnr_parts')->where('work_id', $work->id)->groupBy('status')->pluck(DB::raw('COUNT(*)'), 'status');

        return $work->whole($commands) + ['counts' => (object) $counts->all(), 'page' => $page, 'pages' => max(1, (int) ceil($counts->sum() / self::PAGE)), 'parts' => $parts->map(fn (Part $part): array => $part->whole())->values(),
            // To plan the same again, and to change it.
            'servers' => Part::query()->where('work_id', $work->id)->orderBy('id')->limit(Works::SERVERS)->pluck('server_id'), 'silent' => $this->mute($work)];
    }

    /** At how many of its servers nobody can be told anything in the game. */
    private function mute(Work $work): int
    {
        if (! $work->tell['console'] || $work->tell['with'] !== null) {
            return 0;
        }

        return self::without(Part::query()->where('work_id', $work->id)->pluck('server_id')->all());
    }

    /** @param list<int> $ids */
    private static function without(array $ids): int
    {
        $mute = 0;
        foreach (\Pterodactyl\Models\Server::query()->with('egg')->whereIn('id', $ids)->get(['id', 'egg_id'])->groupBy('egg_id') as $some) {
            $mute += Say::with($some->first()) === null ? $some->count() : 0;
        }

        return $mute;
    }

    public function plan(Request $request): JsonResponse
    {
        $user = $this->steers($request);
        $work = Works::save(null, $request->all(), null, $user);
        Tell::planned($work);
        Works::log('planned', $work, null);

        return new JsonResponse($this->whole($work->refresh()), 201);
    }

    public function change(Request $request, int $work): JsonResponse
    {
        $user = $this->steers($request);
        $saved = Works::save(Work::query()->whereNull('server_id')->findOrFail($work), $request->all(), null, $user);
        $saved->moved && Tell::moved($saved);
        Works::log('changed', $saved, null);

        return new JsonResponse($this->whole($saved->refresh()));
    }

    /** begin, off, go, again, skip or leave */
    public function steer(Request $request, int $work, string $what): JsonResponse
    {
        $user = $this->steers($request);
        // What people planned for their own server an administrator can call off, not carry out in their place.
        $found = Work::query()->when($what !== 'off', fn ($query) => $query->whereNull('server_id'))->findOrFail($work);
        $parts = is_array($request->input('parts')) ? array_values(array_filter($request->input('parts'), is_int(...))) : null;
        match ($what) {
            'begin' => Works::begin($found, $user),
            'off' => Works::off($found),
            default => Works::steer($found, $user, $what, $parts),
        };
        Works::log($what, $found, null);

        return new JsonResponse($this->whole($found->refresh()));
    }

    public function spreads(Request $request): JsonResponse
    {
        $this->looks($request);

        return new JsonResponse(['spreads' => DB::table('plnr_spreads')->whereNot('status', 'preview')->orderByDesc('id')->limit(20)->get()->map(fn (object $one): array => $this->spread($one))]);
    }

    /** @return array<string, mixed> */
    private function spread(object $one, bool $whole = false, int $page = 1): array
    {
        $counts = DB::table('plnr_moves')->where('spread_id', $one->id)->groupBy('status')->pluck(DB::raw('COUNT(*)'), 'status');
        $shown = ['id' => $one->id, 'by' => $one->user_name, 'wish' => json_decode($one->wish, true), 'sums' => json_decode($one->sums, true), 'status' => $one->status, 'made' => (int) $one->made_at, 'counts' => (object) $counts->all()];
        if (! $whole) {
            return $shown;
        }
        $rows = DB::table('plnr_moves')->leftJoin('servers', 'servers.id', '=', 'plnr_moves.server_id')->where('spread_id', $one->id)->orderBy('plnr_moves.id')->forPage($page, self::PAGE)->get(['plnr_moves.*', 'servers.name as server_name']);

        return $shown + ['page' => $page, 'pages' => max(1, (int) ceil($counts->sum() / self::PAGE)), 'moves' => $rows->map(fn (object $row): array => ['id' => $row->id, 'name' => $row->name, 'server_name' => $row->server_name, 'node' => $row->node_id, 'was' => json_decode($row->was, true)['at'], 'now' => json_decode($row->now, true)['at'], 'status' => $row->status])];
    }

    public function look(Request $request, int $spread): JsonResponse
    {
        $this->looks($request);

        return new JsonResponse($this->spread(DB::table('plnr_spreads')->where('id', $spread)->firstOrFail(), true, max(1, $request->integer('page', 1))));
    }

    public function prepare(Request $request): JsonResponse
    {
        $user = $this->steers($request);

        return new JsonResponse($this->spread(DB::table('plnr_spreads')->where('id', Spread::plan($request->all(), $user))->firstOrFail(), true), 201);
    }

    public function carry(Request $request, int $spread, string $what): JsonResponse
    {
        $user = $this->steers($request);
        Spread::begin($spread, $what === 'back', $user);
        Activity::event('admin:planner.spread_'.$what)->property('count', DB::table('plnr_moves')->where('spread_id', $spread)->count())->log();

        return new JsonResponse($this->spread(DB::table('plnr_spreads')->where('id', $spread)->firstOrFail(), true));
    }

    public function link(Request $request): JsonResponse
    {
        $user = $this->looks($request);
        throw_unless(Options::links(), new Refused('no_links', 403));
        if ($request->isMethod('delete')) {
            Links::drop($user, 0);
        } elseif ($request->isMethod('post')) {
            Links::make($user, 0);
        }

        return new JsonResponse(['link' => Links::of($user, 0)]);
    }

    /** @return array{int, int, string} */
    private function range(Request $request): array
    {
        $from = $request->integer('from');
        $to = $request->integer('to');
        Shape::must($from > 0 && $to > $from && $to - $from <= Calendar::DAYS * 86400 && $to < 4102444800, 'range');

        return [$from, $to, Shape::zone($request->input('zone', 'UTC'))];
    }
}
