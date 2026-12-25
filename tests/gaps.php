<?php

// Ways around a right that were open once. Each stays closed.
declare(strict_types=1);

require __DIR__.'/stand.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Planner\Letter;
use Planner\Part;
use Planner\Post;
use Planner\Spread;
use Planner\Timed;
use Planner\Work;
use Planner\Worker;
use Planner\Works;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;

register_shutdown_function(sweep(...));
sweep();
Queue::fake();
Notification::fake();
$owner = person('owner');
$helper = person('helper');
$admin = person('admin', true);
$server = paper($owner);
$to = "/api/client/servers/$server->uuid/extensions/planner";
$secret = 'CANARY-rcon-password';
$holds = fn (mixed $answer): bool => str_contains((string) json_encode($answer), 'CANARY');
$stop = fn (array $answer): array => [$answer[0], $answer[1]['stop'] ?? null];
$plan = fn (array $with = []): array => $with + ['title' => 'New disks', 'about' => 'We put new disks in', 'zone' => 'UTC', 'start' => time() + 7200, 'minutes' => 60, 'quiet' => true,
    'tell' => ['console' => true, 'minutes' => [10], 'text' => 'Work in {minutes} minutes', 'with' => "CANARY-tell {text}", 'people' => true], 'steps' => [['type' => 'command', 'text' => $secret], ['type' => 'stop'], ['type' => 'start']]];

// 1. Commands of planned work.
[$code, $made] = ask($owner, 'POST', "$to/works", $plan());
is('the owner plans', 201, $code);
is('and reads the commands', true, $holds($made));
$see = function (array $rights) use ($helper, $server, $to): array {
    helper($helper, $server, $rights);

    return ask($helper, 'GET', "$to/works")[1]['works'][0] ?? [];
};
$part = Part::query()->where('work_id', $made['id'])->first();
$part->note('command', false, 'refused');
$part->save();
$seen = $see(['ext.planner.view']);
is('who may only look sees when and what for', ['New disks', 'We put new disks in'], [$seen['title'] ?? null, $seen['about'] ?? null]);
is('not the commands', false, $holds($seen));
is('nor steps, warnings, order, marks', [], array_intersect(['steps', 'tell', 'pace', 'at_once', 'quiet', 'mark'], array_keys($seen)));
is('nor what was done step by step', [], array_intersect(['log', 'step'], array_keys($seen['part'] ?? [])));
$seen = $see(['ext.planner.view', 'ext.planner.work']);
is('who plans sees the steps', ['command', 'stop', 'start'], array_column($seen['steps'] ?? [], 'type'));
is('but no command without the console', false, $holds($seen));
is('and that there is one', true, $seen['steps'][0]['hidden'] ?? null);
is('nor with the console and no right to the schedules', false, $holds($see(['ext.planner.view', 'ext.planner.work', 'control.console'])));
is('with the console and the schedules, too', true, $holds($see(['ext.planner.view', 'ext.planner.work', 'control.console', 'schedule.read'])));
is('the console alone is not enough', false, $holds($see(['ext.planner.view', 'control.console'])));
$all = [];
foreach (['ext.planner.view', 'ext.planner.work'] as $right) {
    helper($helper, $server, array_unique(['ext.planner.view', $right]));
    foreach (['/', '/calendar', '/history', '/schedules', '/works'] as $path) {
        $all[] = ask($helper, 'GET', $to.$path, ['from' => time() - 86400, 'to' => time() + 86400])[1];
    }
}
is('nowhere else either', false, $holds($all));
$guess = substr(sha1(json_encode([$made['title'], $made['about'], $made['start'], $made['minutes'], $made['zone'], $made['tell'], $made['steps'], $made['pace'], $made['at_once'], $made['quiet'], $made['status']])), 0, 16);
is('a mark is no hash to guess commands with', false, $guess === $made['mark']);

// Leaving the panel's schedules out changes them.
helper($helper, $server, ['ext.planner.view', 'ext.planner.work', 'control.stop', 'control.start']);
$small = ['tell' => [], 'steps' => [['type' => 'stop'], ['type' => 'start']], 'start' => time() + 86400 * 3];
is('quiet takes schedule.update', [403, 'right'], $stop(ask($helper, 'POST', "$to/works", $plan($small))));
is('without quiet it goes', 201, ask($helper, 'POST', "$to/works", $plan(['quiet' => false] + $small))[0]);

// 2. The proposal for a conflict.
$steps = [['action' => 'backup', 'payload' => ''], ['action' => 'power', 'payload' => 'restart', 'time_offset' => 60], ['action' => 'command', 'payload' => 'say x', 'time_offset' => 5]];
[, $one] = ask($owner, 'POST', "$to/schedules", ['name' => 'Both', 'at' => ['kind' => 'daily', 'times' => ['04:00'], 'zone' => 'UTC'], 'tasks' => $steps]);
$proposal = ask($owner, 'GET', "$to/calendar", ['from' => time(), 'to' => time() + 86400])[1]['conflicts'][0]['proposal'] ?? [];
is('the restart waits for the backup', 1, $proposal['step'] ?? null);
helper($helper, $server, ['ext.planner.view', 'schedule.read', 'schedule.update']);
is('a wait before a restart takes the right to restart', [403, 'right'], $stop(ask($helper, 'POST', "$to/solve", $proposal)));
$offset = fn (int $place): int => (int) DB::table('tasks')->where('schedule_id', $one['id'])->where('sequence_id', $place + 1)->value('time_offset');
is('nothing was written', 60, $offset(1));
is('another wait than the one proposed', [409, 'changed'], $stop(ask($owner, 'POST', "$to/solve", ['wait' => 5] + $proposal)));
is('another step', [409, 'changed'], $stop(ask($owner, 'POST', "$to/solve", ['step' => 2] + $proposal)));
is('a time nobody proposed', [409, 'changed'], $stop(ask($owner, 'POST', "$to/solve", ['key' => "s:{$one['id']}", 'time' => '09:00', 'was' => $one['next']])));
helper($helper, $server, ['ext.planner.view', 'schedule.read', 'schedule.update', 'control.restart']);
is('with the right', 200, ask($helper, 'POST', "$to/solve", $proposal)[0]);
is('written', $proposal['wait'], $offset(1));
is('by the way of the panel', true, DB::table('activity_logs')->where('event', 'server:task.update')->where('actor_id', $helper->id)->exists());
is('once', [409, 'changed'], $stop(ask($helper, 'POST', "$to/solve", $proposal)));
// The order of the steps is theirs, too.
$now = ask($owner, 'GET', "$to/schedules")[1]['schedules'][0];
is('turning steps round takes their rights', [403, 'right'], $stop(ask($helper, 'PUT', "$to/schedules/{$one['id']}", ['tasks' => array_reverse($now['tasks'])] + $now)));

