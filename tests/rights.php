<?php

// Who may do what, route by route. Every route is asked by everybody: the owner, a helper with exactly the rights it takes, helpers with every one of them
// but one, helpers with each single right of the panel, an administrator, other people, nobody, and keys of the panel instead of a session.
// "table" as argument prints the table. Nothing that is asked here stays: each question is taken back.
declare(strict_types=1);

require __DIR__.'/stand.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Planner\Spread;
use Pterodactyl\Models\ApiKey;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;

register_shutdown_function(sweep(...));
sweep();
Queue::fake();
Notification::fake();
$owner = person('owner');
$helper = person('helper');
$stranger = person('stranger');
$admin = person('admin', true);
$server = paper($owner);
$other = paper($stranger);
$to = "/api/client/servers/$server->uuid/extensions/planner";
$night = ['kind' => 'daily', 'times' => ['04:00'], 'zone' => 'UTC'];
$steps = [['action' => 'command', 'payload' => 'say hello', 'time_offset' => 0], ['action' => 'backup', 'payload' => '', 'time_offset' => 0], ['action' => 'power', 'payload' => 'restart', 'time_offset' => 60]];
[, $one] = ask($owner, 'POST', "$to/schedules", $schedule = ['name' => 'Night', 'at' => $night, 'tasks' => $steps]);
$work = fn (array $with = []): array => $with + ['title' => 'Disks', 'zone' => 'UTC', 'start' => time() + 7200, 'minutes' => 30, 'quiet' => true, 'tell' => ['console' => true, 'minutes' => [5], 'text' => 'Soon', 'with' => 'say {text}'], 'steps' => [['type' => 'command', 'text' => 'save-all'], ['type' => 'backup'], ['type' => 'stop'], ['type' => 'start'], ['type' => 'restart'], ['type' => 'check']]];
[, $planned] = ask($owner, 'POST', "$to/works", $work());
[, $wide] = ask($admin, 'POST', '/api/admin/extensions/planner/works', $work(['start' => time() + 86400 * 5, 'servers' => [$server->id]]));
$proposal = ask($owner, 'GET', "$to/calendar", ['from' => time(), 'to' => time() + 86400])[1]['conflicts'][0]['proposal'];
$spread = Spread::plan(['does' => ['restart'], 'zone' => 'UTC', 'from' => '08:00', 'to' => '09:00', 'nodes' => []], $admin);
$range = ['from' => time(), 'to' => time() + 86400, 'zone' => 'UTC'];
$id = $one['id'];
$w = $planned['id'];
$running = fn () => DB::table('plnr_works')->where('id', $w)->update(['status' => 'running']);
$held = fn (string $note) => fn () => [DB::table('plnr_works')->where('id', $w)->update(['status' => 'held', 'note' => $note]), DB::table('plnr_parts')->where('work_id', $w)->update(['status' => $note === 'trouble' ? 'held' : 'ready'])];

