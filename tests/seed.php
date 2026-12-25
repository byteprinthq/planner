<?php

// Example content for looking at the pages by hand and for the pictures. Arguments: the name of the server, "admin" for work over many servers as well. "away" takes it out again.
declare(strict_types=1);

require __DIR__.'/stand.php';

use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

$server = Server::query()->where('name', $argv[1] ?? 'Survival')->firstOrFail();
$names = ['Nightly backup', 'Restart before the evening', 'Weekend event', 'Save the world', 'Clean the end islands', 'Vote reminder'];
Schedule::query()->where('server_id', $server->id)->whereIn('name', $names)->get()->each->delete();
$works = DB::table('plnr_works')->whereIn('title', ['New disks for the machine', 'Update to the new version'])->pluck('id');
DB::table('plnr_works')->whereIn('id', $works)->delete();
DB::table('plnr_runs')->where('server_id', $server->id)->whereIn('name', $names)->delete();
DB::table('backups')->where('server_id', $server->id)->where('name', 'like', 'Night of %')->delete();
if (($argv[2] ?? '') === 'away') {
    exit;
}
$admin = User::query()->where('root_admin', true)->orderBy('id')->firstOrFail();
$to = "/api/client/servers/$server->uuid/extensions/planner";
$zone = 'Europe/Vienna';
$task = fn (string $action, string $payload = '', int $wait = 0): array => ['action' => $action, 'payload' => $payload, 'time_offset' => $wait, 'continue_on_failure' => false];
foreach ([
    ['Nightly backup', ['kind' => 'daily', 'times' => ['04:00'], 'zone' => $zone], [$task('command', 'save-all'), $task('backup', "logs\ncache", 10)]],
    ['Restart before the evening', ['kind' => 'daily', 'times' => ['04:05', '16:05'], 'zone' => $zone], [$task('command', 'say The server restarts in one minute'), $task('power', 'restart', 60)]],
    ['Weekend event', ['kind' => 'weekly', 'days' => [5, 6], 'times' => ['19:00'], 'zone' => $zone], [$task('command', 'event start treasure')]],
    ['Save the world', ['kind' => 'hours', 'every' => 6, 'minute' => 0, 'zone' => $zone], [$task('command', 'save-all')]],
    ['Clean the end islands', ['kind' => 'monthly', 'day' => 0, 'times' => ['05:00'], 'zone' => $zone], [$task('power', 'stop'), $task('command', 'reset end', 60), $task('power', 'start', 60)]],
    ['Vote reminder', ['kind' => 'minutes', 'every' => 30, 'zone' => $zone], [$task('command', 'broadcast vote')]],
] as [$name, $at, $tasks]) {
    [$code, $made] = ask($admin, 'POST', "$to/schedules", ['name' => $name, 'at' => $at, 'tasks' => $tasks]);
    $code === 201 || exit("schedule $name: $code ".json_encode($made)."\n");
    // Some days of history, as the listener would have written it.
    if (in_array($name, ['Nightly backup', 'Save the world', 'Restart before the evening'], true)) {
        for ($day = 9; $day >= 1; $day--) {
            $began = Planner\Days::at(Planner\Days::of(time(), $zone) - $day, 4, $name === 'Nightly backup' ? 0 : 5, $zone);
            $bad = $day === 3 && $name === 'Nightly backup';
            $log = $name === 'Nightly backup' ? [['does' => 'command', 'say' => 'save-all', 'at' => $began], ['does' => 'backup', 'say' => '', 'at' => $began + 10] + ($bad ? ['note' => 'backups_full'] : [])] : [['does' => 'command', 'say' => 'save-all', 'at' => $began]];
            // How long backups take here is what Planner learns for its warnings.
            $name === 'Nightly backup' && ! $bad && DB::table('backups')->insert(['server_id' => $server->id, 'uuid' => (string) Illuminate\Support\Str::uuid(), 'name' => 'Night of '.gmdate('F j', $began), 'ignored_files' => '[]', 'disk' => 'wings', 'bytes' => 2 ** 31 + $day * 7e7, 'is_successful' => true, 'is_locked' => false, 'created_at' => Planner\Timed::stored($began + 10), 'updated_at' => Planner\Timed::stored($began + 910), 'completed_at' => Planner\Timed::stored($began + 910)]);
            $runs[] = ['server_id' => $server->id, 'schedule_id' => $made['id'], 'name' => $name, 'hand' => false, 'status' => $bad ? 'failed' : 'done', 'note' => $bad ? 'backups_full' : null, 'log' => json_encode($log), 'began_at' => $began, 'ended_at' => $began + ($name === 'Nightly backup' ? 900 : 2)];
        }
    }
}
usort($runs, fn (array $a, array $b): int => $a['began_at'] <=> $b['began_at']);
DB::table('plnr_runs')->insert($runs);
$start = Planner\Days::at(Planner\Days::of(time(), $zone) + 2, 20, 0, $zone);
$tell = ['console' => true, 'minutes' => [30, 10, 5, 1], 'text' => 'The server goes down for maintenance in {minutes} minutes.', 'with' => 'say {text}', 'people' => false, 'news' => false];
[$code, $made] = ask($admin, 'POST', "$to/works", ['title' => 'Update to the new version', 'about' => 'We move to the new version of the game. Your worlds stay as they are.', 'zone' => $zone, 'start' => $start, 'minutes' => 60, 'tell' => $tell, 'steps' => [['type' => 'stop'], ['type' => 'backup'], ['type' => 'hold', 'text' => 'Put the new files in place'], ['type' => 'start'], ['type' => 'check']]]);
$code === 201 || exit("work: $code ".json_encode($made)."\n");
if (($argv[2] ?? '') === 'admin') {
    [$code, $made] = ask($admin, 'POST', '/api/admin/extensions/planner/works', ['title' => 'New disks for the machine', 'about' => 'The machine gets new disks. All servers on it are off for a while.', 'zone' => $zone, 'start' => $start + 86400 * 2, 'minutes' => 90, 'nodes' => [$server->node_id], 'at_once' => 2, 'tell' => $tell, 'steps' => [['type' => 'stop'], ['type' => 'hold', 'text' => 'Change the disks'], ['type' => 'start'], ['type' => 'check']]]);
    $code === 201 || exit("admin work: $code ".json_encode($made)."\n");
}
echo $server->uuidShort, "\n";
