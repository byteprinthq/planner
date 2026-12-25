<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Contracts\Schedules\DeletesSchedules;
use Pterodactyl\Contracts\Schedules\ProcessesSchedules;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Throwable;

/** The page of one server. Every action asks for its own rights first. */
final class ServerController
{
    private const array RIGHTS = ['schedule.read', 'schedule.create', 'schedule.update', 'schedule.delete', 'control.console', 'control.start', 'control.stop', 'control.restart', 'backup.create', 'ext.planner.work'];

    /** What the page has to know once. */
    public function about(Request $request, Server $server): JsonResponse
    {
        $user = Guard::let($request, $server);

        return new JsonResponse([
            'zone' => Timed::panel(), 'now' => time(), 'rights' => array_values(array_filter(self::RIGHTS, fn (string $right): bool => $user->can($right, $server))),
            'works' => Options::works($server), 'links' => Options::links($server), 'days' => Options::days(), 'tasks' => (int) config('pterodactyl.client_features.schedules.per_schedule_task_limit', 10),
            'backups' => (int) $server->backup_limit !== 0, 'say' => Say::with($server), 'automation' => Sources::has('automation') && $user->can('ext.automation.view', $server),
        ]);
    }

    public function calendar(Request $request, Server $server): JsonResponse
    {
        $user = Guard::let($request, $server);

        return new JsonResponse(Calendar::of($server, $user, $request->integer('from'), $request->integer('to')));
    }

    public function schedules(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'schedule.read');
        $all = Schedule::query()->with('tasks')->where('server_id', $server->id)->orderBy('name')->get();
        Timed::know($all);
        $last = DB::table('plnr_runs')->whereIn('id', DB::table('plnr_runs')->where('server_id', $server->id)->whereNot('status', 'skipped')->groupBy('schedule_id')->selectRaw('MAX(id)'))->pluck('status', 'schedule_id');

