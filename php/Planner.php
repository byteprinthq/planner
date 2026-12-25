<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Support\Facades\DB;

/** For other extensions. Ask only when Planner is there; docs/for-extensions.md has the lines to copy. */
final class Planner
{
    /** Whether planned work is going on at a server right now. Then other things that run by themselves had better wait. */
    public static function working(int $server): bool
    {
        return DB::table('plnr_works')->join('plnr_parts', 'plnr_parts.work_id', '=', 'plnr_works.id')->where('plnr_parts.server_id', $server)
            ->whereIn('plnr_works.status', ['running', 'held', 'stopping'])
            // One that was missed, or met another one, waits for somebody before it ever begins.
            ->whereNotNull('plnr_works.began_at')->whereNotIn('plnr_parts.status', ['done', 'out'])->exists();
    }
}