const LOOK = 'ext.planner.view';
const PLAN = 'ext.planner.work';
$all = ['control.console', 'backup.create', 'control.stop', 'control.start', 'control.restart', 'schedule.update'];
// method, path, the rights a helper needs, what is sent, what has to be true before
$rows = [
    ['GET', '', [LOOK]],
    ['GET', '/calendar', [LOOK], $range],
    ['GET', '/history', [LOOK, 'schedule.read']],
    ['GET', '/schedules', [LOOK, 'schedule.read']],
    ['POST', '/times', [LOOK, 'schedule.read'], ['at' => $night]],
    ['POST', '/schedules', [LOOK, 'schedule.read', 'schedule.create', 'schedule.update', 'control.console', 'backup.create', 'control.restart'], $schedule],
    ['PUT', "/schedules/$id", [LOOK, 'schedule.read', 'schedule.update'], ['name' => 'Other'] + $one],
    ['DELETE', "/schedules/$id", [LOOK, 'schedule.delete']],
    ['POST', "/schedules/$id/on", [LOOK, 'schedule.read', 'schedule.update'], ['on' => false]],
    ['POST', "/schedules/$id/skip", [LOOK, 'schedule.read', 'schedule.update']],
    ['POST', "/schedules/$id/unskip", [LOOK, 'schedule.read', 'schedule.update']],
    ['POST', "/schedules/$id/run", [LOOK, 'schedule.read', 'schedule.update']],
    ['POST', "/schedules/$id/release", [LOOK, 'schedule.read', 'schedule.update']],
    ['POST', '/solve', [LOOK, 'schedule.read', 'schedule.update', 'control.restart'], $proposal],
    ['GET', '/works', [LOOK]],
    ['POST', '/works', [LOOK, PLAN, ...$all], $work(['start' => time() + 86400 * 2])],
    ['PUT', "/works/$w", [LOOK, PLAN, ...$all], $work(['mark' => $planned['mark']])],
    ['POST', "/works/$w/begin", [LOOK, PLAN, ...$all]],
    ['POST', "/works/$w/off", [LOOK, PLAN]],
    ['POST', "/works/$w/off", [LOOK, PLAN, 'control.start'], [], $running],
    ['POST', "/works/$w/go", [LOOK, PLAN, ...$all], [], $held('missed')],
    ['POST', "/works/$w/again", [LOOK, PLAN, ...$all], [], $held('trouble')],
    ['POST', "/works/$w/skip", [LOOK, PLAN, ...$all], [], $held('trouble')],
    ['POST', "/works/$w/leave", [LOOK, PLAN, ...$all], [], $held('trouble')],
    ['GET', '/link', [LOOK]],
    ['POST', '/link', [LOOK]],
    ['DELETE', '/link', [LOOK]],
];
$owners = [
    ['GET', '/about'], ['GET', '/month', $range], ['GET', '/day', $range], ['GET', '/hours', $range], ['GET', '/conflicts'], ['GET', '/troubles'], ['POST', '/release', ['schedules' => [$id]]], ['GET', '/servers'],
    ['GET', '/works'], ['POST', '/works', $work(['start' => time() + 86400 * 9, 'servers' => [$server->id]])], ['GET', "/works/{$wide['id']}"], ['PUT', "/works/{$wide['id']}", $work(['start' => time() + 86400 * 5, 'servers' => [$server->id], 'mark' => $wide['mark']])],
    ['POST', "/works/{$wide['id']}/begin"], ['POST', "/works/{$wide['id']}/off"], ['POST', "/works/{$wide['id']}/go"], ['POST', "/works/{$wide['id']}/again"], ['POST', "/works/{$wide['id']}/skip"], ['POST', "/works/{$wide['id']}/leave"],
    ['GET', '/spreads'], ['POST', '/spreads', ['does' => ['backup'], 'zone' => 'UTC', 'from' => '01:00', 'to' => '05:00']], ['GET', "/spreads/$spread"], ['POST', "/spreads/$spread/go"], ['POST', "/spreads/$spread/back"],
    ['GET', '/link'], ['POST', '/link'], ['DELETE', '/link'],
];

