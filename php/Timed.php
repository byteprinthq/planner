<?php

declare(strict_types=1);

namespace Planner;

use DateTimeImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Schedule;

/**
 * Schedules of the panel that are meant in another time zone than the panel's. The panel knows one clock only, its own, so "04:00 in Vienna" would
 * move by an hour twice a year. Each time the panel works out when a schedule comes next, the right moment is put in its place here.
 */
final class Timed
{
    public static function panel(): string
    {
        return (string) config('app.timezone', 'UTC');
    }

    public static function cron(Schedule $schedule): string
    {
        return implode(' ', [$schedule->cron_minute, $schedule->cron_hour, $schedule->cron_day_of_month, $schedule->cron_month, $schedule->cron_day_of_week]);
    }

    /** What the database holds, read on the clock of the panel. */
    public static function read(?string $stored): ?int
    {
        return $stored === null ? null : (new DateTimeImmutable($stored, Days::zone(self::panel())))->getTimestamp();
    }

    public static function stored(int $moment): string
    {
        return now()->setTimestamp($moment)->format('Y-m-d H:i:s');
    }

    /** @return array{at: array<string, mixed>, cron: string}|null */
    public static function of(int $schedule): ?array
    {
        $row = DB::table('plnr_times')->where('schedule_id', $schedule)->first();

        return $row === null ? null : ['at' => json_decode($row->at, true), 'cron' => $row->cron];
    }

    /** Asks for the words of all of them at once. @param Collection<int, Schedule> $all */
    public static function know(Collection $all): void
    {
        $rows = DB::table('plnr_times')->whereIn('schedule_id', $all->pluck('id'))->get()->keyBy('schedule_id');
        foreach ($all as $one) {
            $row = $rows->get($one->id);
            $one->setRelation('plnr_time', $row === null ? null : ['at' => json_decode($row->at, true), 'cron' => $row->cron]);
        }
    }

    /** Before the panel writes a schedule down. One question to the database, and only when its time changes. */
    public static function keep(Schedule $schedule): void
    {
        if (! $schedule->exists || ! $schedule->isDirty(['next_run_at', 'cron_minute', 'cron_hour', 'cron_day_of_month', 'cron_month', 'cron_day_of_week'])) {
            return;
        }
        $kept = self::of($schedule->id);
        if ($kept === null) {
            return;
        }
        if (self::cron($schedule) !== $kept['cron']) {
            // Somebody wrote another line in the panel itself: that is what counts from now on.
            DB::table('plnr_times')->where('schedule_id', $schedule->id)->delete();

            return;
        }
        $next = Moments::next($kept['at'], time());
        if ($next === null) {
            return;
        }
        $schedule->next_run_at = now()->setTimestamp($next);
        try {
            $cron = Cron::of($kept['at'], self::panel(), $next);
        } catch (Refused) {
            return;
        }
        if ($cron !== $kept['cron']) {
            // Summer time has begun or ended: the panel's own page shows the line that fits now.
            self::write($schedule, $cron);
            DB::table('plnr_times')->where('schedule_id', $schedule->id)->update(['cron' => $cron]);
        }
    }

    private static function write(Schedule $schedule, string $cron): void
    {
        [$schedule->cron_minute, $schedule->cron_hour, $schedule->cron_day_of_month, $schedule->cron_month, $schedule->cron_day_of_week] = explode(' ', $cron);
    }

    /**
     * The fields the panel's own service takes for plain words.
     *
     * @param array<string, mixed> $at
     * @return array{minute: string, hour: string, day_of_month: string, month: string, day_of_week: string}
     */
    public static function fields(array $at): array
    {
        $next = Moments::next($at, time());
        throw_if($next === null, new Refused('never'));

        return array_combine(['minute', 'hour', 'day_of_month', 'month', 'day_of_week'], explode(' ', Cron::of($at, self::panel(), $next)));
    }

    /** Keeps the words when the panel's clock cannot say them all year. Goes into the same transaction as the schedule itself. @param array<string, mixed> $at */
    public static function put(Schedule $schedule, array $at): void
    {
        DB::table('plnr_times')->where('schedule_id', $schedule->id)->delete();
        if ($at['kind'] === 'cron' || $at['zone'] === self::panel()) {
            return;
        }
        DB::table('plnr_times')->insert(['schedule_id' => $schedule->id, 'at' => json_encode($at), 'cron' => self::cron($schedule)]);
        // Once more through keep(), which now finds the words.
        DB::table('schedules')->where('id', $schedule->id)->update(['next_run_at' => self::stored(Moments::next($at, time()) ?? $schedule->next_run_at->getTimestamp())]);
    }

    /** @return array<string, mixed> what a schedule means */
    public static function words(Schedule $schedule): array
    {
        $kept = $schedule->relationLoaded('plnr_time') ? $schedule->getRelation('plnr_time') : self::of($schedule->id);

        return $kept !== null && $kept['cron'] === self::cron($schedule) ? $kept['at'] : Cron::words(self::cron($schedule), self::panel());
    }
}
