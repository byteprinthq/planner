<?php

declare(strict_types=1);

namespace Planner;

/** Two things of one server that get into each other's way. */
final class Conflicts
{
    /** The first is still at work when the second begins, and that harms one of them. */
    private const array CLASH = [
        'backup' => ['restart', 'stop', 'backup', 'wipe', 'update', 'work'],
        'wipe' => ['restart', 'stop', 'start', 'backup', 'wipe', 'update', 'work'],
        'update' => ['restart', 'stop', 'start', 'backup', 'wipe', 'update', 'work'],
        'restart' => ['backup', 'restart', 'stop', 'wipe', 'update'],
        'stop' => [],
        // It harms nothing itself, but a wipe or an update must not meet it.
        'start' => [],
        'work' => ['restart', 'stop', 'backup', 'wipe', 'update', 'work'],
    ];

    /** Free time after something that is over, in seconds. */
    private const int AIR = 300;

    /**
     * @param list<Series> $all
     * @param array<int, true> $quiet works during which the panel's own schedules are left out
     * @return list<array<string, mixed>> one for each pair, however often it comes; the soonest first
     */
    public static function find(array $all, int $from, int $to, array $quiet = []): array
    {
        $servers = $byKey = [];
        foreach ($all as $series) {
            $byKey[$series->key] = $series;
            $marks = array_filter($series->marks, fn (array $mark): bool => isset(self::CLASH[$mark[1]]));
            if ($marks === [] || $series->server === 0 || $series->often()) {
                continue;
            }
            foreach ($series->between(max($from, $series->next ?? 0), $to) as $at) {
                foreach ($marks as $place => $mark) {
                    $servers[$series->server][] = [$at + $mark[0], $at + $mark[0] + $mark[2], $mark[1], $series->key, $place, $at];
                }
            }
        }
        $pairs = [];
        foreach ($servers as $server => $marks) {
            usort($marks, fn (array $a, array $b): int => $a[0] <=> $b[0] ?: Series::DOES[$b[2]] <=> Series::DOES[$a[2]] ?: $a[3] <=> $b[3]);
            foreach ($marks as $i => $first) {
                for ($j = $i + 1; isset($marks[$j]) && $marks[$j][0] < $first[1]; $j++) {
                    $second = $marks[$j];
                    if (! in_array($second[2], self::CLASH[$first[2]], true) || ($first[3] === $second[3] && ($first[5] !== $second[5] || $first[2] === $second[2]))
                        || self::spared($first, $second, $quiet)) {
                        continue;
                    }
                    $key = "$first[3]|$first[4]|$second[3]|$second[4]";
                    if (isset($pairs[$key])) {
                        $pairs[$key]['times']++;
                    } else {
                        $pairs[$key] = ['server' => $server, 'first' => self::side($first), 'second' => self::side($second), 'times' => 1];
                    }
                }
            }
        }
        foreach ($pairs as &$pair) {
            $pair['proposal'] = self::proposal($pair, $byKey, $servers[$pair['server']]);
        }
        unset($pair);
        usort($pairs, fn (array $a, array $b): int => $a['second']['at'] <=> $b['second']['at']);

        return $pairs;
    }

    /** @param array{int, int, string, string, int, int} $mark @return array<string, mixed> */
    private static function side(array $mark): array
    {
        return ['key' => $mark[3], 'mark' => $mark[4], 'does' => $mark[2], 'at' => $mark[0], 'until' => $mark[1]];
    }

    /** During planned work the schedules of the panel wait, so they cannot run into it. @param array<int, true> $quiet */
    private static function spared(array $first, array $second, array $quiet): bool
    {
        foreach ([[$first, $second], [$second, $first]] as [$work, $other]) {
            if (str_starts_with($work[3], 'w:') && isset($quiet[(int) substr($work[3], 2)]) && str_starts_with($other[3], 's:') && $other[5] >= $work[0]) {
                return true;
            }
        }

        return false;
    }

    /**
     * What would help, as something that can be done with one press: another time for one of the two, or a longer wait between two steps.
     *
     * @param array<string, Series> $all
     * @param list<array{int, int, string, string, int, int}> $marks everything heavy on this server
     * @return array<string, mixed>|null
     */
    private static function proposal(array $pair, array $all, array $marks): ?array
    {
        [$first, $second] = [$pair['first'], $pair['second']];
        if ($first['key'] === $second['key']) {
            // One schedule: its next step has to wait longer. The panel lets it wait 15 minutes at the most.
            $wait = (int) ceil(($first['until'] - $first['at'] + 60) / 60) * 60;

            return str_starts_with($first['key'], 's:') && $second['mark'] === $first['mark'] + 1 && $wait <= 900 ? ['key' => $first['key'], 'step' => $second['mark'], 'wait' => $wait] : null;
        }
        // The lighter of the two moves, later when it is the second, earlier when it is the first.
        $ways = [[$second, $first['until'] + self::AIR, 300], [$first, $second['at'] - ($first['until'] - $first['at']) - self::AIR, -300]];
        foreach ($ways as [$side, $moment, $step]) {
            $series = $all[$side['key']];
            $at = $series->at === null ? null : ($series->at['kind'] === 'cron' ? Cron::words($series->at['cron'], $series->at['zone']) : $series->at);
            if (! str_starts_with($series->key, 's:') || $at === null || ! in_array($at['kind'], ['daily', 'weekly', 'monthly'], true) || count($at['times']) !== 1) {
                continue;
            }
            $begin = $side['at'] - $series->marks[$side['mark']][0];
            $moment -= $series->marks[$side['mark']][0];
            $moment = $step > 0 ? (int) ceil($moment / 300) * 300 : intdiv($moment, 300) * 300;
            for ($try = 0; $try < 24; $try++, $moment += $step) {
                // On another day a weekly or monthly plan would mean something else.
                if (Days::of($moment, $at['zone']) !== Days::of($begin, $at['zone'])) {
                    break;
                }
                if ($moment > time() && ! self::meets($series, $moment, $marks)) {
                    return ['key' => $series->key, 'time' => Days::clock($moment, $at['zone']), 'at' => $moment, 'was' => $begin];
                }
            }
        }

        return null;
    }

    /** @param list<array{int, int, string, string, int, int}> $marks */
    private static function meets(Series $series, int $moment, array $marks): bool
    {
        foreach ($series->marks as [$after, $does, $takes]) {
            [$from, $to] = [$moment + $after, $moment + $after + $takes];
            foreach ($marks as $mark) {
                if ($mark[3] !== $series->key && (($mark[0] <= $from && $from < $mark[1] && in_array($does, self::CLASH[$mark[2]], true)) || ($from <= $mark[0] && $mark[0] < $to && in_array($mark[2], self::CLASH[$does] ?? [], true)))) {
                    return true;
                }
            }
        }

        return false;
    }
}
