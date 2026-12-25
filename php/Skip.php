<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Schedule;

/** Leaves the next times of a schedule out by moving on when it comes next. The schedule stays as it is, and nothing has to be put back later. */
final class Skip
{
    /** So many times in a row can be left out by hand. */
    public const int MOST = 10;

    /** @return list<int> times that would have come but are left out */
    public static function skipped(Schedule $schedule): array
    {
        $next = $schedule->next_run_at?->getTimestamp();

        return $next === null || ! $schedule->is_active || $next <= time() ? [] : Moments::between(Timed::words($schedule), time() + 1, $next, self::MOST + 1);
    }

    public static function more(Schedule $schedule): int
    {
        Shape::must($schedule->is_active, 'paused');
        Shape::must(count(self::skipped($schedule)) < self::MOST, 'skipped_enough', ['most' => self::MOST]);
        $old = $schedule->next_run_at?->getTimestamp() ?? time();
        $next = Moments::next(Timed::words($schedule), max($old, time()));
        Shape::must($next !== null, 'never');
        self::move($schedule, $next);

        return max($old, time());
    }

    public static function undo(Schedule $schedule): void
    {
        $next = Moments::next(Timed::words($schedule), time());
        $next === null || self::move($schedule, $next);
    }

    private static function move(Schedule $schedule, int $next): void
    {
        // Two people, or the panel itself, at the same moment: only one step at a time.
        $moved = DB::table('schedules')->where('id', $schedule->id)->where('next_run_at', $schedule->getRawOriginal('next_run_at'))->update(['next_run_at' => Timed::stored($next)]);
        throw_if($moved === 0, new Refused('changed', 409));
    }

    /** Everything of these servers that is due before a moment, and not before another one. @param list<int> $servers */
    public static function due(array $servers, int $until, int $work, int $from = 0): void
    {
        $rows = Schedule::query()->without('tasks')->whereIn('server_id', $servers)->where('is_active', true)->where('is_processing', false)->where('next_run_at', '<=', Timed::stored($until))
            ->when($from > 0, fn ($query) => $query->where('next_run_at', '>=', Timed::stored($from)))->limit(2000)->get();
        foreach ($rows as $schedule) {
            $due = $schedule->next_run_at->getTimestamp();
            $next = Moments::next(Timed::words($schedule), max($due, time()));
            if ($next === null || DB::table('schedules')->where('id', $schedule->id)->where('is_processing', false)->where('next_run_at', $schedule->getRawOriginal('next_run_at'))->update(['next_run_at' => Timed::stored($next)]) === 0) {
                continue;
            }
            DB::table('plnr_runs')->insert(['server_id' => $schedule->server_id, 'schedule_id' => $schedule->id, 'name' => mb_substr((string) $schedule->name, 0, 191), 'hand' => false, 'status' => 'skipped', 'note' => 'work', 'detail' => (string) $work, 'log' => '[]', 'began_at' => $due, 'ended_at' => $due]);
        }
    }
}
