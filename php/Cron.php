<?php

declare(strict_types=1);

namespace Planner;

use Cron\CronExpression;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * The five fields of a cron line, as the panel keeps them, and the plain words that say the same.
 *
 * The panel asks a library for the next time, one after the other. For a calendar of thousands of schedules that is far too slow, so the usual lines
 * are read once into lists of numbers. Whatever is not usual, and every day on which the clocks change, is left to the library: the calendar then
 * says exactly what the panel will do.
 */
final class Cron
{
    private const array NAMES = [3 => ['JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6, 'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12],
        4 => ['SUN' => 0, 'MON' => 1, 'TUE' => 2, 'WED' => 3, 'THU' => 4, 'FRI' => 5, 'SAT' => 6]];

    private const array ENDS = [[0, 59], [0, 23], [1, 31], [1, 12], [0, 7]];

    /** @var array<string, array{minutes: list<int>, hours: list<int>, days: array<int, int>, months: array<int, int>, weekdays: array<int, int>, either: bool}|null> */
    private static array $read = [];

    public static function valid(string $cron): bool
    {
        return strlen($cron) <= 100 && preg_match('/^\S+( \S+){4}$/D', $cron) === 1 && rescue(fn (): bool => CronExpression::isValidExpression($cron) && self::after($cron, time(), 'UTC') !== null, false, false);
    }