/** Asks and takes everything back. */
$try = function (callable $ask, ?callable $before = null): array {
    DB::beginTransaction();
    try {
        $before === null || $before();
        $answer = $ask();

        return $answer;
    } finally {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }
};
$in = function (int $code): ?bool {
    // Too many questions or a broken answer say nothing about rights: neither yes nor no.
    return $code === 429 || $code >= 500 ? null : ! in_array($code, [401, 403, 404], true);
};
$panel = ['websocket.connect', 'control.console', 'control.start', 'control.stop', 'control.restart', 'user.read', 'user.update', 'file.read', 'file.update', 'backup.read', 'backup.create', 'backup.delete', 'schedule.create', 'schedule.read', 'schedule.update', 'schedule.delete', 'settings.rename', 'activity.read', LOOK, PLAN];
$key = fn ($user, int $type): string => (function () use ($user, $type): string {
    $made = $user->createToken('plan-test', []);
    DB::table('api_keys')->where('id', $made->accessToken->id)->update(['key_type' => $type]);

    return $made->accessToken->identifier.$made->plainTextToken;
})();
$keys = ['owner' => $key($owner, ApiKey::TYPE_ACCOUNT), 'helper' => $key($helper, ApiKey::TYPE_ACCOUNT), 'stranger' => $key($stranger, ApiKey::TYPE_ACCOUNT), 'admin' => $key($admin, ApiKey::TYPE_ACCOUNT), 'application' => $key($admin, ApiKey::TYPE_APPLICATION)];
$table = [];
foreach ($rows as $row) {
    [$method, $path, $needs] = $row;
    [$body, $before] = [$row[3] ?? [], $row[4] ?? null];
    $name = $method.' '.(preg_replace('/\d+/', '{n}', $path) ?: '/').($before === $running ? ' (while it runs)' : '');
    $as = fn ($user): array => $try(fn (): array => ask($user, $method, $to.$path, $body), $before);
    is("$name: the owner", true, $in($as($owner)[0]));
    is("$name: an administrator", true, $in($as($admin)[0]));
    is("$name: somebody else", 404, $as($stranger)[0]);
    helper($helper, $server, $needs);
    is("$name: a helper with exactly what it takes", true, $in($as($helper)[0]));
    foreach ($needs as $without) {
        helper($helper, $server, array_values(array_diff($needs, [$without])));
        is("$name: a helper without $without", 403, $as($helper)[0]);
    }
    foreach ($panel as $single) {
        helper($helper, $server, [$single]);
        is("$name: a helper with $single only", $needs === [$single], $in($as($helper)[0]));
    }
    helper($helper, $server, $panel);
    is("$name: all rights of the panel on this server, asked of another", 404, $try(fn (): array => ask($helper, $method, str_replace($server->uuid, $other->uuid, $to).$path, $body))[0]);
    // A key can do what its person can, but gets no address of the calendar.
    $link = $path === '/link';
    helper($helper, $server, $needs);
    is("$name: a key of the owner", ! $link, $in($try(fn (): array => askKey($keys['owner'], $method, $to.$path, $body), $before)[0]));
    is("$name: a key of that helper", ! $link, $in($try(fn (): array => askKey($keys['helper'], $method, $to.$path, $body), $before)[0]));
    helper($helper, $server, array_slice($needs, 1));
    is("$name: a key of a helper who may not look", 403, $try(fn (): array => askKey($keys['helper'], $method, $to.$path, $body), $before)[0]);
    is("$name: a key of somebody else", 404, $try(fn (): array => askKey($keys['stranger'], $method, $to.$path, $body))[0]);
    is("$name: a key of the application", 403, $try(fn (): array => askKey($keys['application'], $method, $to.$path, $body))[0]);
    is("$name: nobody", 401, $try(fn (): array => askKey('ptlc_nothing', $method, $to.$path, $body))[0]);
    $table[] = [$name, implode(', ', $needs), $link ? 'no' : 'as its person'];
}
helper($helper, $server, $panel);
foreach ($owners as $row) {
    [$method, $path] = $row;
    $body = $row[2] ?? [];
    $url = "/api/admin/extensions/planner$path";
    $name = 'admin '.$method.' '.preg_replace('/\d+/', '{n}', $path);
    is("$name: an administrator", true, $in($try(fn (): array => ask($admin, $method, $url, $body))[0]));
    foreach (['the owner' => $owner, 'a helper with every right' => $helper, 'somebody else' => $stranger] as $who => $user) {
        is("$name: $who", 403, $try(fn (): array => ask($user, $method, $url, $body))[0]);
    }
    is("$name: a key of an administrator", $path !== '/link', $in($try(fn (): array => askKey($keys['admin'], $method, $url, $body))[0]));
    is("$name: a key of the owner", 403, $try(fn (): array => askKey($keys['owner'], $method, $url, $body))[0]);
    is("$name: a key of the application", 403, $try(fn (): array => askKey($keys['application'], $method, $url, $body))[0]);
    is("$name: nobody", 401, $try(fn (): array => askKey('ptlc_nothing', $method, $url, $body))[0]);
    $table[] = [$name, 'administrator', $path === '/link' ? 'no' : 'as its person'];
}
// The text of commands can hold passwords. A helper reads it in a work only who may see it in the schedules of the panel too, or wrote it.
$said = fn (User $who, int $work): array => [($all = collect(ask($who, 'GET', "$to/works")[1]['works'] ?? [])->firstWhere('id', $work))['steps'][0]['text'] ?? null, $all['tell']['with'] ?? null];
DB::table('plnr_works')->where('id', $w)->update(['status' => 'planned', 'note' => null]);
helper($helper, $server, [LOOK, PLAN, 'control.console']);
is('without the right to the schedules no command of a work is read', [null, null], $said($helper, $w));
helper($helper, $server, [LOOK, PLAN, 'schedule.read']);
is('and not without the console', [null, null], $said($helper, $w));
helper($helper, $server, [LOOK, PLAN, 'control.console', 'schedule.read']);
is('with both it is', ['save-all', 'say {text}'], $said($helper, $w));
helper($helper, $server, [LOOK, PLAN, 'control.console', 'backup.create', 'control.stop', 'control.start', 'control.restart']);
$mine = ask($helper, 'POST', "$to/works", $work(['title' => 'Mine', 'start' => time() + 86400 * 9, 'quiet' => false]))[1]['id'] ?? 0;
is('whoever wrote it reads it', ['save-all', 'say {text}'], $said($helper, $mine));
DB::table('plnr_works')->where('id', $mine)->delete();