// 3. Who is told, at the moment it is sent.
$work = Work::query()->find($made['id']);
$people = function (string $about = 'planned') use ($work): array {
    Notification::fake();
    (new Post($work->id, $about, null))->handle();

    return collect(Notification::sentNotifications())->flatMap(fn (array $of): array => array_keys($of))->map(intval(...))->values()->all();
};
DB::table('plnr_works')->where('id', $work->id)->update(['user_id' => $admin->id]);
helper($helper, $server, ['websocket.connect']);
is('a helper who may not look is not told', [$owner->id], $people());
helper($helper, $server, ['ext.planner.view']);
$told = $people();
sort($told);
is('one who may is', [$owner->id, $helper->id], $told);
$letter = Letter::about($work->refresh(), 'planned', $helper);
is('it goes', true, method_exists($letter, 'shouldSend') && $letter->shouldSend($helper, 'mail'));
Subuser::query()->where('user_id', $helper->id)->delete();
is('unless the right went while it waited', false, ! method_exists($letter, 'shouldSend') || $letter->shouldSend($helper->fresh(), 'mail'));
installed(true);
Plans\Plans::$open = false;
is('nobody is told of what Plans has closed', [], $people());
Plans\Plans::$open = true;
installed(false);

// What runs later asks again.
helper($helper, $server, ['ext.planner.view', 'ext.planner.work', 'control.stop', 'control.start']);
$work = Work::query()->where('user_id', $helper->id)->first();
$work->update(['status' => 'running', 'quiet' => false]);
$part = Part::query()->where('work_id', $work->id)->first();
// The machine was silent when the step began, so nothing was sent yet; meanwhile the right is gone.
$part->fill(['status' => 'busy', 'data' => ['since' => time()]])->save();
helper($helper, $server, ['ext.planner.view', 'ext.planner.work']);
$go = new ReflectionMethod(Worker::class, 'go');
$go->invoke(null, $work, $part, Server::query()->find($server->id), ['type' => 'stop'], ['state' => 'running', 'uptime' => 100]);
is('a step that begins late asks for the right', ['held', 'rights'], [$part->status, $part->note]);
$quiet = Schedule::query()->find($one['id']);
$due = Timed::stored(time() + 30);
DB::table('schedules')->where('id', $quiet->id)->update(['next_run_at' => $due]);
$work->update(['quiet' => true]);
Worker::quiet($work);
is('and so does leaving schedules out', $due, DB::table('schedules')->where('id', $quiet->id)->value('next_run_at'));
$id = Spread::plan(['does' => ['restart'], 'zone' => 'UTC', 'from' => '08:00', 'to' => '09:00', 'nodes' => []], $admin);
DB::table('plnr_moves')->where('spread_id', $id)->where('server_id', '!=', $server->id)->delete();
$line = Timed::cron($quiet->fresh());
ask($admin, 'POST', "/api/admin/extensions/planner/spreads/$id/go");
DB::table('users')->where('id', $admin->id)->update(['root_admin' => false]);
Spread::move($id);
is('spreading ends with the rights of the administrator', $line, Timed::cron($quiet->fresh()));
DB::table('users')->where('id', $admin->id)->update(['root_admin' => true]);

// The address of the calendar is a key of its own.
helper($helper, $server, ['ext.planner.view', 'schedule.read']);
$key = $helper->createToken('plan-test', []);
is('a key tied to an address on the net makes no address for everywhere', 403, askKey($key->accessToken->identifier.$key->plainTextToken, 'POST', "$to/link")[0]);
$path = parse_url(ask($helper, 'POST', "$to/link")[1]['link']['url'], PHP_URL_PATH);
$get = function (string $path) use (&$app, $kernel): array {
    $app->forgetScopedInstances();
    $app['auth']->forgetGuards();
    $app->instance('request', $request = Illuminate\Http\Request::create($path));
    $response = $kernel->handle($request);

    return [$response->getStatusCode(), (string) $response->getContent()];
};
is('it holds the schedule', true, str_contains($get($path)[1], 'SUMMARY:Both'));
helper($helper, $server, ['ext.planner.view']);
is('a right taken away counts at once', [200, false], (fn (array $a): array => [$a[0], str_contains($a[1], 'SUMMARY:Both')])($get($path)));
Subuser::query()->where('user_id', $helper->id)->where('server_id', $server->id)->first()->delete();
is('without the server it is worth nothing', 404, $get($path)[0]);
helper($helper, $server, ['ext.planner.view', 'schedule.read']);
is('and stays so when the person comes back', 404, $get($path)[0]);
done();
