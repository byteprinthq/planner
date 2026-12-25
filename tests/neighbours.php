<?php

// The times of our other extensions, written into their own tables as they write them. Each source is caught when it fails, so a
// wrong name of a table would only be missing in the calendar: here it is a fault. Tries those that are installed and names the others.
declare(strict_types=1);

require __DIR__.'/stand.php';

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Planner\Sources;
use Planner\Timed;

// What Backups Plus keeps stays when a server goes, so it is taken away by its name.
$away = function (): void {
    Schema::hasTable('bakplus_cares') && DB::table('bakplus_cares')->where('name', 'plan-test')->delete();
    sweep();
};
register_shutdown_function($away);
$away();
$owner = person('owner');
$friend = person('friend');
$blind = person('blind');
$server = paper($owner);
$foreign = paper(person('other'));
helper($blind, $server, ['ext.planner.view']);
$soon = intdiv(time() + 7200, 60) * 60;
$at = gmdate('H:i', $soon);
$when = Timed::stored($soon);
$rule = json_encode(['type' => 'weekly', 'zone' => 'UTC', 'time' => $at, 'weekday' => (int) gmdate('w', $soon)]);
$plan = ['user_id' => $owner->id, 'user_name' => 'plan-test', 'on' => true, 'rule' => $rule, 'next_at' => $when];
$secret = 'say the-secret-of-the-rule';
$steps = app(Encrypter::class)->encryptString((string) json_encode([['type' => 'command', 'text' => $secret], ['type' => 'wait', 'seconds' => 60], ['type' => 'restart', 'ahead' => 5]]));

// extension => [table, line for a server, what it does]
$lines = [
    'automation' => ['automation_rules', fn (object $on): array => ['server_id' => $on->id, 'user_id' => $owner->id, 'user_name' => 'plan-test', 'name' => 'Rule', 'on' => true, 'kind' => 'time',
        'starts' => json_encode(['type' => 'time', 'at' => ['kind' => 'daily', 'times' => [$at], 'zone' => 'UTC']]), 'only' => '[]', 'steps' => $steps, 'memory' => '{}', 'next_at' => $when], 'restart'],
    'backups-plus' => ['bakplus_cares', fn (object $on): array => ['uuid' => $on->uuid, 'name' => 'plan-test', 'node_id' => $on->node_id, 'plan' => json_encode(['kind' => 'daily', 'at' => $at, 'zone' => 'UTC']), 'next_at' => $when], 'backup'],
    'rusttools' => ['rusttools_plans', fn (object $on): array => $plan + ['server_id' => $on->id, 'kind' => 'map', 'wants' => '{}', 'turn' => 0], 'wipe'],
    'saves' => ['savex_plans', fn (object $on): array => $plan + ['server_id' => $on->id, 'degree' => 'world', 'minutes' => '[]'], 'wipe'],
    'zomboidtools' => ['zomboidtools_servers', fn (object $on): array => ['server_id' => $on->id, 'at' => $soon, 'reason' => 'hand'], 'restart'],
    'terraria' => ['terraria_plans', fn (object $on): array => ['server_id' => $on->id, 'at' => $soon, 'what' => 'restart', 'daily' => $at, 'zone' => 'UTC'], 'restart'],
    'arktools' => ['arktl_jobs', fn (object $on): array => ['server_id' => $on->id, 'user_id' => $owner->id, 'kind' => 'event_end', 'status' => 'waiting', 'step' => 'warn', 'data' => '{}', 'due_at' => $when], 'restart'],
];
$to = "/api/client/servers/$server->uuid/extensions/planner/calendar";
$span = ['from' => time(), 'to' => time() + 7 * 86400];
/** The series of one extension in an answer, by their key. */
$of = fn (array $answer, string $id): array => array_filter($answer['series'] ?? [], fn (string $key): bool => str_starts_with($key, "$id:"), ARRAY_FILTER_USE_KEY);
/** When one of them comes. */
$times = fn (array $answer, string $id): array => array_column(array_filter($answer['times'] ?? [], fn (array $one): bool => str_starts_with((string) $one[0], "$id:")), 1);
$missing = [];
foreach ($lines as $id => [$table, $line, $does]) {
    if (! Sources::has($id)) {
        $missing[] = $id;

        continue;
    }
    DB::table($table)->insert($line($server));
    DB::table($table)->insert($line($foreign));
    [$code, $all] = ask($owner, 'GET', $to, $span);
    is("$id: the calendar", 200, $code);
    $mine = $of($all, $id);
    is("$id: one entry, none of another server", 1, count($mine));
    $text = (string) json_encode($mine);
    is("$id: $does", true, str_contains($text, "\"$does\""));
    is("$id: no command text", false, str_contains($text, 'the-secret-of-the-rule'));
    is("$id: its next time", true, in_array($soon, $times($all, $id), true));
    is("$id: not for a helper without its right", 0, count($of(ask($blind, 'GET', $to, $span)[1], $id)));
    DB::table('subusers')->where('server_id', $server->id)->where('user_id', $friend->id)->delete();
    helper($friend, $server, ['ext.planner.view', "ext.$id.view"]);
    is("$id: for a helper with it", 1, count($of(ask($friend->fresh(), 'GET', $to, $span)[1], $id)));
}
if (Sources::has('news')) {
    $note = fn (object $on, string $title): object => \News\Models\Note::query()->create(['published' => true, 'kind' => 'work', 'place' => 'servers', 'targets' => [$on->id], 'main' => 'en',
        'texts' => ['en' => ['title' => $title, 'text' => '']], 'starts_at' => $when, 'ends_at' => Timed::stored($soon + 3600), 'zone' => 'UTC']);
    $notes = [$note($server, 'plan-test ours'), $note($foreign, 'plan-test theirs')];
    try {
        [, $all] = ask($owner, 'GET', $to, $span);
        is('news: planned work of this server', 1, count($of($all, 'news')));
        is('news: its title', true, str_contains((string) json_encode($all), 'plan-test ours'));
        is('news: not of another server', false, str_contains((string) json_encode($all), 'plan-test theirs'));
    } finally {
        array_walk($notes, fn (object $one) => $one->delete());
    }
} else {
    $missing[] = 'news';
}
echo $missing === [] ? '' : 'Not installed, so not tried: '.implode(', ', $missing)."\n";
done();