    /** The next time after a moment as the panel would find it; null when there is none. */
    public static function after(string $cron, int $moment, string $zone): ?int
    {
        try {
            return (new CronExpression($cron))->getNextRunDate((new DateTimeImmutable("@$moment"))->setTimezone(new DateTimeZone($zone)), 0, false, $zone)->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }

    /** @return list<int> every time from $from on and before $to, no more than $most */
    public static function between(string $cron, string $zone, int $from, int $to, int $most): array
    {
        $line = self::read($cron);
        if ($line === null) {
            return self::slowly($cron, $zone, $from, $to, $most);
        }
        $all = [];
        for ($day = Days::of($from, $zone), $last = Days::of($to - 1, $zone); $day <= $last && count($all) < $most; $day++) {
            [, $month, $date, $weekday] = Days::parts($day);
            $byDate = isset($line['days'][$date]);
            $byWeekday = isset($line['weekdays'][$weekday]);
            if (! isset($line['months'][$month]) || ! ($line['either'] ? $byDate || $byWeekday : $byDate && $byWeekday)) {
                continue;
            }
            $offset = Days::offset($day, $zone);
            if ($offset === null || Days::offset($day - 1, $zone) === null || Days::offset($day + 1, $zone) === null) {
                array_push($all, ...self::slowly($cron, $zone, max($from, Days::at($day, 0, 0, $zone)), min($to, Days::at($day + 1, 0, 0, $zone)), $most - count($all)));

                continue;
            }
            foreach ($line['hours'] as $hour) {
                $base = $day * 86400 + $hour * 3600 - $offset;
                if ($base + 3600 <= $from || $base >= $to) {
                    continue;
                }
                foreach ($line['minutes'] as $minute) {
                    $moment = $base + $minute * 60;
                    if ($moment >= $from && $moment < $to) {
                        $all[] = $moment;
                    }
                }
            }
        }

        return array_slice($all, 0, $most);
    }

    /** @return list<int> */
    private static function slowly(string $cron, string $zone, int $from, int $to, int $most): array
    {
        $all = [];
        for ($at = $from - 1; count($all) < $most && ($at = self::after($cron, $at, $zone)) !== null && $at < $to;) {
            // At the change of the clocks the library may give a moment that is not later. That would go on for ever.
            if ($all !== [] && $at <= end($all)) {
                break;
            }
            if ($at >= $from) {
                $all[] = $at;
            }
        }

        return $all;
    }

    /** @return array{minutes: list<int>, hours: list<int>, days: array<int, int>, months: array<int, int>, weekdays: array<int, int>, either: bool}|null */
    private static function read(string $cron): ?array
    {
        if (array_key_exists($cron, self::$read)) {
            return self::$read[$cron];
        }
        if (count(self::$read) > 5000) {
            self::$read = [];
        }
        $fields = explode(' ', $cron);
        $sets = [];
        foreach (count($fields) === 5 ? $fields : [] as $place => $field) {
            $set = self::field($field, $place);
            if ($set === null) {
                return self::$read[$cron] = null;
            }
            $sets[] = $set;
        }
        if (count($sets) !== 5) {
            return self::$read[$cron] = null;
        }
        if (in_array(7, $sets[4], true)) {
            $sets[4][] = 0;
        }

        return self::$read[$cron] = ['minutes' => $sets[0], 'hours' => $sets[1], 'days' => array_flip($sets[2]), 'months' => array_flip($sets[3]), 'weekdays' => array_flip(array_unique($sets[4])), 'either' => $fields[2] !== '*' && $fields[4] !== '*'];
    }

    /** @return list<int>|null null: something only the library knows */
    private static function field(string $field, int $place): ?array
    {
        [$least, $most] = self::ENDS[$place];
        $all = [];
        foreach (explode(',', $field) as $part) {
            $part = strtr(strtoupper($part), self::NAMES[$place] ?? []);
            if (preg_match('/^(\*|\d{1,2}(?:-\d{1,2})?)(?:\/(\d{1,2}))?$/D', $part, $found) !== 1) {
                return null;
            }
            $step = isset($found[2]) ? (int) $found[2] : 1;
            $ends = $found[1] === '*' ? [$least, $most] : array_map(intval(...), explode('-', $found[1]));
            [$from, $to] = [$ends[0], $ends[1] ?? $ends[0]];
            if ($step < 1 || $step > $most || $from < $least || $to > $most || $from > $to || (isset($found[2]) && $found[1] !== '*' && ! isset($ends[1]))) {
                return null;
            }
            array_push($all, ...range($from, $to, min($step, max(1, $to - $from))));
            if ($step > $to - $from && $to > $from) {
                $all = array_diff($all, [$to]);
            }
        }
        $all = array_values(array_unique($all));
        sort($all);

        return $all;
    }

    /**
     * The same in plain words, or as cron when there are none for it. What comes out means exactly the same.
     *
     * @return array<string, mixed> see Moments
     */
    public static function words(string $cron, string $zone): array
    {
        $fields = explode(' ', $cron);
        $number = fn (int $place, int $most): ?int => ctype_digit($fields[$place]) && (int) $fields[$place] <= $most ? (int) $fields[$place] : null;
        $minute = $number(0, 59);
        [$day, $month, $weekday] = [$fields[2] ?? '', $fields[3] ?? '', $fields[4] ?? ''];
        $always = $day === '*' && $weekday === '*';
        if ($month !== '*') {
            return ['kind' => 'cron', 'cron' => $cron, 'zone' => $zone];
        }
        if ($minute === null) {
            return $always && $fields[1] === '*' && preg_match('/^\*\/(5|10|15|20|30)$/D', $fields[0], $found) === 1 ? ['kind' => 'minutes', 'every' => (int) $found[1], 'zone' => $zone] : ['kind' => 'cron', 'cron' => $cron, 'zone' => $zone];
        }
        if ($always && ($fields[1] === '*' || preg_match('/^\*\/(1|2|3|4|6|8|12)$/D', $fields[1], $found) === 1)) {
            return ['kind' => 'hours', 'every' => (int) ($found[1] ?? 1), 'minute' => $minute, 'zone' => $zone];
        }
        $hours = preg_match('/^\d{1,2}(,\d{1,2})*$/D', $fields[1]) === 1 ? self::field($fields[1], 1) : null;
        if ($hours !== null && count($hours) <= 12) {
            $times = array_map(fn (int $hour): string => sprintf('%02d:%02d', $hour, $minute), $hours);
            if ($always) {
                return ['kind' => 'daily', 'times' => $times, 'zone' => $zone];
            }
            if ($day === '*' && ($days = self::field($weekday, 4)) !== null) {
                $days = array_values(array_unique(array_map(fn (int $one): int => $one % 7, $days)));
                sort($days);

                return ['kind' => 'weekly', 'days' => $days, 'times' => $times, 'zone' => $zone];
            }
            if ($weekday === '*' && ($day === 'L' || (ctype_digit($day) && $day >= 1 && $day <= 28))) {
                return ['kind' => 'monthly', 'day' => $day === 'L' ? 0 : (int) $day, 'times' => $times, 'zone' => $zone];
            }
        }

        return ['kind' => 'cron', 'cron' => $cron, 'zone' => $zone];
    }

    /**
     * The cron line, on the clock of the panel, for plain words that are meant in another time zone, as the two clocks stand to each other at that moment.
     *
     * @param array<string, mixed> $at
     */
    public static function of(array $at, string $panel, int $moment): string
    {
        if ($at['kind'] === 'cron') {
            return $at['cron'];
        }
        $shift = intdiv((new DateTimeImmutable("@$moment"))->setTimezone(new DateTimeZone($panel))->getOffset() - (new DateTimeImmutable("@$moment"))->setTimezone(new DateTimeZone($at['zone']))->getOffset(), 60);
        $list = function (array $all): string {
            sort($all);

            return implode(',', array_unique($all));
        };
        if ($at['kind'] === 'minutes') {
            $first = (($shift % $at['every']) + $at['every']) % $at['every'];

            return ($first === 0 ? "*/{$at['every']}" : $list(range($first, 59, $at['every']))).' * * * *';
        }
        if ($at['kind'] === 'hours') {
            $minute = $at['minute'] + $shift;
            $hours = array_map(fn (int $hour): int => ((intdiv($hour * 60 + $minute + 2880, 60) % 24) + 24) % 24, range(0, 23, $at['every']));
            sort($hours);
            $plain = $at['every'] === 1 ? '*' : ($hours[0] === 0 ? "*/{$at['every']}" : $list($hours));

            return (($minute % 60) + 60) % 60 ." $plain * * *";
        }
        $minutes = $hours = $days = [];
        foreach ($at['times'] as $time) {
            $all = (int) substr($time, 0, 2) * 60 + (int) substr($time, 3) + $shift;
            $days[] = (int) floor($all / 1440);
            $all = ($all % 1440 + 1440) % 1440;
            $minutes[] = $all % 60;
            $hours[] = intdiv($all, 60);
        }
        // One line of the panel has one list of minutes for all its hours.
        throw_if(count(array_unique($minutes)) > 1, new Refused('minutes_differ'));
        $line = $minutes[0].' '.$list($hours);
        if ($at['kind'] === 'daily') {
            return "$line * * *";
        }
        throw_if(count(array_unique($days)) > 1, new Refused('over_midnight', 422, ['zone' => $panel]));
        if ($at['kind'] === 'weekly') {
            return "$line * * ".$list(array_map(fn (int $day): int => ($day + $days[0] + 7) % 7, $at['days']));
        }
        // The day before the last one has no cron line, and a 29th would leave February out.
        throw_if(($at['day'] === 0 && $days[0] === -1) || $at['day'] + $days[0] > 28, new Refused('over_midnight', 422, ['zone' => $panel]));
        $day = match (true) {
            $at['day'] === 0 => $days[0] === 1 ? '1' : 'L',
            $at['day'] + $days[0] === 0 => 'L',
            default => (string) ($at['day'] + $days[0]),
        };

        return "$line $day * *";
    }
}
