<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Contracts\Servers\SendsServerCommands;
use Pterodactyl\Models\Server;
use Throwable;

/** A work whose time has not come yet: warns the players, and begins when it is time. */
final class Bell
{
    /** @return bool whether the work has begun */
    public static function ring(Work $work): bool
    {
        $now = time();
        if ($now >= $work->start_at) {
            return self::begin($work, $now);
        }
        $told = $work->told['minutes'] ?? [];
        $due = $work->tell['console'] ? array_values(array_filter(array_diff($work->tell['minutes'], $told), fn (int $minutes): bool => $work->start_at - $minutes * 60 <= $now)) : [];
        // First written down, then said: rather once too few than twice.
        $work->told = ['minutes' => [...$told, ...$due]] + $work->told;
        $work->ring();
        $work->save();
        $due === [] || self::warn($work, max(1, (int) round(($work->start_at - $now) / 60)));

        return false;
    }

    private static function begin(Work $work, int $now): bool
    {
        $ids = Part::query()->where('work_id', $work->id)->pluck('server_id')->all();
        $why = match (true) {
            $now - $work->start_at > Worker::LATE => 'missed',
            Works::meet($ids, $now, $now, $work->id, ['running', 'held', 'stopping']) !== null => 'overlap',
            default => null,
        };
        if (Work::query()->whereKey($work->id)->where('status', 'planned')->update($why === null ? ['status' => 'running', 'began_at' => $now, 'note' => null] : ['status' => 'held', 'note' => $why, 'wake_at' => null]) === 0) {
            return false;
        }
        $why === null || Tell::trouble($work->refresh());

        return $why === null;
    }

    private static function warn(Work $work, int $minutes): void
    {
        $until = time() + 40;
        $user = $work->user();
        $text = str_replace('{minutes}', (string) $minutes, $work->tell['text']);
        foreach (Server::query()->with(['node', 'egg', 'transfer'])->whereIn('id', DB::table('plnr_parts')->where('work_id', $work->id)->pluck('server_id')->all())->lazyById(100) as $server) {
            if (time() > $until) {
                return;
            }
            $with = $work->tell['with'] ?? Say::with($server);
            if ($with === null || Worker::hindered($work, $server, $user, ['type' => 'command']) !== null) {
                continue;
            }
            try {
                app(SendsServerCommands::class)->send($server, Say::line($with, $text));
            } catch (Throwable) {
                // It is off, so there is nobody to tell.
            }
        }
    }
}
