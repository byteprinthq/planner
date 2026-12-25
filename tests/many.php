<?php

// 500 servers with 5,000 schedules: how long each answer takes, how many questions it asks the database, how much memory it needs. And spreading them, for real and back.
declare(strict_types=1);

require __DIR__.'/stand.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Planner\Clock;
use Planner\Spread;
use Pterodactyl\Models\Schedule;

if (($argv[1] ?? '') === 'one') {
    usleep((int) max(0, ((float) $argv[2] - microtime(true)) * 1e6));
    Queue::fake();
    while (Spread::move((int) $argv[3])) {
    }
    echo "ok\n";
    exit;
}
register_shutdown_function(sweep(...));
sweep();
Queue::fake();
$admin = person('admin', true);
$owner = person('owner');
$servers = [];
for ($i = 0; $i < 500; $i++) {
    $servers[] = paper($owner, "plan-test $i")->id;
}
$rows = $tasks = [];
$now = now()->toDateTimeString();
$first = (int) DB::table('schedules')->max('id') + 1;
foreach ($servers as $n => $server) {
    for ($i = 0; $i < 10; $i++) {
        $kind = [['0', '4', '*'], ['5', '4', '*'], ['0', '*/6', '*'], ['*/30', '*', '*'], ['0', '19', '5'], ['15', '3', '*'], ['0', '12', '1,3'], ['30', '5', '0'], ['0', '20', '*'], ['45', '23', '*']][$i];
        $rows[] = ['id' => $id = $first + count($rows), 'server_id' => $server, 'name' => "Plan $i", 'cron_minute' => $kind[0], 'cron_hour' => $kind[1], 'cron_day_of_month' => '*', 'cron_month' => '*', 'cron_day_of_week' => $kind[2], 'is_active' => 1, 'is_processing' => 0, 'only_when_online' => 0, 'next_run_at' => now()->addHours(3)->toDateTimeString(), 'created_at' => $now, 'updated_at' => $now];
        $tasks[] = ['schedule_id' => $id, 'sequence_id' => 1, 'action' => $i === 0 ? 'backup' : ($i === 1 ? 'power' : 'command'), 'payload' => $i === 0 ? '' : ($i === 1 ? 'restart' : 'save-all'), 'time_offset' => 0, 'is_queued' => 0, 'continue_on_failure' => 0, 'created_at' => $now, 'updated_at' => $now];
    }
}
foreach (array_chunk($rows, 500) as $some) {
    DB::table('schedules')->insert($some);
}
foreach (array_chunk($tasks, 500) as $some) {
    DB::table('tasks')->insert($some);
}
echo count($servers).' servers, '.count($rows)." schedules\n";

$count = 0;
DB::listen(function () use (&$count): void {
    $count++;
});
$measure = function (string $what, callable $do, int $most) use (&$count): mixed {
    $best = INF;
    for ($i = 0; $i < 3; $i++) {
        [$count, $began] = [0, microtime(true)];
        $answer = $do();
        $best = min($best, microtime(true) - $began);
    }
    printf("%-34s %6.0f ms %4d questions %4d MB\n", $what, $best * 1000, $count, memory_get_peak_usage(true) >> 20);
    is("$what asks few questions", true, $count <= $most);

    return $answer;
};
$all = '/api/admin/extensions/planner';
$one = '/api/client/servers/'.DB::table('servers')->where('id', $servers[7])->value('uuid').'/extensions/planner';
$from = time();
$month = ['from' => $from, 'to' => $from + 35 * 86400, 'zone' => 'Europe/Vienna'];
$week = ['from' => $from, 'to' => $from + 7 * 86400, 'zone' => 'Europe/Vienna'];
is('the month', 200, $measure('all servers, a month', fn () => ask($admin, 'GET', "$all/month", $month), 40)[0]);
is('the day', 200, $measure('all servers, a day as a list', fn () => ask($admin, 'GET', "$all/day", ['to' => $from + 86400] + $month + ['page' => 1]), 40)[0]);
is('the hours', 200, $measure('all servers, full hours', fn () => ask($admin, 'GET', "$all/hours", ['zone' => 'Europe/Vienna']), 40)[0]);
is('the conflicts', 200, $measure('all servers, conflicts', fn () => ask($admin, 'GET', "$all/conflicts", ['zone' => 'Europe/Vienna']), 40)[0]);
is('one server', 200, $measure('one server, a month', fn () => ask($owner, 'GET', "$one/calendar", $month), 60)[0]);
is('its schedules', 200, $measure('one server, its schedules', fn () => ask($owner, 'GET', "$one/schedules"), 12)[0]);
$measure('the clock, nothing due', fn () => Clock::waits(), 1);
is('nothing is due', false, Clock::waits());

