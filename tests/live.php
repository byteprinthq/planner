<?php

// Planned work on real servers with a real Wings. Arguments: the names of two servers of a test panel that may be stopped and started.
declare(strict_types=1);

require __DIR__.'/stand.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Planner\Nodes;
use Planner\Part;
use Planner\Work;
use Planner\Worker;
use Planner\Works;
use Pterodactyl\Contracts\Backups\DeletesBackups;
use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

if (($argv[1] ?? '') === 'one') {
    [, , $start, $id] = $argv;
    usleep((int) max(0, ((float) $start - microtime(true)) * 1e6));
    config(['backups.throttles.period' => 0]);
    Queue::fake();
    Notification::fake();
    Worker::turn((int) $id);
    echo "ok\n";
    exit;
}
[$a, $b] = array_map(fn (string $name): Server => Server::query()->with('node')->where('name', $name)->firstOrFail(), [$argv[1] ?? 'Survival', $argv[2] ?? 'Creative']);
Queue::fake();
Notification::fake();
// The panel allows two backups in ten minutes. That is tried at the end; until then it does not count, in this process only.
$period = config('backups.throttles.period');
config(['backups.throttles.period' => 0]);
$admin = User::query()->where('root_admin', true)->orderBy('id')->firstOrFail();
$made = [];
register_shutdown_function(function () use (&$made): void {
    DB::table('plnr_works')->whereIn('id', $made)->delete();
});
// Backups of an earlier run would fill the places of the server.
$tidy = fn () => Backup::query()->where('name', 'like', 'plan-live (#%')->get()->each(fn (Backup $one) => rescue(fn () => app(DeletesBackups::class)->delete($one)));
$tidy();
$state = fn (Server $server): string => Nodes::states([$server->id => $server])[$server->id]['state'] ?? 'silent';
$until = function (callable $good, int $seconds = 90): bool {
    for ($end = time() + $seconds; time() < $end; sleep(1)) {
        if ($good()) {
            return true;
        }
    }

    return false;
};
$power = fn (Server $server, string $signal) => app(SendsServerPower::class)->send($server, $signal);
$plan = function (array $servers, array $steps, array $with = []) use ($admin, &$made): Work {
    $work = Works::save(null, $with + ['title' => 'plan-live', 'zone' => 'UTC', 'start' => time(), 'minutes' => 30, 'servers' => array_map(fn (Server $one): int => $one->id, $servers), 'steps' => $steps, 'tell' => []], null, $admin);
    $made[] = $work->id;
    $work->update(['status' => 'running', 'began_at' => time()]);

    return $work;
};
$run = function (Work $work, int $seconds = 240): string {
    for ($end = time() + $seconds; time() < $end;) {
        $wait = Worker::turn($work->id);
        if ($wait === null) {
            break;
        }
        sleep(min(3, $wait));
    }

    return $work->refresh()->status;
};
$off = fn (Work $work) => Work::query()->whereKey($work->id)->update(['status' => 'done']);
$did = fn (Work $work, Server $server): array => array_column(Part::query()->where('work_id', $work->id)->where('server_id', $server->id)->first()->log, 'does');
foreach ([$a, $b] as $server) {
    $state($server) === 'running' || $power($server, 'start');
}
is('both run', true, $until(fn (): bool => $state($a) === 'running' && $state($b) === 'running'));

// The test takes longer than one command may on some machines, so its second half can be asked for alone.
if (($argv[3] ?? '') === 'rest') {
    goto rest;
}

// Everything in one plan; the second server was off before and stays off.
$power($b, 'stop');
$until(fn (): bool => $state($b) === 'offline');
$before = Nodes::states([$a->id => $a])[$a->id]['uptime'];
$all = [['type' => 'stop'], ['type' => 'backup'], ['type' => 'start'], ['type' => 'check']];
$work = $plan([$a, $b], $all);
is('a whole plan', 'done', $run($work));
is('step by step', ['stop', 'backup', 'start', 'check'], $did($work, $a));
is('it runs anew', true, ($now = Nodes::states([$a->id => $a])[$a->id])['state'] === 'running' && $now['uptime'] >= Worker::STAYS && $now['uptime'] < 200);
is('what was off stays off', 'offline', $state($b));
$backups = fn (Work $work): int => DB::table('backups')->where('name', 'like', "%(#$work->id.%")->count();
is('one backup for each', 2, $backups($work));

// Two processes at the same moment.
$work = $plan([$a], [['type' => 'backup'], ['type' => 'command', 'text' => 'say plan-live']]);
is('both finish', ['ok', 'ok'], twice(__FILE__, [$work->id]));
is('and the plan is done', 'done', $run($work));
is('one backup, one command', [1, ['backup', 'command']], [$backups($work), $did($work, $a)]);

