<?php

// Schedules in plain words, skipping, conflicts, history, the calendar address, and who may do what. On people and servers of its own.
declare(strict_types=1);

require __DIR__.'/stand.php';

use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Schedule;
use Planner\Moments;
use Planner\Timed;

if (($argv[1] ?? '') === 'one') {
    // The same change twice at the same moment.
    [, , $start, $user, $server, $schedule, $mark] = $argv;
    usleep((int) max(0, ((float) $start - microtime(true)) * 1e6));
    [$code] = ask(Pterodactyl\Models\User::query()->findOrFail($user), 'PUT', "/api/client/servers/$server/extensions/planner/schedules/$schedule", ['name' => "By $mark ".getmypid(), 'mark' => $mark, 'at' => ['kind' => 'daily', 'times' => ['05:00'], 'zone' => 'UTC'], 'tasks' => [['action' => 'command', 'payload' => 'say '.getmypid()]]]);
    echo $code, "\n";
    exit;
}
register_shutdown_function(sweep(...));
sweep();
written();
$owner = person('owner');
$helper = person('helper');
$stranger = person('stranger');
$admin = person('admin', true);
$server = paper($owner, 'plan-test <b>one</b>');
$other = paper($stranger, 'plan-test other');
$to = fn (string $path = '', $which = null): string => '/api/client/servers/'.($which ?? $server)->uuid."/extensions/planner$path";
$new = fn (array $with = []): array => $with + ['name' => 'Night restart', 'on' => true, 'online' => false, 'at' => ['kind' => 'daily', 'times' => ['04:05'], 'zone' => 'Europe/Vienna'], 'tasks' => [['action' => 'command', 'payload' => 'say bye', 'time_offset' => 0], ['action' => 'power', 'payload' => 'restart', 'time_offset' => 60]]];

// Who gets in.
is('a stranger', 404, ask($stranger, 'GET', $to())[0]);
helper($helper, $server, ['websocket.connect', 'schedule.read']);
is('a helper without the right', 403, ask($helper, 'GET', $to())[0]);
helper($helper, $server, ['websocket.connect', 'ext.planner.view']);
is('a helper with the right to look', 200, ask($helper, 'GET', $to())[0]);
is('but not at schedules', [403, 'right'], (fn (array $a): array => [$a[0], $a[1]['stop'] ?? null])(ask($helper, 'GET', $to('/schedules'))));
is('the owner', 200, ask($owner, 'GET', $to())[0]);

// Making one.
[$code, $one] = ask($owner, 'POST', $to('/schedules'), $new());
is('made', 201, $code);
is('its words', ['daily', ['04:05'], 'Europe/Vienna'], [$one['at']['kind'] ?? null, $one['at']['times'] ?? null, $one['at']['zone'] ?? null]);
is('two steps', ['command', 'power'], array_column($one['tasks'] ?? [], 'action'));
$id = $one['id'];
$row = Schedule::query()->find($id);
$next = Moments::next(['kind' => 'daily', 'times' => ['04:05'], 'zone' => 'Europe/Vienna'], time());
is('next on the clock of Vienna', $next, $row->next_run_at->getTimestamp());
// The panel works out the next time itself: ours is put in its place, also in winter for summer.
Illuminate\Support\Facades\Date::setTestNow(Carbon\Carbon::parse('2027-03-27 12:00:00', 'UTC'));
$row->forceFill(['next_run_at' => $row->getNextRunDate()])->save();
Illuminate\Support\Facades\Date::setTestNow();
is('what the panel writes is put right', $next, $row->fresh()->next_run_at->getTimestamp());

is('an error is a word', [422, 'cron'], (fn (array $a): array => [$a[0], $a[1]['stop']])(ask($owner, 'POST', $to('/schedules'), $new(['at' => ['kind' => 'cron', 'cron' => 'rm -rf']]))));
is('a text without a name', [422, 'name'], (fn (array $a): array => [$a[0], $a[1]['stop']])(ask($owner, 'POST', $to('/schedules'), $new(['name' => '   ']))));
is('nothing at all', 422, ask($owner, 'POST', $to('/schedules'))[0]);
is('a power that does not exist', [422, 'step', 0], (fn (array $a): array => [$a[0], $a[1]['stop'], $a[1]['about']['step']])(ask($owner, 'POST', $to('/schedules'), $new(['tasks' => [['action' => 'power', 'payload' => 'explode']]]))));
is('no failed one is left behind', 1, Schedule::query()->where('server_id', $server->id)->count());

