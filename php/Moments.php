<?php

declare(strict_types=1);

namespace Planner;

/**
 * When something that comes again is due. Every time stands on the clock on the wall of its zone, so 04:00 stays 04:00 when the clocks change.
 *
 * {kind: daily, times}; {kind: weekly, days: 0-6 (0 Sunday), times}; {kind: monthly, day: 1-31 or 0 for the last, times}
 * {kind: minutes, every: 5-30}; {kind: hours, every: 1-12, minute}; {kind: cron, cron}; all with a zone. The rules of Automation look the same.
 */
final class Moments
{
    /** More than this in a day is no entry of a calendar any more but something that goes on all the time. */
    public const int OFTEN = 24;

    /** @param array<string, mixed> $at @return list<int> from $from on and before $to */
    public static function between(array $at, int $from, int $to, int $most = 1000): array
    {
        $zone = $at['zone'];
        if ($at['kind'] === 'cron') {
            return Cron::between($at['cron'], $zone, $from, $to, $most);
        }
        if ($at['kind'] === 'minutes' || ($at['kind'] === 'hours' && $at['every'] === 1)) {
            return self::steps($at, $from, $to, $most);
        }
        $times = $at['kind'] === 'hours' ? array_map(fn (int $hour): array => [$hour, $at['minute']], range(0, 23, $at['every'])) : array_map(fn (string $time): array => array_map(intval(...), explode(':', $time)), $at['times']);
        $all = [];
        for ($day = Days::of($from, $zone) - 1, $last = Days::of($to, $zone); $day <= $last && count($all) < $most; $day++) {
            if (self::fits($at, $day)) {
                foreach ($times as [$hour, $minute]) {
                    $moment = Days::at($day, $hour, $minute, $zone);
                    if ($moment >= $from && $moment < $to) {
                        $all[$moment] = $moment;
                    }
                }
            }
        }
        sort($all);

        return array_slice($all, 0, $most);
    }

    /** @param array<string, mixed> $at */
    public static function next(array $at, int $after): ?int
    {
        if ($at['kind'] === 'cron') {
            return Cron::after($at['cron'], $after, $at['zone']);
        }

        // Every plain rule comes at least once in 32 days.
        return self::between($at, $after + 1, $after + 33 * 86400, 1)[0] ?? null;
    }

    /** @param array<string, mixed> $at @return list<int> */
    public static function several(array $at, int $after, int $count): array
    {
        $all = [];
        while (count($all) < $count && ($after = self::next($at, $after)) !== null) {
            $all[] = $after;
        }

        return $all;
    }

    /** @param array<string, mixed> $at */
    private static function fits(array $at, int $day): bool
    {
        [$year, $month, $date, $weekday] = Days::parts($day);
        $length = (int) gmdate('t', $day * 86400);

        return match ($at['kind']) {
            'weekly' => in_array($weekday, $at['days'], true),
            // The 31st of a short month is its last day.
            'monthly' => $date === ($at['day'] === 0 ? $length : min($at['day'], $length)),
            default => true,
        };
    }

    /** @param array<string, mixed> $at @return list<int> */
    private static function steps(array $at, int $from, int $to, int $most): array
    {
        [$every, $shift] = $at['kind'] === 'minutes' ? [$at['every'] * 60, 0] : [3600, $at['minute'] * 60];
        $all = [];
        for ($moment = $from; $moment < $to && count($all) < $most;) {
            $wall = $moment + Days::zone($at['zone'])->getOffset(new \DateTimeImmutable("@$moment")) - $shift;
            $ahead = ($every - $wall % $every) % $every;
            $moment += $ahead;
            if ($moment < $to) {
                $all[] = $moment;
            }
            $moment += 60;
        }

        return $all;
    }
}
