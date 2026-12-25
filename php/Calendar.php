<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** The calendar of one server, as the page gets it. */
final class Calendar
{
    /** So many days can be asked for at once: a month with the edges of its weeks. */
    public const int DAYS = 45;

    /** So many days ahead conflicts are looked for. */
    public const int AHEAD = 14;

    private const int MOST = 3000;

    /** @return array<string, mixed> */
    public static function of(Server $server, User $user, int $from, int $to): array
    {
        Shape::must($to > $from && $to - $from <= self::DAYS * 86400 && $from > 0 && $to < 4102444800, 'range');
        $now = time();
        $soon = $now + self::AHEAD * 86400;
        $all = Sources::server($server, $user, min($from, $now), max($to, $soon));
        $holds = self::holds([$server->id]);
        [$series, $times, $often] = self::spread($all, max($from, $now), $to, $holds);

        return ['now' => $now, 'held' => $holds[$server->id] ?? null, 'panel' => Timed::panel(), 'series' => (object) $series, 'times' => $times, 'often' => $often,
            'ran' => $from < $now && $user->can('schedule.read', $server) ? History::between($server, $from, min($to, $now)) : [],
            'conflicts' => self::named(Conflicts::find($all, $now, $soon, self::quiet()), $all)];
    }

    /**
     * @param list<Series> $all
     * @param array<int, array{until: int|null, title: string}> $holds
     * @return array{array<string, array<string, mixed>>, list<array{string, int, int}>, list<array<string, mixed>>} what there is, when it comes (key, moment, 1 when left out, 2 when held back by work), and what comes all the time
     */
    public static function spread(array $all, int $from, int $to, array $holds = []): array
    {
        $series = $times = $often = [];
        foreach ($all as $one) {
            if ($one->often()) {
                $often[] = ['key' => $one->key, 'when' => $one->at, 'next' => $one->next] + self::shown($one);

                continue;
            }
            // What has begun and is still going on belongs here too.
            foreach ($one->between($one->at === null ? $from - $one->length() : $from, $to) as $at) {
                if (count($times) >= self::MOST) {
                    break 2;
                }
                $series[$one->key] ??= self::shown($one);
                $times[] = [$one->key, $at, $one->next !== null && $at < $one->next && $one->at !== null ? 1 : (self::held($holds, $one, $at) ? 2 : 0)];
            }
        }
        usort($times, fn (array $a, array $b): int => $a[1] <=> $b[1] ?: $a[0] <=> $b[0]);

        return [$series, $times, $often];
    }

    /**
     * The schedules of the panel that work which is going on keeps from running, by server: until when, not known while it waits for somebody.
     *
     * @param list<int>|null $servers
     * @return array<int, array{until: int|null, title: string}>
     */
    public static function holds(?array $servers): array
    {
        $all = [];
        $works = Work::query()->where('quiet', true)->whereIn('status', ['running', 'held', 'stopping'])->whereNotNull('began_at')
            ->when($servers !== null, fn ($query) => $query->whereIn('id', DB::table('plnr_parts')->whereIn('server_id', $servers)->select('work_id')))->get();
        foreach ($works as $work) {
            $until = $work->status === 'held' ? null : max(time() + 90, $work->end());
            foreach (Worker::keeps($work) as $server) {
                if (! isset($all[$server]) || $until === null || ($all[$server]['until'] !== null && $until > $all[$server]['until'])) {
                    $all[$server] = ['until' => $until, 'title' => $work->title];
                }
            }
        }

        return $all;
    }

    /** @param array<int, array{until: int|null, title: string}> $holds */
    public static function held(array $holds, Series $one, int $at): bool
    {
        return $one->from === 'panel' && isset($holds[$one->server]) && $at >= time() && ($holds[$one->server]['until'] === null || $at < $holds[$one->server]['until']);
    }

    /** @return array<string, mixed> */
    public static function shown(Series $one): array
    {
        return ['from' => $one->from, 'server' => $one->server, 'name' => $one->name, 'does' => $one->does(), 'steps' => array_values(array_unique(array_column($one->marks, 1))), 'length' => $one->length(), 'page' => $one->page];
    }

    /** @param list<array<string, mixed>> $conflicts @param list<Series> $all @return list<array<string, mixed>> */
    public static function named(array $conflicts, array $all): array
    {
        $names = [];
        foreach ($all as $one) {
            $names[$one->key] = ['name' => $one->name, 'from' => $one->from, 'page' => $one->page];
        }
        foreach ($conflicts as &$conflict) {
            $conflict['first'] += $names[$conflict['first']['key']];
            $conflict['second'] += $names[$conflict['second']['key']];
        }

        return $conflicts;
    }

    /** @return array<int, true> */
    public static function quiet(): array
    {
        return array_fill_keys(DB::table('plnr_works')->whereIn('status', ['planned', 'running', 'held', 'stopping'])->where('quiet', true)
            ->where(fn ($query) => $query->where('status', '!=', 'held')->orWhereNotNull('began_at'))->pluck('id')->all(), true);
    }
}