// Rights for every step.
helper($helper, $server, ['ext.planner.view', 'schedule.read', 'schedule.create', 'schedule.update']);
is('a command without the console', [403, 'control.console'], (fn (array $a): array => [$a[0], $a[1]['about']['right'] ?? null])(ask($helper, 'POST', $to('/schedules'), $new())));
is('and nothing stays', 1, Schedule::query()->where('server_id', $server->id)->count());
$all = $one['tasks'];
[$code, $two] = ask($helper, 'PUT', $to("/schedules/$id"), ['name' => 'Another name', 'mark' => $one['mark'], 'at' => $one['at'], 'tasks' => $all, 'on' => true]);
is('a new name takes no right for the steps', [200, 'Another name'], [$code, $two['name'] ?? $two]);
$all[0]['payload'] = 'op helper';
is('changing a command does', 403, ask($helper, 'PUT', $to("/schedules/$id"), ['name' => 'x', 'mark' => $two['mark'], 'at' => $one['at'], 'tasks' => $all])[0]);
is('it is as it was', 'say bye', DB::table('tasks')->where('schedule_id', $id)->orderBy('sequence_id')->value('payload'));
is('deleting takes its own right', 403, ask($helper, 'DELETE', $to("/schedules/$id"))[0]);
is('a schedule of another server', 404, ask($stranger, 'GET', $to('', $other).'/history')[0] === 200 ? ask($stranger, 'PUT', $to("/schedules/$id", $other), $new(['mark' => $two['mark']]))[0] : 0);

// Order of the steps, and old marks.
[$code, $three] = ask($owner, 'PUT', $to("/schedules/$id"), ['name' => 'Another name', 'mark' => $two['mark'], 'at' => $one['at'], 'tasks' => [$two['tasks'][1], ['action' => 'backup', 'payload' => '', 'time_offset' => 120], $two['tasks'][0]]]);
is('another order', [200, ['power', 'backup', 'command']], [$code, array_column($three['tasks'] ?? [], 'action')]);
is('somebody was faster', [409, 'changed'], (fn (array $a): array => [$a[0], $a[1]['stop'] ?? null])(ask($owner, 'PUT', $to("/schedules/$id"), $new(['mark' => $two['mark']]))));
$codes = twice(__FILE__, [$owner->id, $server->uuid, $id, $three['mark']]);
sort($codes);
is('two at the same moment: one wins', ['200', '409'], $codes);
[, $list] = ask($owner, 'GET', $to('/schedules'));
is('one list', 1, count($list['schedules']));

// Skip once, twice, and back.
[, $four] = ask($owner, 'PUT', $to("/schedules/$id"), $new(['mark' => $list['schedules'][0]['mark']]));
[$code, $five] = ask($owner, 'POST', $to("/schedules/$id/skip"));
is('left out once', [200, 1, $next], [$code, count($five['skipped'] ?? []), $five['skipped'][0] ?? null]);
is('it comes a day later', Moments::next($one['at'], $next), $five['next']);
[, $six] = ask($owner, 'POST', $to("/schedules/$id/skip"));
is('and once more', 2, count($six['skipped']));
[, $seven] = ask($owner, 'PUT', $to("/schedules/$id"), $new(['name' => 'New name', 'mark' => $six['mark']] + ['tasks' => $six['tasks']]));
is('another name keeps it', 2, count($seven['skipped'] ?? []));
[, $eight] = ask($owner, 'POST', $to("/schedules/$id/unskip"));
is('back again', [0, $next], [count($eight['skipped']), $eight['next']]);
for ($i = 0; $i < 10; $i++) {
    ask($owner, 'POST', $to("/schedules/$id/skip"));
}
is('ten times are enough', [422, 'skipped_enough'], (fn (array $a): array => [$a[0], $a[1]['stop'] ?? null])(ask($owner, 'POST', $to("/schedules/$id/skip"))));
ask($owner, 'POST', $to("/schedules/$id/unskip"));
[, $nine] = ask($owner, 'POST', $to("/schedules/$id/on"), ['on' => false]);
is('paused', [false, null], [$nine['on'], $nine['next']]);
is('no skipping while paused', [422, 'paused'], (fn (array $a): array => [$a[0], $a[1]['stop'] ?? null])(ask($owner, 'POST', $to("/schedules/$id/skip"))));
[, $ten] = ask($owner, 'POST', $to("/schedules/$id/on"), ['on' => true]);
is('on again, still on the clock of Vienna', [true, $next, 'Europe/Vienna'], [$ten['on'], $ten['next'], $ten['at']['zone']]);

