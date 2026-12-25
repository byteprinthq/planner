<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Contracts\Schedules\CreatesSchedules;
use Pterodactyl\Contracts\Schedules\CreatesScheduleTasks;
use Pterodactyl\Contracts\Schedules\DeletesScheduleTasks;
use Pterodactyl\Contracts\Schedules\UpdatesSchedules;
use Pterodactyl\Contracts\Schedules\UpdatesScheduleTasks;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Task;
use Pterodactyl\Models\User;

/** The panel's own schedules. They are written by the panel's own services, so its limits and its activity log stay true. */
final class Schedules
{
    /** Without a sign for so long, a turn is not going on any more. A step waits 15 minutes at the most and is tried three times. */
    public const int STUCK = 2700;

    /** The panel starts what is due within a minute. */
    public const int LATE = 600;

    /** @return array<string, mixed> */
    public static function shown(Schedule $schedule): array
    {
        $now = time();
        $at = Timed::words($schedule);
        $next = $schedule->is_active ? $schedule->next_run_at?->getTimestamp() : null;
        $tasks = $schedule->tasks->sortBy('sequence_id')->values();

        return [
            'id' => $schedule->id, 'name' => $schedule->name, 'on' => (bool) $schedule->is_active, 'online' => (bool) $schedule->only_when_online, 'at' => $at, 'cron' => Timed::cron($schedule),
            'next' => $next, 'then' => $next === null || $next <= $now ? [] : Moments::several($at, $next, 2), 'skipped' => Skip::skipped($schedule),
            'last' => $schedule->last_run_at?->getTimestamp(), 'busy' => (bool) $schedule->is_processing,
            'trouble' => self::stuck($schedule) ? 'stuck' : ($next !== null && $next < $now - self::LATE && ! $schedule->is_processing ? 'late' : ($tasks->isEmpty() ? 'empty' : null)),
            'tasks' => $tasks->map(fn (Task $task): array => ['id' => $task->id, 'action' => $task->action, 'payload' => (string) $task->payload, 'time_offset' => (int) $task->time_offset, 'continue_on_failure' => (bool) $task->continue_on_failure])->all(),
            'mark' => self::mark($schedule),
        ];
    }

    public static function stuck(Schedule $schedule): bool
    {
        return $schedule->is_processing && $schedule->updated_at->getTimestamp() < time() - self::STUCK;
    }

    /** What two people who change it at the same time are told apart by. */
    public static function mark(Schedule $schedule): string
    {
        return Guard::mark($schedule->name, Timed::words($schedule), (bool) $schedule->is_active, (bool) $schedule->only_when_online, $schedule->tasks->sortBy('sequence_id')->map(fn (Task $task): array => [$task->id, $task->action, $task->payload, $task->time_offset, $task->continue_on_failure])->values());
    }

    /** @param array<array-key, mixed> $in */
    public static function save(?Schedule $schedule, array $in, Server $server, User $user): Schedule
    {
        $name = Shape::name($in['name'] ?? null, 191);
        $at = Shape::at(is_array($in['at'] ?? null) ? $in['at'] : []);
        $tasks = Shape::tasks($in['tasks'] ?? null);
        Shape::must(count($tasks) <= (int) config('pterodactyl.client_features.schedules.per_schedule_task_limit', 10), 'steps_enough', ['most' => (int) config('pterodactyl.client_features.schedules.per_schedule_task_limit', 10)]);
        $ids = array_map(fn (mixed $one): ?int => is_array($one) && is_int($one['id'] ?? null) ? $one['id'] : null, $in['tasks']);
        $fields = ['name' => $name, 'is_active' => ($in['on'] ?? true) === true, 'only_when_online' => ($in['online'] ?? false) === true] + Timed::fields($at);

        return DB::transaction(function () use ($schedule, $in, $server, $user, $at, $tasks, $ids, $fields): Schedule {
            $old = collect();
            if ($schedule === null) {
                $schedule = app(CreatesSchedules::class)->create($server, $fields);
            } else {
                $schedule = Schedule::query()->with('tasks')->lockForUpdate()->findOrFail($schedule->id);
                throw_if(($in['mark'] ?? '') !== self::mark($schedule), new Refused('changed', 409));
                $old = $schedule->tasks->keyBy('id');
                $timed = Timed::words($schedule) != $at || $schedule->is_active !== $fields['is_active'];
                $kept = $schedule->next_run_at;
                DB::table('plnr_times')->where('schedule_id', $schedule->id)->delete();
                $schedule = app(UpdatesSchedules::class)->update($schedule, $fields);
            }
            Timed::put($schedule, $at);
            // Another name is no reason to forget that somebody left the next time out.
            if (isset($timed) && ! $timed && $kept !== null && $kept->isFuture()) {
                DB::table('schedules')->where('id', $schedule->id)->update(['next_run_at' => $kept->format('Y-m-d H:i:s')]);
            }
            self::tasks($schedule->refresh(), $tasks, $ids, $old, $server, $user);

            return $schedule->refresh()->load('tasks');
        });
    }

