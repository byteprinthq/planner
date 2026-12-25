<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Exceptions\DisplayException;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Jobs\Schedule\RunTaskJob;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Task;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

/** Listens to the panel while it runs its schedules, and writes down what came of it. Nothing here may ever stop a schedule. */
final class Watch
{
    /** So many turns of one schedule are kept. */
    private const int KEEP = 200;

    /** The turn that failed in this process a moment ago; why, the queue tells only after that. */
    private static ?int $failed = null;

    public static function schedule(Schedule $schedule): void
    {
        if (! $schedule->wasChanged('is_processing')) {
            return;
        }
        if ($schedule->is_processing) {
            $id = DB::table('plnr_runs')->insertGetId(['server_id' => $schedule->server_id, 'schedule_id' => $schedule->id, 'name' => mb_substr((string) $schedule->name, 0, 191), 'hand' => ! $schedule->wasChanged('next_run_at'), 'status' => 'running', 'log' => '[]', 'began_at' => time()]);
            if ($id % 20 === 0) {
                $last = DB::table('plnr_runs')->where('schedule_id', $schedule->id)->orderByDesc('id')->skip(self::KEEP)->value('id');
                $last === null || DB::table('plnr_runs')->where('schedule_id', $schedule->id)->where('id', '<=', $last)->delete();
            }

            return;
        }
        $run = self::running($schedule->id);
        if ($run === null) {
            return;
        }
        // Whoever switches a schedule off or on ends its turn, too. Then the panel does not set when it last ran.
        if (! $schedule->wasChanged('last_run_at')) {
            self::end($run, 'stopped');

            return;
        }
        $status = DB::table('servers')->where('id', $schedule->server_id)->value('status');
        self::end($run, 'failed', match (true) {
            $status !== null => $status === 'suspended' ? 'suspended' : 'busy',
            $schedule->only_when_online && json_decode($run->log, true) === [] => 'offline',
            default => null,
        });
        self::$failed = $run->id;
    }

    public static function task(Task $task): void
    {
        if (! $task->wasChanged('is_queued') || $task->is_queued) {
            return;
        }
        $run = self::running($task->schedule_id);
        if ($run === null) {
            return;
        }
        $log = json_decode($run->log, true);
        $log[] = ['does' => $task->action, 'say' => mb_substr((string) $task->payload, 0, 100), 'at' => time(), 'may_fail' => (bool) $task->continue_on_failure]
            + ($task->action === 'backup' ? ['backup' => DB::table('backups')->where('server_id', $run->server_id)->where('created_at', '>=', Timed::stored(time() - 60))->orderByDesc('id')->value('uuid')] : []);
        if (count($log) > 50) {
            return;
        }
        $last = ! DB::table('tasks')->where('schedule_id', $task->schedule_id)->where('sequence_id', '>', $task->sequence_id)->exists();
        DB::table('plnr_runs')->where('id', $run->id)->update(['log' => json_encode($log)] + ($last ? ['status' => 'done', 'ended_at' => time()] : []));
    }

    /** The queue gave a step up after three tries. */
    public static function job(JobFailed $event): void
    {
        if (self::$failed === null || $event->job->resolveName() !== RunTaskJob::class) {
            return;
        }
        $id = self::$failed;
        self::$failed = null;
        [$note, $detail] = self::why($event->exception);
        DB::table('plnr_runs')->where('id', $id)->whereNull('note')->update(['note' => $note, 'detail' => $detail]);
    }

    /** @return array{string, string|null} a word there is a sentence for, and what the panel said */
    public static function why(Throwable $problem): array
    {
        return match (true) {
            // Wings says 502 when a command is meant for a server that is not running.
            $problem instanceof DaemonConnectionException => [$problem->getStatusCode() === 502 ? 'offline' : 'node', null],
            str_contains($problem::class, 'TooManyBackups') => ['backups_full', null],
            // The panel makes only so many backups of a server in ten minutes.
            $problem instanceof TooManyRequestsHttpException => ['backups_often', null],
            $problem instanceof DisplayException => ['refused', mb_substr(mb_scrub(substr($problem->getMessage(), 0, 2400)), 0, 300)],
            default => ['error', null],
        };
    }

    private static function running(int $schedule): ?object
    {
        return DB::table('plnr_runs')->where('schedule_id', $schedule)->orderByDesc('id')->limit(1)->get()->first(fn (object $run): bool => $run->status === 'running');
    }

    private static function end(object $run, string $status, ?string $note = null): void
    {
        DB::table('plnr_runs')->where('id', $run->id)->where('status', 'running')->update(['status' => $status, 'note' => $note, 'ended_at' => time()]);
    }
}