// Spreading.
$before = DB::table('schedules')->whereIn('server_id', $servers)->orderBy('id')->get(['id', 'cron_minute', 'cron_hour', 'cron_day_of_week'])->toJson();
$node = (int) DB::table('servers')->where('id', $servers[0])->value('node_id');
[$code, $made] = ask($admin, 'POST', "$all/spreads", ['does' => ['backup', 'restart'], 'zone' => 'UTC', 'from' => '01:00', 'to' => '07:00', 'nodes' => [$node]]);
is('a preview', 201, $code);
is('a preview changes nothing', $before, DB::table('schedules')->whereIn('server_id', $servers)->orderBy('id')->get(['id', 'cron_minute', 'cron_hour', 'cron_day_of_week'])->toJson());
$moves = DB::table('plnr_moves')->where('spread_id', $made['id'])->count();
is('nearly all are moved', true, $moves > 900);
$crowd = fn (): int => (int) DB::table('schedules')->join('tasks', 'tasks.schedule_id', 'schedules.id')->whereIn('server_id', $servers)->whereIn('action', ['backup', 'power'])->selectRaw('count(*) as many')->groupBy('cron_hour', 'cron_minute')->orderByDesc('many')->value('many');
$was = $crowd();
// Somebody changes one of them after the preview: that one is left alone.
$changed = (int) DB::table('plnr_moves')->where('spread_id', $made['id'])->value('schedule_id');
Schedule::query()->findOrFail($changed)->update(['cron_hour' => '11', 'cron_minute' => '11']);
is('begun', 200, ask($admin, 'POST', "$all/spreads/{$made['id']}/go")[0]);
$began = microtime(true);
is('two processes at once', ['ok', 'ok'], twice(__FILE__, [$made['id']]));
printf("%d schedules moved by two processes, the most at one minute from %d to %d\n", $moves, $was, $crowd());
is('done', 'done', DB::table('plnr_spreads')->where('id', $made['id'])->value('status'));
is('far less at once', true, $crowd() < $was / 10);
is('the changed one was left alone', ['11', '11'], array_values((array) DB::table('schedules')->where('id', $changed)->first(['cron_hour', 'cron_minute'])));
is('the next time was set anew', 0, DB::table('schedules')->whereIn('id', DB::table('plnr_moves')->where('spread_id', $made['id'])->whereNot('schedule_id', $changed)->pluck('schedule_id'))->where('next_run_at', now()->addHours(3)->toDateTimeString())->count());
is('a second time is refused', true, ask($admin, 'POST', "$all/spreads/{$made['id']}/go")[0] >= 400);
is('back', 200, ask($admin, 'POST', "$all/spreads/{$made['id']}/back")[0]);
twice(__FILE__, [$made['id']]);
Schedule::query()->findOrFail($changed)->update(['cron_hour' => '4', 'cron_minute' => json_decode($before, true)[array_search($changed, array_column(json_decode($before, true), 'id'), true)]['cron_minute']]);
is('everything is as it was', $before, DB::table('schedules')->whereIn('server_id', $servers)->orderBy('id')->get(['id', 'cron_minute', 'cron_hour', 'cron_day_of_week'])->toJson());
done();