// Somebody changes the line of cron in the panel's own page.
$row = Schedule::query()->find($id);
app(Pterodactyl\Contracts\Schedules\UpdatesSchedules::class)->update($row, ['name' => $row->name, 'is_active' => true, 'minute' => '0', 'hour' => '12', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*']);
is('the page of the panel counts', ['daily', ['12:00'], Timed::panel()], (fn (array $a): array => [$a['kind'], $a['times'], $a['zone']])(Timed::words(Schedule::query()->find($id))));

// A conflict, its sentence and the way out.
[, $backup] = ask($owner, 'POST', $to('/schedules'), $new(['name' => 'Backup', 'at' => ['kind' => 'daily', 'times' => ['11:55'], 'zone' => Timed::panel()], 'tasks' => [['action' => 'backup', 'payload' => '']]]));
$now = time();
[$code, $calendar] = ask($owner, 'GET', $to('/calendar'), ['from' => $now - 86400, 'to' => $now + 7 * 86400]);
is('the calendar', 200, $code);
is('seven days of two schedules', 14, count($calendar['times']));
$conflict = $calendar['conflicts'][0] ?? [];
is('the backup runs into the restart', ["s:{$backup['id']}", 'backup', "s:$id", 'restart'], [$conflict['first']['key'] ?? null, $conflict['first']['does'] ?? null, $conflict['second']['key'] ?? null, $conflict['second']['does'] ?? null]);
is('two weeks of it, said once', [1, 14], [count($calendar['conflicts']), $conflict['times'] ?? 0]);
$proposal = $conflict['proposal'] ?? [];
is('a proposal', ["s:$id", '12:10'], [$proposal['key'] ?? null, $proposal['time'] ?? null]);
is('not without the right', 403, ask(tap($helper, fn () => helper($helper, $server, ['ext.planner.view', 'schedule.read'])), 'POST', $to('/solve'), $proposal)[0]);
[$code] = ask($owner, 'POST', $to('/solve'), $proposal);
is('taken', 200, $code);
is('taken twice changes nothing', [409, 'changed'], (fn (array $a): array => [$a[0], $a[1]['stop'] ?? null])(ask($owner, 'POST', $to('/solve'), $proposal)));
[, $calendar] = ask($owner, 'GET', $to('/calendar'), ['from' => $now, 'to' => $now + 7 * 86400]);
is('the way is free', [], $calendar['conflicts']);
is('a hundred years at once', [422, 'range'], (fn (array $a): array => [$a[0], $a[1]['stop'] ?? null])(ask($owner, 'GET', $to('/calendar'), ['from' => 1, 'to' => $now])));
helper($helper, $server, ['ext.planner.view']);
[, $calendar] = ask($helper, 'GET', $to('/calendar'), ['from' => $now, 'to' => $now + 7 * 86400]);
is('who may not see schedules sees none', [[], []], [$calendar['times'], $calendar['conflicts']]);

// What another extension adds, one that breaks, and rights of its own.
Event::listen('planner.entries', function (Planner\Entries $entries): void {
    throw new RuntimeException('broken on purpose');
});
Event::listen('planner.entries', function (Planner\Entries $entries) use ($server, $now): void {
    foreach ($entries->servers() ?? [$server->id] as $one) {
        $entries->add('sample', 'a', $one, "Nightly \u{202e}update\nx", $now + 3600, 20, 'update', 'control.stop', 'sample');
        $entries->add('sample', 'b', $one, 'For everybody', $now + 7200, 0, 'nonsense', null, '../../admin');
        $entries->add('sample', 'c', 1, 'Of a server nobody asked about', $now + 7200);
    }
});
[, $calendar] = ask($helper, 'GET', $to('/calendar'), ['from' => $now, 'to' => $now + 86400]);
is('only what this helper may see', [['For everybody', 'other', null]], array_map(fn (array $one): array => [$one['name'], $one['does'], $one['page']], array_values($calendar['series'])));
[, $calendar] = ask($owner, 'GET', $to('/calendar'), ['from' => $now, 'to' => $now + 86400]);
is('its name without tricks', true, in_array('Nightly update x', array_column($calendar['series'], 'name'), true));
Event::forget('planner.entries');

// The address of the calendar.
[, $link] = ask($owner, 'POST', $to('/link'));
$path = parse_url($link['link']['url'], PHP_URL_PATH);
$get = function (string $path) use (&$app, $kernel): Symfony\Component\HttpFoundation\Response {
    $app->forgetScopedInstances();
    $app['auth']->forgetGuards();
    $app->instance('request', $request = Illuminate\Http\Request::create($path));

    return $kernel->handle($request);
};
$answer = $get($path);
$text = (string) $answer->getContent();
is('it answers without a session', [200, 'text/calendar; charset=utf-8', false], [$answer->getStatusCode(), strtolower($answer->headers->get('Content-Type')), $answer->headers->has('Set-Cookie')]);
is('it is a calendar', [true, true], [str_starts_with($text, "BEGIN:VCALENDAR\r\n"), str_ends_with($text, "END:VCALENDAR\r\n")]);
is('sixty days of two schedules', true, substr_count($text, 'BEGIN:VEVENT') >= 118);
is('no line is too long', [], array_values(array_filter(explode("\r\n", $text), fn (string $line): bool => strlen($line) > 75)));
is('commas and marks in names', true, str_contains(str_replace("\r\n ", '', $text), 'X-WR-CALNAME:plan-test <b>one</b>\, Planner'));
[, $new2] = ask($owner, 'POST', $to('/link'));
is('renewed', true, $new2['link']['url'] !== $link['link']['url']);
is('the old one is worth nothing', 404, $get($path)->getStatusCode());
is('a guess', 404, $get('/extensions/planner/calendar/'.str_repeat('a', 48).'.ics')->getStatusCode());
helper($helper, $server, ['ext.planner.view', 'schedule.read']);
[, $theirs] = ask($helper, 'POST', $to('/link'));
$theirs = parse_url($theirs['link']['url'], PHP_URL_PATH);
is('a helper has another one', 200, $get($theirs)->getStatusCode());
Pterodactyl\Models\Subuser::query()->where('user_id', $helper->id)->delete();
is('which ends with the help', 404, $get($theirs)->getStatusCode());
ask($owner, 'DELETE', $to('/link'));
is('taken away', 404, $get(parse_url($new2['link']['url'], PHP_URL_PATH))->getStatusCode());
is('only for administrators', 403, ask($owner, 'GET', '/api/admin/extensions/planner/about')[0]);
[$code, $big] = ask($admin, 'POST', '/api/admin/extensions/planner/link');
is('one for all servers', 200, $get(parse_url($big['link']['url'], PHP_URL_PATH))->getStatusCode());
DB::table('users')->where('id', $admin->id)->update(['root_admin' => false]);
is('until the administrator is none', 404, $get(parse_url($big['link']['url'], PHP_URL_PATH))->getStatusCode());
DB::table('users')->where('id', $admin->id)->update(['root_admin' => true]);

// Plans closes it.
installed(true);
Plans\Plans::$open = false;
is('closed by Plans', 403, ask($owner, 'GET', $to())[0]);
Plans\Plans::$open = true;
Plans\Plans::$limits = ['link' => false, 'works' => 0];
is('no address in this plan', [403, 'no_links'], (fn (array $a): array => [$a[0], $a[1]['stop'] ?? null])(ask($owner, 'POST', $to('/link'))));
is('no work in this plan', 0, ask($owner, 'GET', $to())[1]['works']);
installed(false);

// A turn that never ended.
DB::table('schedules')->where('id', $id)->update(['is_processing' => true, 'updated_at' => Timed::stored(time() - 600)]);
is('ten minutes are nothing', [409, 'not_stuck'], (fn (array $a): array => [$a[0], $a[1]['stop'] ?? null])(ask($owner, 'POST', $to("/schedules/$id/release"))));
DB::table('schedules')->where('id', $id)->update(['updated_at' => Timed::stored(time() - 7200)]);
is('two hours are', 'stuck', collect(ask($owner, 'GET', $to('/schedules'))[1]['schedules'])->firstWhere('id', $id)['trouble']);
is('an administrator sees it', true, in_array($id, array_column(ask($admin, 'GET', '/api/admin/extensions/planner/troubles')[1]['standing'], 'id'), true));
is('let go', [200, null], (fn (array $a): array => [$a[0], $a[1]['trouble']])(ask($owner, 'POST', $to("/schedules/$id/release"))));
is('deleted', 204, ask($owner, 'DELETE', $to("/schedules/$id"))[0]);
is('no zone stays behind', 0, DB::table('plnr_times')->where('schedule_id', $id)->count());

$log = written();
is('nothing in the log of the panel but what was broken on purpose', [], array_values(array_filter(explode("\n", $log), fn (string $line): bool => preg_match('/\.(ERROR|CRITICAL|WARNING)/', $line) === 1 && ! str_contains($line, 'broken on purpose'))));
is('the panel did not give Planner up', false, str_contains($log, 'Failed to load "planner"'));
done();
