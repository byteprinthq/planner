<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;

/** What the panel's schedules did, with what became of the backups they began. */
final class History
{
    private const int MOST = 1500;

    /** @return list<array<string, mixed>> */
    public static function between(Server $server, int $from, int $to): array
    {
        return self::shown(DB::table('plnr_runs')->where('server_id', $server->id)->where('began_at', '>=', $from)->where('began_at', '<', $to)->orderByDesc('began_at')->limit(self::MOST)->get());
    }

    /** One page, the newest first. @return array{runs: list<array<string, mixed>>, more: bool} */
    public static function page(Server $server, ?int $schedule, bool $trouble, ?int $before): array
    {
        $rows = DB::table('plnr_runs')->where('server_id', $server->id)
            ->when($schedule !== null, fn ($query) => $query->where('schedule_id', $schedule))
            ->when($trouble, fn ($query) => $query->whereIn('status', ['failed', 'stopped']))
            ->when($before !== null, fn ($query) => $query->where('id', '<', $before))
            ->orderByDesc('id')->limit(51)->get();

        return ['runs' => self::shown($rows->take(50)), 'more' => $rows->count() > 50];
    }

    /** @param Collection<int, object> $rows @return list<array<string, mixed>> */
    private static function shown(Collection $rows): array
    {
        $logs = $rows->mapWithKeys(fn (object $row): array => [$row->id => json_decode($row->log, true) ?? []]);
        $uuids = $logs->flatten(1)->pluck('backup')->filter()->unique()->values();
        $backups = collect();
        foreach ($uuids->chunk(500) as $some) {
            $backups = $backups->merge(DB::table('backups')->whereIn('uuid', $some->all())->get(['uuid', 'is_successful', 'completed_at', 'bytes']));
        }
        $backups = $backups->keyBy('uuid');

        return $rows->map(function (object $row) use ($logs, $backups): array {
            $status = $row->status;
            $end = $row->ended_at === null ? null : (int) $row->ended_at;
            $steps = array_map(function (array $step) use ($backups, &$status, &$end): array {
                $backup = $backups->get($step['backup'] ?? '');
                unset($step['backup']);
                if ($backup !== null) {
                    $done = Timed::read($backup->completed_at);
                    $good = $done === null ? null : (bool) $backup->is_successful;
                    $step += ['done' => $done, 'good' => $good, 'bytes' => (int) $backup->bytes];
                    // The panel calls a schedule done once the backup has begun.
                    $end = $end !== null && $done !== null ? max($end, $done) : $end;
                    $status = $status === 'done' && $good === false ? 'failed' : $status;
                }

                return $step;
            }, $logs[$row->id]);

            return ['id' => $row->id, 'schedule' => $row->schedule_id, 'name' => $row->name, 'hand' => (bool) $row->hand, 'status' => $status, 'note' => $row->note ?? ($status !== $row->status ? 'backup' : null), 'detail' => $row->detail, 'steps' => $steps, 'at' => (int) $row->began_at, 'end' => $end];
        })->values()->all();
    }

    /** Once a day. */
    public static function tidy(): void
    {
        $days = Options::days();
        do {
            $gone = DB::table('plnr_runs')->where('began_at', '<', time() - $days * 86400)->limit(5000)->delete();
        } while ($gone === 5000);
        // A turn whose end nobody heard of: the queue died with it.
        DB::table('plnr_runs')->where('status', 'running')->where('began_at', '<', time() - 86400)->update(['status' => 'failed', 'note' => 'lost', 'ended_at' => DB::raw('began_at')]);
        DB::table('plnr_works')->whereIn('status', ['done', 'cancelled'])->where('start_at', '<', time() - max($days, 30) * 86400)->delete();
        DB::table('plnr_spreads')->whereNot('status', 'moving')->where('made_at', '<', time() - max($days, 30) * 86400)->delete();
        Links::weed();
    }
}