    /** Only what is different is touched, and only for that the person needs the right. */
    private static function tasks(Schedule $schedule, array $tasks, array $ids, mixed $old, Server $server, User $user): void
    {
        foreach ($old->except(array_filter($ids)) as $task) {
            app(DeletesScheduleTasks::class)->delete($schedule, $task);
        }
        // Whoever turns steps round decides when each of them happens. The page of the panel asks for the same right then.
        $kept = array_values(array_filter($ids, fn (?int $id): bool => $id !== null && $old->has($id)));
        $were = $old->sortBy('sequence_id')->keys()->filter(fn (int $id): bool => in_array($id, $kept, true))->values()->all();
        $order = [];
        foreach ($tasks as $place => $task) {
            $before = $old->pull($ids[$place] ?? 0);
            $same = $before !== null && $before->action === $task['action'] && (string) $before->payload === $task['payload'] && (int) $before->time_offset === $task['time_offset'] && (bool) $before->continue_on_failure === $task['continue_on_failure']
                && array_search($before->id, $kept, true) === array_search($before->id, $were, true);
            if ($same) {
                $order[] = $before->id;

                continue;
            }
            self::let($user, $server, $task['action'], $task['payload'], $place);
            throw_if($task['action'] === 'backup' && $server->backup_limit === 0, new Refused('no_backups', 422, ['step' => $place]));
            $order[] = ($before === null ? app(CreatesScheduleTasks::class)->create($schedule, $task) : app(UpdatesScheduleTasks::class)->update($schedule, $before, $task))->id;
        }
        foreach ($order as $place => $id) {
            DB::table('tasks')->where('id', $id)->where('sequence_id', '!=', $place + 1)->update(['sequence_id' => $place + 1]);
        }
    }

    /** The right the panel wants for a step of this kind. */
    private static function let(User $user, Server $server, string $action, string $payload, int $place): void
    {
        $right = Task::permissionForAction($action, $payload)?->value;
        throw_if($right !== null && ! $user->can($right, $server), new Refused('right', 403, ['right' => $right, 'step' => $place]));
    }

    /**
     * Another time for a schedule, or on and off, by the panel's own service and with everything else as it is.
     *
     * @param array<string, mixed> $at
     */
    public static function put(Schedule $schedule, array $at, bool $on): void
    {
        DB::transaction(function () use ($schedule, $at, $on): void {
            $fields = Timed::fields($at);
            DB::table('plnr_times')->where('schedule_id', $schedule->id)->delete();
            Timed::put(app(UpdatesSchedules::class)->update($schedule, ['name' => $schedule->name, 'is_active' => $on, 'only_when_online' => (bool) $schedule->only_when_online] + $fields), $at);
        });
    }

    public static function turn(Schedule $schedule, bool $on): void
    {
        self::put($schedule, Timed::words($schedule), $on);
    }

    /**
     * Takes the proposal for a conflict. Only what the calendar would propose to this person right now is taken, so this is no way to write anything else.
     *
     * @param array<array-key, mixed> $in
     */
    public static function solve(array $in, Server $server, User $user): Schedule
    {
        $want = array_intersect_key($in, ['key' => 1, 'time' => 1, 'was' => 1, 'step' => 1, 'wait' => 1]);
        $now = time();
        $all = Sources::server($server, $user, $now, $now + Calendar::AHEAD * 86400);
        $proposal = null;
        foreach (Conflicts::find($all, $now, $now + Calendar::AHEAD * 86400, Calendar::quiet()) as $conflict) {
            $one = array_diff_key($conflict['proposal'] ?? [], ['at' => 1]);
            // The same names and values, whatever their order.
            if ($one !== [] && $one == $want && array_all($one, fn (mixed $value, string $key): bool => $value === $want[$key])) {
                $proposal = $one;
                break;
            }
        }
        throw_if($proposal === null, new Refused('changed', 409));

        return DB::transaction(function () use ($proposal, $server, $user): Schedule {
            $schedule = Schedule::query()->with('tasks')->where('server_id', $server->id)->lockForUpdate()->findOrFail((int) substr($proposal['key'], 2));
            if (isset($proposal['time'])) {
                $at = Timed::words($schedule);
                throw_unless(($at['times'] ?? []) === [Days::clock($proposal['was'], $at['zone'])], new Refused('changed', 409));
                self::put($schedule, ['times' => [$proposal['time']]] + $at, (bool) $schedule->is_active);
            } else {
                $task = $schedule->tasks->sortBy('sequence_id')->values()->get($proposal['step']);
                throw_if($task === null, new Refused('changed', 409));
                self::let($user, $server, $task->action, (string) $task->payload, $proposal['step']);
                app(UpdatesScheduleTasks::class)->update($schedule, $task, ['action' => $task->action, 'payload' => (string) $task->payload, 'time_offset' => $proposal['wait'], 'continue_on_failure' => (bool) $task->continue_on_failure]);
            }

            return $schedule->refresh()->load('tasks');
        });
    }

    /** A turn that will never end keeps the panel from ever starting the schedule again. */
    public static function release(Schedule $schedule): void
    {
        DB::transaction(function () use ($schedule): void {
            $found = Schedule::query()->without('tasks')->lockForUpdate()->findOrFail($schedule->id);
            throw_unless(self::stuck($found), new Refused('not_stuck', 409));
            DB::table('tasks')->where('schedule_id', $found->id)->update(['is_queued' => false]);
            $next = Moments::next(Timed::words($found), time());
            $found->forceFill(['is_processing' => false] + ($next === null ? [] : ['next_run_at' => now()->setTimestamp($next)]))->save();
        });
    }
}
