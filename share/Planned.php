<?php

// Copied from ext/planner/share, the same file in every extension that has it: change it there, not here.

declare(strict_types=1);

namespace __NAMESPACE__;

use Illuminate\Support\Facades\Event;
use Pterodactyl\Services\Extensions\ExtensionRepository;
use Throwable;

/** What the extension Planner offers. Without Planner, or if Planner fails, everything goes on as if it had never been there. */
final class Planned
{
    /** Whether somebody's planned work is going on at this server: then what runs by itself had better wait. */
    public static function working(int $server): bool
    {
        try {
            return class_exists(\Planner\Planner::class) && app(ExtensionRepository::class)->enabled()->has('planner') && \Planner\Planner::working($server);
        } catch (Throwable $trouble) {
            report($trouble);

            return false;
        }
    }

    /** In boot() of the provider. $tell gets a \Planner\Entries; it is called only when somebody opens a calendar. */
    public static function show(callable $tell): void
    {
        Event::listen('planner.entries', static function (object $entries) use ($tell): void {
            $tell($entries);
        });
    }
}
