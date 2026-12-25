<?php

declare(strict_types=1);

namespace Planner;

use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;

/** What the owner of the panel allows, and what the plan of a server says on top of it. */
final class Options
{
    /** The worker of the panel runs for hours and keeps the settings it read first. */
    public static function read(): void
    {
        Extensions::settings('planner')->all();
    }

    /** Whether people may plan work for their own servers, and how many at a time. 0: not at all. */
    public static function works(Server $server): int
    {
        return self::yes('people') ? max(0, (int) Allowed::limit($server, 'works', 5)) : 0;
    }

    public static function links(?Server $server = null): bool
    {
        return self::yes('links') && ($server === null || (bool) Allowed::limit($server, 'link', true));
    }

    /** So many heavy things in one hour are too many for a machine. */
    public static function full(): int
    {
        return self::number('full', 4);
    }

    public static function days(): int
    {
        return self::number('days', 90);
    }

    private static function yes(string $key): bool
    {
        return filter_var(Extensions::settings('planner')->get($key, true), FILTER_VALIDATE_BOOL);
    }

    /** A damaged number is the usual one. */
    private static function number(string $key, int $usual): int
    {
        $value = Extensions::settings('planner')->get($key, $usual);

        return is_numeric($value) && $value >= 1 ? (int) $value : $usual;
    }
}
