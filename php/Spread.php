<?php

declare(strict_types=1);

namespace Planner;

use DateTimeImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\User;

/**
 * Spreads heavy schedules of the panel evenly over some hours, machine by machine: first as a preview, then for real, with the way back.
 *
 * Only what has one time a day is moved, and only by the clock: days stay as they are.
 */
final class Spread implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 55;

    /** Minutes in one box of the day. */
    private const int BOX = 5;

    private const int BOXES = 288;

    public function __construct(private readonly int $spread) {}

    public function handle(): void
    {
        gc_collect_cycles();
        self::move($this->spread) && self::dispatch($this->spread);
    }

    /**
     * @param array<array-key, mixed> $in
     * @return int the number of the preview
     */
    public static function plan(array $in, User $user): int
    {
        $does = array_values(array_unique(array_filter(is_array($in['does'] ?? null) ? $in['does'] : [], fn (mixed $one): bool => in_array($one, ['backup', 'restart'], true))));
        Shape::must($does !== [], 'nothing_chosen');
        $zone = Shape::zone($in['zone'] ?? null);
        $clock = fn (string $key): int => is_string($in[$key] ?? null) && preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/D', $in[$key], $found) === 1 ? (int) $found[1] * 60 + (int) $found[2] : throw new Refused('time');
        [$from, $to] = [$clock('from'), $clock('to')];
        $long = ($to - $from + 1440) % 1440 ?: 1440;
        Shape::must($long >= 30, 'window_short');
        $nodes = is_array($in['nodes'] ?? null) ? array_values(array_filter($in['nodes'], is_int(...))) : [];
        $wish = ['does' => $does, 'zone' => $zone, 'from' => $in['from'], 'to' => $in['to'], 'nodes' => $nodes];

        $begin = time();
        $all = Sources::everywhere($begin, $begin + 7 * 86400);
        $where = DB::table('servers')->pluck('node_id', 'id')->all();
        $here = Days::zone($zone)->getOffset(new DateTimeImmutable("@$begin"));
        $load = $own = $movable = [];
        foreach ($all as $series) {
            $node = $where[$series->server] ?? null;
            if ($node === null || ($nodes !== [] && ! in_array($node, $nodes, true)) || $series->often()) {
                continue;
            }
            $at = str_starts_with($series->key, 's:') ? ($series->at['kind'] === 'cron' ? Cron::words($series->at['cron'], $series->at['zone']) : $series->at) : null;
            if ($at !== null && in_array($at['kind'], ['daily', 'weekly', 'monthly'], true) && count($at['times']) === 1 && array_intersect(array_column($series->marks, 1), $does) !== []) {
                $movable[] = [$series, $at, $node];

                continue;
            }
            foreach ($series->between($begin, $begin + 7 * 86400) as $moment) {
                foreach ($series->marks as [$after, $what, $takes]) {
                    if (isset(Series::DOES[$what]) && Series::DOES[$what] >= Series::DOES['start']) {
                        [$day, $box] = self::box($moment + $after + $here);
                        self::fill($own[$series->server], $day, $box, $takes);
                        in_array($what, Series::HEAVY, true) && self::fill($load[$node], $day, $box, $takes);
                    }
                }
            }
        }
        // The long ones first: they are the hardest to find a place for.
        usort($movable, fn (array $a, array $b): int => $b[0]->length() <=> $a[0]->length() ?: $a[0]->key <=> $b[0]->key);
        $before = $load;
        $moves = [];
        foreach ($movable as [$series, $at, $node]) {
            $shift = intdiv($here - Days::zone($at['zone'])->getOffset(new DateTimeImmutable("@$begin")), 60);
            $old = (int) substr($at['times'][0], 0, 2) * 60 + (int) substr($at['times'][0], 3);
            $days = $at['kind'] === 'weekly' ? $at['days'] : range(0, 6);
            $ahead = (int) floor(($old + $shift) / 1440);
            $here7 = array_map(fn (int $day): int => ($day + $ahead + 7) % 7, $days);
            $today = (($old + $shift) % 1440 + 1440) % 1440;
            self::put($before[$node], $here7, $today, $series);
            $best = null;
            // Begins inside the window and, if that can be, is over before its end.
            $room = max(1, intdiv($long * 60 - min($series->length(), $long * 60 - 300), 300));
            for ($i = 0; $i < $room; $i++) {
                $minute = ($from + $i * self::BOX) % 1440;
                $new = $minute - $shift;
                if ($at['kind'] !== 'daily' && (int) floor($new / 1440) !== -$ahead) {
                    continue;
                }
                $clash = $peak = 0;
                foreach ($here7 as $day) {
                    foreach ($series->marks as [$after, $what, $takes]) {
                        $first = $day * self::BOXES + intdiv($minute * 60 + $after, 300);
                        for ($box = $first, $last = $first + max(1, (int) ceil($takes / 300)); $box < $last; $box++) {
                            $place = $box % (7 * self::BOXES);
                            $clash += ($own[$series->server][$place] ?? 0) > 0 ? 1 : 0;
                            in_array($what, Series::HEAVY, true) && $peak = max($peak, ($load[$node][$place] ?? 0) + 1);
                        }
                    }
                }
                $far = min(abs($minute - $today), 1440 - abs($minute - $today));
                $rank = [$clash, $peak, $far];
                if ($best === null || $rank < $best[0]) {
                    $best = [$rank, $minute, (($new % 1440) + 1440) % 1440];
                }
            }
            [$minute, $new] = $best === null ? [$today, $old] : [$best[1], $best[2]];
            $now = ['times' => [sprintf('%02d:%02d', intdiv($new, 60), $new % 60)]] + $at;
            try {
                $line = Cron::of($now, Timed::panel(), Moments::next($now, $begin) ?? $begin);
            } catch (Refused) {
                [$minute, $now, $line] = [$today, $at, null];
            }
            self::put($load[$node], $here7, $minute, $series);
            foreach ($series->marks as [$after, $what, $takes]) {
                foreach ($here7 as $day) {
                    self::fill($own[$series->server], $day, intdiv($minute * 60 + $after, 300), $takes);
                }
            }
            if ($line !== null && $now['times'] !== $at['times']) {
                $moves[] = ['schedule_id' => (int) substr($series->key, 2), 'server_id' => $series->server, 'node_id' => $node, 'name' => mb_substr((string) $series->name, 0, 191), 'was' => json_encode(['at' => $at]), 'now' => json_encode(['at' => $now, 'cron' => $line]), 'status' => 'waiting'];
            }
        }
        $peaks = [];
        foreach (array_unique(array_column($movable, 2)) as $node) {
            $peaks[] = ['node' => $node, 'before' => max($before[$node] ?? [0]), 'after' => max($load[$node] ?? [0])];
        }

        return DB::transaction(function () use ($user, $wish, $moves, $peaks, $movable): int {
            // A preview nobody took is replaced by the next one.
            DB::table('plnr_spreads')->where('status', 'preview')->where('user_id', $user->id)->delete();
            $id = DB::table('plnr_spreads')->insertGetId(['user_id' => $user->id, 'user_name' => $user->username, 'wish' => json_encode($wish), 'sums' => json_encode(['looked' => count($movable), 'peaks' => $peaks]), 'status' => 'preview', 'made_at' => time()]);
            $lines = DB::table('schedules')->whereIn('id', array_column($moves, 'schedule_id'))->selectRaw("id, concat_ws(' ', cron_minute, cron_hour, cron_day_of_month, cron_month, cron_day_of_week) as cron")->pluck('cron', 'id');
            foreach (array_chunk($moves, 500) as $some) {
                DB::table('plnr_moves')->insert(array_map(fn (array $move): array => ['spread_id' => $id, 'was' => json_encode(json_decode($move['was'], true) + ['cron' => $lines[$move['schedule_id']] ?? ''])] + $move, $some));
            }

            return $id;
        });
    }

    /** @return array{int, int} day of the week and box of a moment that was shifted to the clock on the wall */
    private static function box(int $wall): array
    {
        return [(intdiv($wall, 86400) + 4) % 7, intdiv($wall % 86400, 300)];
    }

    /** @param array<int, int>|null $boxes */
    private static function fill(?array &$boxes, int $day, int $first, int $takes): void
    {
        for ($box = $day * self::BOXES + $first, $last = $box + max(1, (int) ceil($takes / 300)); $box < $last; $box++) {
            $place = $box % (7 * self::BOXES);
            $boxes[$place] = ($boxes[$place] ?? 0) + 1;
        }
    }

    /** @param array<int, int>|null $boxes @param list<int> $days */
    private static function put(?array &$boxes, array $days, int $minute, Series $series): void
    {
        foreach ($series->marks as [$after, $what, $takes]) {
            if (in_array($what, Series::HEAVY, true)) {
                foreach ($days as $day) {
                    self::fill($boxes, $day, intdiv($minute * 60 + $after, 300), $takes);
                }
            }
        }
    }

    /** Begins to move for real, or back. */
    public static function begin(int $id, bool $back, User $user): void
    {
        $begun = DB::table('plnr_spreads')->where('id', $id)->where('status', $back ? 'done' : 'preview')->when(! $back, fn ($query) => $query->where('made_at', '>', time() - 86400))->update(['status' => $back ? 'back' : 'moving', 'wake_at' => time() + 60, 'user_id' => $user->id]);
        throw_if($begun === 0, new Refused('changed', 409));
        if (config('queue.default') === 'sync') {
            DB::table('plnr_spreads')->where('id', $id)->update(['wake_at' => time()]);
        } else {
            self::dispatch($id);
        }
    }

    /** One piece of it. @return bool whether there is more */
    public static function move(int $id): bool
    {
        try {
            return Lock::hold("spread:$id", function () use ($id): bool {
                $spread = DB::table('plnr_spreads')->where('id', $id)->first();
                if ($spread === null || ! in_array($spread->status, ['moving', 'back'], true)) {
                    return false;
                }
                $back = $spread->status === 'back';
                // It is carried out for whoever pressed the button. If that is no administrator any more, it ends here; what was moved can still go back.
                $user = User::query()->find($spread->user_id);
                if ($user === null || ! Guard::steers($user)) {
                    DB::table('plnr_moves')->where('spread_id', $id)->where('status', 'waiting')->update(['status' => 'left']);
                    DB::table('plnr_spreads')->where('id', $id)->update(['status' => 'done', 'wake_at' => null]);

                    return false;
                }
                DB::table('plnr_spreads')->where('id', $id)->update(['wake_at' => time() + 90]);
                $until = time() + 30;
                foreach (DB::table('plnr_moves')->where('spread_id', $id)->where('status', $back ? 'moved' : 'waiting')->orderBy('id')->limit(500)->get() as $move) {
                    if (time() >= $until) {
                        return true;
                    }
                    $good = rescue(fn (): bool => self::one($move, $back), false);
                    DB::table('plnr_moves')->where('id', $move->id)->update(['status' => $good ? ($back ? 'back' : 'moved') : ($back ? 'kept' : 'changed')]);
                }
                if (DB::table('plnr_moves')->where('spread_id', $id)->where('status', $back ? 'moved' : 'waiting')->exists()) {
                    return true;
                }
                DB::table('plnr_spreads')->where('id', $id)->update(['status' => $back ? 'undone' : 'done', 'wake_at' => null]);

                return false;
            });
        } catch (Refused) {
            return false;
        }
    }

    /** False: somebody has changed it in the meantime, so it stays as it is. */
    private static function one(object $move, bool $back): bool
    {
        [$from, $to] = array_map(fn (string $one): array => json_decode($one, true), $back ? [$move->now, $move->was] : [$move->was, $move->now]);

        return DB::transaction(function () use ($move, $from, $to, $back): bool {
            $schedule = Schedule::query()->without('tasks')->lockForUpdate()->find($move->schedule_id);
            // Compared as words: the line of a schedule in another time zone changes with summer time.
            if ($schedule === null || Timed::words($schedule) != $from['at']) {
                return false;
            }
            Schedules::put($schedule, $to['at'], (bool) $schedule->is_active);
            // Back means back: the line as it was written, when it still says the same.
            if ($back && $to['at']['zone'] === Timed::panel() && ($to['cron'] ?? '') !== '' && Cron::words($to['cron'], Timed::panel()) == $to['at']) {
                DB::table('schedules')->where('id', $schedule->id)->update(array_combine(['cron_minute', 'cron_hour', 'cron_day_of_month', 'cron_month', 'cron_day_of_week'], explode(' ', $to['cron'])));
            }
            Activity::event('server:planner.moved')->subject($schedule->server, $schedule)->property(['name' => $schedule->name, 'from' => $from['at']['times'][0], 'to' => $to['at']['times'][0]])->log();

            return true;
        });
    }
}
