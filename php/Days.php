<?php

declare(strict_types=1);

namespace Planner;

use DateTimeImmutable;
use DateTimeZone;

/** Days of a calendar on the wall as whole numbers, counted from 1970, and the moments in them. */
final class Days
{
    /** @var array<string, DateTimeZone> */
    private static array $zones = [];

    /** @var array<string, array<int, int|null>> */
    private static array $offsets = [];

    /** @var array<int, array{int, int, int, int}> */
    private static array $parts = [];

    /** The day a moment lies in. */
    public static function of(int $moment, string $zone): int
    {
        return (int) floor(($moment + self::zone($zone)->getOffset(new DateTimeImmutable("@$moment"))) / 86400);
    }

    /** @return array{int, int, int, int} year, month, day, day of the week (0 is Sunday) */
    public static function parts(int $day): array
    {
        if (count(self::$parts) > 2000) {
            self::$parts = [];
        }

        return self::$parts[$day] ??= array_map(intval(...), explode(' ', gmdate('Y n j w', $day * 86400)));
    }

    /** Seconds east of Greenwich all through a day; null when the clocks change in it. */
    public static function offset(int $day, string $zone): ?int
    {
        if (count(self::$offsets[$zone] ?? []) > 2000) {
            self::$offsets[$zone] = [];
        }
        if (array_key_exists($day, self::$offsets[$zone] ?? [])) {
            return self::$offsets[$zone][$day];
        }
        $at = fn (int $moment): int => self::zone($zone)->getOffset(new DateTimeImmutable("@$moment"));
        $first = $at($day * 86400);
        $begin = $at($day * 86400 - $first);
        $end = $at($day * 86400 - $first + 86400);

        return self::$offsets[$zone][$day] = $begin === $end && $begin === $first ? $begin : null;
    }

    /** The moment when the clock on the wall shows this. A time the clocks leave out comes an hour later; of one that comes twice it is the first. */
    public static function at(int $day, int $hour, int $minute, string $zone): int
    {
        $wall = $day * 86400 + $hour * 3600 + $minute * 60;
        $offset = self::offset($day, $zone);
        if ($offset !== null) {
            return $wall - $offset;
        }
        $at = fn (int $moment): int => self::zone($zone)->getOffset(new DateTimeImmutable("@$moment"));
        $before = $at($day * 86400 - 86400);
        foreach ([$before, $at($day * 86400 + 2 * 86400)] as $one) {
            if ($at($wall - $one) === $one) {
                return $wall - $one;
            }
        }

        return $wall - $before;
    }

    public static function zone(string $zone): DateTimeZone
    {
        return self::$zones[$zone] ??= new DateTimeZone($zone);
    }

    public static function known(mixed $zone): bool
    {
        return is_string($zone) && in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true);
    }

    /** The clock on the wall of a moment, "04:05". */
    public static function clock(int $moment, string $zone): string
    {
        return (new DateTimeImmutable("@$moment"))->setTimezone(self::zone($zone))->format('H:i');
    }
}
