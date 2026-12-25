<?php

// What other extensions put into the calendar, good ones and bad ones, and the file they copy.
declare(strict_types=1);

require __DIR__.'/stand.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Planner\Entries;

register_shutdown_function(sweep(...));
sweep();
eval(str_replace(['<?php', 'declare(strict_types=1);', '__NAMESPACE__'], ['', '', 'Yours'], (string) file_get_contents(__DIR__.'/../share/Planned.php')));
$owner = person('owner');
$other = person('other');
$friend = person('friend');
$admin = person('admin', true);
$server = paper($owner);
$foreign = paper($other);
helper($friend, $server, ['ext.planner.view', 'schedule.read']);
$soon = time() + 3600;
$about = null;
Yours\Planned::show(function (Entries $entries) use ($server, $foreign, $soon, &$about): void {
    $about = $entries->servers();
    $entries->add('yours', 'a', $server->id, 'Copy of the map', $soon, 20, 'backup', null, 'yours');
    $entries->add('yours', 'b', $server->id, 'Restart by yours', $soon + 600, 1, 'restart', 'ext.yours.view');
    $entries->add('yours', 'c', $foreign->id, 'Of somebody else', $soon);
    $entries->add('yours', 'd', $server->id, "<script>alert(1)</script>\u{202E}\0 ".str_repeat('x', 500), $soon, -5, 'nonsense', null, '../../admin');
    $entries->add('NOT AN ID', 'e', $server->id, 'Bad id', $soon);
    $entries->add('yours', 'f', $server->id, 'Too late', $soon + 90 * 86400);
});
Event::listen('planner.entries', fn () => throw new RuntimeException('plan-test: a broken neighbour'));
$to = "/api/client/servers/$server->uuid/extensions/planner";
$span = ['from' => time(), 'to' => time() + 7 * 86400];
$names = fn (array $answer): array => array_values(array_filter(array_column($answer['series'] ?? $answer['entries'] ?? [], 'name'), is_string(...)));
[$code, $all] = ask($owner, 'GET', "$to/calendar", $span);
is('the calendar', 200, $code);
$text = json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
is('asked for this server only', [$server->id], $about);
is('a good entry', true, str_contains($text, 'Copy of the map'));
is('with a right the owner has', true, str_contains($text, 'Restart by yours'));
is('not of another server', false, str_contains($text, 'Of somebody else'));
is('not without an id', false, str_contains($text, 'Bad id'));
is('not after the end', false, str_contains($text, 'Too late'));
is('no path out of the server', false, str_contains($text, '../'));
is('no turned text', false, str_contains($text, "\u{202E}"));
is('a long name is cut', false, str_contains($text, str_repeat('x', 121)));
is('the two get in each other\'s way', true, count($all['conflicts'] ?? []) >= 1);
[, $less] = ask($friend, 'GET', "$to/calendar", $span);
$text = (string) json_encode($less);
is('a helper sees what needs no right', true, str_contains($text, 'Copy of the map'));
is('a helper does not see what needs one', false, str_contains($text, 'Restart by yours'));
is('nor that something is in the way', [], $less['conflicts'] ?? []);
is('an administrator asks for all servers', 200, ask($admin, 'GET', '/api/admin/extensions/planner/day', $span + ['zone' => 'UTC'])[0]);
is('with null', null, $about);

is('no work is going on', false, Yours\Planned::working($server->id));
[, $made] = ask($admin, 'POST', "$to/works", ['title' => 'plan-test', 'zone' => 'UTC', 'start' => time() + 3600, 'minutes' => 30, 'tell' => [], 'steps' => [['type' => 'hold', 'text' => 'wait']]]);
is('planned is not going on', false, Yours\Planned::working($server->id));
DB::table('plnr_works')->where('id', $made['id'])->update(['status' => 'running', 'began_at' => time()]);
$installed = app(Pterodactyl\Services\Extensions\ExtensionRepository::class)->enabled()->has('planner');
is('going on, when Planner is installed', $installed, Yours\Planned::working($server->id));
is('another server is free', false, Yours\Planned::working($foreign->id));
done();