// A worker that died between writing down "sending" and the answer.
$die = function (Work $work, array $data) use ($a): Part {
    $part = Part::query()->where('work_id', $work->id)->where('server_id', $a->id)->first();
    $part->fill(['status' => 'busy', 'data' => $data + ['since' => time(), 'sending' => true]])->save();

    return $part;
};
$work = $plan([$a], [['type' => 'command', 'text' => 'say twice?']]);
$part = $die($work, []);
is('a command is not sent twice, a person decides', ['held', 'unsure'], [$run($work), $part->refresh()->note]);
Works::steer($work->refresh(), $admin, 'skip', null);
is('left out by hand', 'done', $run($work));
$work = $plan([$a], [['type' => 'backup']]);
$die($work, []);
app(Pterodactyl\Contracts\Backups\InitiatesBackups::class)->setIgnoredFiles([])->initiate($a, "plan-live (#$work->id.0)");
is('a backup that had begun is found again', ['done', 1], [$run($work), $backups($work)]);
$work = $plan([$a], [['type' => 'stop'], ['type' => 'start']]);
$die($work, ['was_on' => true, 'off' => true]);
is('a stop that never arrived is sent', ['done', 'running'], [$run($work), $state($a)]);

// Waiting for a person, and called off in the middle: it is started again.
$work = $plan([$a], [['type' => 'stop'], ['type' => 'hold', 'text' => 'change the disk'], ['type' => 'start']]);
is('it waits', ['held', 'wait', 'offline'], [$run($work), $work->note, $state($a)]);
Works::steer($work, $admin, 'go', null);
is('and goes on', ['done', 'running'], [$run($work), $state($a)]);
$work = $plan([$a], [['type' => 'stop'], ['type' => 'hold', 'text' => ''], ['type' => 'start']]);
$run($work);
Works::off($work);
is('called off', ['cancelled', 'running'], [$run($work), $state($a)]);
$again = null;
try {
    Works::steer($work->refresh(), $admin, 'go', null);
} catch (Planner\Refused $refused) {
    $again = $refused->getMessage();
}
is('what is over cannot go on', 'over', $again);

// One after the other.
$power($b, 'start');
$until(fn (): bool => $state($b) === 'running');
$work = $plan([$a, $b], [['type' => 'restart'], ['type' => 'check']], ['pace' => 'each']);
$both = 0;
for ($end = time() + 300; time() < $end && Worker::turn($work->id) !== null;) {
    $both = max($both, Part::query()->where('work_id', $work->id)->where('status', 'busy')->count());
}
is('one server after the other', ['done', 1], [$work->refresh()->status, $both]);
is('both restarted', [['restart', 'check'], ['restart', 'check']], [$did($work, $a), $did($work, $b)]);

// The same servers twice at once.
$work = $plan([$a], [['type' => 'wait', 'minutes' => 1]]);
$word = null;
try {
    $plan([$a, $b], [['type' => 'stop']]);
} catch (Planner\Refused $refused) {
    $word = $refused->getMessage();
}
is('two plans for one server', 'overlap', $word);
$off($work);

// It falls over right after the start: that is no success.
// (Its image is one that does not exist, so its machine cannot start it.)
rest:
$real = DB::table('servers')->where('id', $b->id)->value('image');
register_shutdown_function(fn () => DB::table('servers')->where('id', $b->id)->update(['image' => $real]));
DB::table('servers')->where('id', $b->id)->update(['image' => '~byteprint-none:1']);
$work = $plan([$b], [['type' => 'stop'], ['type' => 'start'], ['type' => 'check']]);
$ended = $run($work, 300);
is('a server that does not come up is not called done', ['held', 'down'], [$ended, Part::query()->where('work_id', $work->id)->value('note')]);
DB::table('servers')->where('id', $b->id)->update(['image' => $real]);
Works::steer($work->refresh(), $admin, 'again', null);
is('tried again after the repair', 'done', $run($work, 300));

// More backups than the panel makes: it holds and says why.
config(['backups.throttles.period' => $period]);
$work = $plan([$a], [['type' => 'backup']]);
is('too many backups in a short time', ['held', 'backups_often'], [$run($work), Part::query()->where('work_id', $work->id)->value('note')]);
$off($work);

// A server that is deleted in the middle.
$gone = paper($owner = person('owner'), 'plan-live gone');
register_shutdown_function(sweep(...));
$work = $plan([$a, $gone], [['type' => 'wait', 'minutes' => 1], ['type' => 'command', 'text' => 'say still here']]);
Worker::turn($work->id);
DB::table('servers')->where('id', $gone->id)->delete();
is('the others go on without it', 'done', $run($work, 150));
is('and it says so', 'gone', Part::query()->where('work_id', $work->id)->where('server_id', $gone->id)->value('note'));
$tidy();
done();