// An administrator who may look at servers and change none: the panel shows such a person no schedules and no commands.
$reader = new #[\Pterodactyl\Models\Attributes\Identifiable('user')] class extends User
{
    protected $table = 'users';

    public function can($abilities, $arguments = []): bool
    {
        return ! in_array('admin:servers.update', (array) $abilities, true) && parent::can($abilities, $arguments);
    }
};
$reader = $reader->newQuery()->findOrFail($admin->id);
[$code, $seen] = ask($reader, 'GET', "/api/admin/extensions/planner/works/{$wide['id']}");
is('a reading administrator sees the work', [200, null, true], [$code, $seen['steps'][0]['text'] ?? null, $seen['steps'][0]['hidden'] ?? null]);
is('and not what is typed to say it', null, $seen['tell']['with'] ?? null);
is('one who may change servers reads it', 'save-all', ask($admin, 'GET', "/api/admin/extensions/planner/works/{$wide['id']}")[1]['steps'][0]['text'] ?? null);

// A route somebody adds later has to come into this table.
$known = array_map(fn (array $row): string => $row[0].' '.preg_replace('/\d+/', '{}', $row[1]), $rows);
$knownAdmin = array_map(fn (array $row): string => $row[0].' '.preg_replace('/\d+/', '{}', $row[1]), $owners);
$missing = [];
foreach (Route::getRoutes() as $route) {
    foreach (['api/client/servers/{server}/extensions/planner' => $known, 'api/admin/extensions/planner' => $knownAdmin] as $prefix => $list) {
        if (! str_starts_with($route->uri(), $prefix) || str_ends_with($route->uri(), '/settings')) {
            continue;
        }
        $path = substr($route->uri(), strlen($prefix));
        $whats = str_contains($path, '{what}') ? explode('|', trim($route->wheres['what'], '()')) : [''];
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            foreach ($whats as $what) {
                $line = $method.' '.preg_replace('/\{\w+\}/', '{}', str_replace('{what}', $what, $path));
                in_array($line, $list, true) || $missing[] = "$prefix $line";
            }
        }
    }
}
is('no route is missing here', [], $missing);
if (($argv[1] ?? '') === 'table') {
    foreach ($table as $row) {
        echo implode(' | ', $row), "\n";
    }
}
done();