        return new JsonResponse(['schedules' => $all->map(fn (Schedule $one): array => Schedules::shown($one) + ['went' => $last[$one->id] ?? null])->values()]);
    }

    public function store(Request $request, Server $server): JsonResponse
    {
        $user = Guard::let($request, $server, 'schedule.read', 'schedule.create', 'schedule.update');

        return new JsonResponse(Schedules::shown(Schedules::save(null, $request->all(), $server, $user)), 201);
    }

    public function update(Request $request, Server $server, int $schedule): JsonResponse
    {
        $user = Guard::let($request, $server, 'schedule.read', 'schedule.update');

        return new JsonResponse(Schedules::shown(Schedules::save($this->find($server, $schedule), $request->all(), $server, $user)));
    }

    public function destroy(Request $request, Server $server, int $schedule, DeletesSchedules $deletes): JsonResponse
    {
        Guard::let($request, $server, 'schedule.delete');
        $deletes->delete($this->find($server, $schedule));

        return new JsonResponse(status: 204);
    }

    /** on, skip, unskip, run or release */
    public function act(Request $request, Server $server, int $schedule, string $what, ProcessesSchedules $processes): JsonResponse
    {
        $user = Guard::let($request, $server, 'schedule.read', 'schedule.update');
        $found = $this->find($server, $schedule);
        if ($what === 'on') {
            Schedules::turn($found, $request->boolean('on'));
        } elseif ($what === 'skip') {
            $at = Skip::more($found);
            Activity::event('server:planner.skip')->subject($server, $found)->property(['name' => $found->name, 'time' => gmdate('c', $at)])->log();
        } elseif ($what === 'unskip') {
            Skip::undo($found);
            Activity::event('server:planner.unskip')->subject($server, $found)->property('name', $found->name)->log();
        } elseif ($what === 'release') {
            Schedules::release($found);
            Activity::event('server:planner.release')->subject($server, $found)->property('name', $found->name)->log();
        } else {
            throw_if($found->tasks->isEmpty(), new Refused('steps'));
            throw_if($found->is_processing, new Refused('running', 409));
            throw_if($server->status !== null, new Refused('server_busy', 409));
            try {
                $processes->process($found, true);
            } catch (Throwable $problem) {
                [$note] = Watch::why($problem);
                DB::table('plnr_runs')->where('schedule_id', $found->id)->where('began_at', '>=', time() - 60)->where('status', 'failed')->whereNull('note')->update(['note' => $note]);
                $note === 'error' && report($problem);
                throw new Refused("ran_$note", 409);
            }
        }

        return new JsonResponse(Schedules::shown($this->find($server, $schedule)));
    }

    /** The next times of something that is still being written, and the line of cron it comes to. */
    public function times(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'schedule.read');
        $at = Shape::at((array) $request->input('at'));
        $times = Moments::several($at, time(), 5);

        return new JsonResponse(['times' => $times, 'cron' => implode(' ', Timed::fields($at)), 'words' => $at['kind'] === 'cron' ? Cron::words($at['cron'], $at['zone']) : $at]);
    }

    /** Takes the proposal for a conflict: another time, or a longer wait before a step. */
    public function solve(Request $request, Server $server): JsonResponse
    {
        $user = Guard::let($request, $server, 'schedule.read', 'schedule.update');

        return new JsonResponse(Schedules::shown(Schedules::solve($request->all(), $server, $user)));
    }

    public function history(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'schedule.read');

        return new JsonResponse(History::page($server, $request->integer('schedule') ?: null, $request->boolean('trouble'), $request->integer('before') ?: null));
    }

    public function works(Request $request, Server $server): JsonResponse
    {
        $user = Guard::let($request, $server);
        $ids = DB::table('plnr_parts')->where('server_id', $server->id)->pluck('work_id');
        $all = Work::query()->whereIn('id', $ids)->orderByRaw("status in ('done', 'cancelled')")->orderByRaw("if(status in ('done', 'cancelled'), -start_at, start_at)")->limit(50)->get();
        $parts = Part::query()->where('server_id', $server->id)->whereIn('work_id', $all->modelKeys())->get()->keyBy('work_id');

        return new JsonResponse(['works' => $all->map(fn (Work $work): array => $this->work($user, $server, $work, $parts->get($work->id)))->values()]);
    }

    /**
     * How the work is done is for those who may plan it. The text of commands is for those who may use the console as well and see the schedules of the
     * panel, where commands stand too, and for whoever wrote it. What an administrator does to many servers shows their people when it is and how it
     * stands, nothing else.
     *
     * @return array<string, mixed>
     */
    private function work(User $user, Server $server, Work $work, ?Part $part): array
    {
        return $work->server_id !== null && $user->can('ext.planner.work', $server)
            ? $work->whole($user->can('control.console', $server) && ($work->user_id === $user->id || $user->can('schedule.read', $server))) + ['part' => $part?->whole()]
            : $work->outline() + ['part' => $part?->outline()];
    }

    public function plan(Request $request, Server $server): JsonResponse
    {
        $user = Guard::let($request, $server, 'ext.planner.work');
        $work = Works::save(null, $request->all(), $server, $user);
        Tell::planned($work);
        Works::log('planned', $work, $server);

        return new JsonResponse($this->work($user, $server, $work->refresh(), $work->parts()->first()), 201);
    }

    public function change(Request $request, Server $server, int $work): JsonResponse
    {
        $user = Guard::let($request, $server, 'ext.planner.work');
        $saved = Works::save($this->mine($server, $work), $request->all(), $server, $user);
        $saved->moved && Tell::moved($saved);
        Works::log('changed', $saved, $server);

        return new JsonResponse($this->work($user, $server, $saved->refresh(), $saved->parts()->first()));
    }

    /** begin, off, go, again, skip or leave */
    public function steer(Request $request, Server $server, int $work, string $what): JsonResponse
    {
        $user = Guard::let($request, $server, 'ext.planner.work');
        $found = $this->mine($server, $work);
        // It goes on in the name of this person, who then needs every right it takes. Calling it off starts again what it has stopped.
        $rights = $what !== 'off' ? Shape::rights($found->steps, $found->tell, $found->quiet) : ($found->status !== 'planned' && in_array('stop', array_column($found->steps, 'type'), true) ? ['control.start'] : []);
        foreach ($rights as $right) {
            throw_unless($user->can($right, $server), new Refused('right', 403, ['right' => $right]));
        }
        match ($what) {
            'begin' => Works::begin($found, $user),
            'off' => Works::off($found),
            default => Works::steer($found, $user, $what, null),
        };
        Works::log($what, $found, $server);

        return new JsonResponse($this->work($user, $server, $found->refresh(), $found->parts()->first()));
    }

    public function link(Request $request, Server $server): JsonResponse
    {
        $user = Guard::let($request, $server);
        throw_unless(Options::links($server), new Refused('no_links', 403));
        if ($request->isMethod('delete')) {
            Links::drop($user, $server->id);
        } elseif ($request->isMethod('post')) {
            Links::make($user, $server->id);
        }

        return new JsonResponse(['link' => Links::of($user, $server->id)]);
    }

    private function find(Server $server, int $schedule): Schedule
    {
        return Schedule::query()->with('tasks')->where('server_id', $server->id)->findOrFail($schedule);
    }

    private function mine(Server $server, int $work): Work
    {
        return Work::query()->where('server_id', $server->id)->findOrFail($work);
    }
}
