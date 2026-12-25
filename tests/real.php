<?php

// With the panel's own scheduler and queue, nothing played: `make <server>` puts a schedule and a planned work there that are due now, `look` says how far they are,
// `judge` whether everything is right in the end, `away` takes them out again. tests/real.sh restarts the panel in between.
declare(strict_types=1);

require __DIR__.'/stand.php';

use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

$server = Server::query()->where('name', $argv[2] ?? 'Survival')->firstOrFail();
$admin = User::query()->where('root_admin', true)->orderBy('id')->firstOrFail();
$to = "/api/client/servers/$server->uuid/extensions/planner";
$work = DB::table('plnr_works')->where('title', 'plan-real')->orderByDesc('id')->first();
$task = fn (string $action, string $payload = '', int $wait = 0): array => ['action' => $action, 'payload' => $payload, 'time_offset' => $wait, 'continue_on_failure' => false];
switch ($argv[1] ?? '') {
    case 'make':
        [$code] = ask($admin, 'POST', "$to/schedules", ['name' => 'plan-real', 'at' => ['kind' => 'daily', 'times' => ['04:00'], 'zone' => 'Europe/Vienna'], 'tasks' => [$task('command', 'say plan-real')]]);
        is('a schedule', 201, $code);
        // Due at once, as the panel itself would find it a little later.
        DB::table('schedules')->where('server_id', $server->id)->where('name', 'plan-real')->update(['next_run_at' => now()->subSecond()]);
        [$code, $made] = ask($admin, 'POST', "$to/works", ['title' => 'plan-real', 'zone' => 'UTC', 'start' => time() + 100, 'minutes' => 30, 'quiet' => false, 'tell' => ['console' => false, 'people' => false], 'steps' => [['type' => 'stop'], ['type' => 'wait', 'minutes' => 1], ['type' => 'start'], ['type' => 'check'], ['type' => 'command', 'text' => 'say back again']]]);
        is('a planned work', 201, $code);
        $code === 201 || print(json_encode($made)."\n");
        break;
    case 'look':
        $part = DB::table('plnr_parts')->where('work_id', $work->id)->first();
        echo "$work->status step ", $part->step ?? '?', ' ', $part->status ?? '?', "\n";
        exit;
    case 'judge':
        is('the work is done', 'done', $work->status);
        // The server was stopped once and started once, whatever happened to the panel.
        $log = DB::table('plnr_runs')->where('server_id', $server->id)->where('name', 'plan-real')->get();
        is('the schedule was written down', true, $log->count() >= 1);
        is('it was done', ['done'], $log->pluck('status')->unique()->values()->all());
        is('with its step', 'say plan-real', json_decode($log[0]->log, true)[0]['say'] ?? null);
        is('by itself, not by hand', 0, (int) $log[0]->hand);
        [, $past] = ask($admin, 'GET', "$to/history");
        is('the page shows it', true, str_contains((string) json_encode($past), 'plan-real'));
        break;
    case 'away':
        Schedule::query()->where('server_id', $server->id)->where('name', 'plan-real')->get()->each->delete();
        DB::table('plnr_works')->where('title', 'plan-real')->delete();
        DB::table('plnr_runs')->where('name', 'plan-real')->delete();
}
done();
