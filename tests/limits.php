<?php

// How often something may be asked. Laravel keeps one counter for a person for every limit without a name, across all extensions: so each kind of
// request here has a counter of its own, and one that is used up leaves all others open.
declare(strict_types=1);

require __DIR__.'/stand.php';

use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;

register_shutdown_function(sweep(...));
sweep();
Queue::fake();
Notification::fake();
// The real limits, with counters that are gone when this process ends.
unset($app[ThrottleRequests::class], $app[Illuminate\Routing\Middleware\ThrottleRequestsWithRedis::class]);
$counters = $app->make(RateLimiter::class);
$fresh = fn () => (new ReflectionProperty(RateLimiter::class, 'cache'))->setValue($counters, new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore));
$fresh();

$limits = [];
foreach (Route::getRoutes() as $route) {
    if (preg_match('#^(api/client/servers/\{server\}/extensions/planner|api/admin/extensions/planner|extensions/planner)(/|$)#', $route->uri()) !== 1 || str_ends_with($route->uri(), '/settings')) {
        continue;
    }
    foreach ($route->gatherMiddleware() as $one) {
        if (is_string($one) && preg_match('/^throttle:(\d.*)$/', $one, $found) === 1) {
            $limits[] = [$route->methods()[0].' '.$route->uri(), explode(',', $found[1])];
        }
    }
}
is('there are limits', true, $limits !== []);
is('each has a name of its own', [], array_column(array_filter($limits, fn (array $one): bool => ! str_starts_with($one[1][2] ?? '', 'planner-')), 0));

$owner = person('owner');
$admin = person('admin', true);
$server = paper($owner);
$to = "/api/client/servers/$server->uuid/extensions/planner";
$all = '/api/admin/extensions/planner';
$nobody = '/extensions/planner/calendar/'.str_repeat('x', 48).'.ics';
// One question of each kind. What it answers does not matter, only whether it was asked too often.
$kinds = [
    'planner-ics' => fn (): int => ask(null, 'GET', $nobody)[0],
    'planner-times' => fn (): int => ask($owner, 'POST', "$to/times", ['at' => ['kind' => 'daily', 'times' => ['04:00'], 'zone' => 'UTC']])[0],
    'planner-schedules' => fn (): int => ask($owner, 'POST', "$to/schedules", [])[0],
    'planner-works' => fn (): int => ask($owner, 'POST', "$to/works", [])[0],
    'planner-link' => fn (): int => ask($owner, 'GET', "$to/link")[0],
    'planner-owner-works' => fn (): int => ask($admin, 'POST', "$all/works", [])[0],
    'planner-spreads' => fn (): int => ask($admin, 'POST', "$all/spreads", [])[0],
    'planner-owner-link' => fn (): int => ask($admin, 'GET', "$all/link")[0],
    'planner-release' => fn (): int => ask($admin, 'POST', "$all/release", [])[0],
];
$names = array_values(array_unique(array_map(fn (array $one): string => $one[1][2] ?? '', $limits)));
is('all kinds are tried here', [], array_diff($names, array_keys($kinds)));
$most = [];
foreach ($limits as [, $limit]) {
    $most[$limit[2] ?? ''] = (int) $limit[0];
}
// Another extension with a limit that has no name, for the same person and the same address.
Route::middleware(['auth:sanctum', 'throttle:5,1'])->get('/plan-test-other', fn (): string => 'other');
Route::middleware('throttle:5,1')->get('/plan-test-open', fn (): string => 'open');
$others = ['another extension, the same person' => fn (): int => ask($owner, 'GET', '/plan-test-other')[0], 'another extension, the same address' => fn (): int => ask(null, 'GET', '/plan-test-open')[0]];
foreach ($kinds as $name => $ask) {
    $fresh();
    for ($i = 0, $code = 0; $i <= ($most[$name] ?? 60) && $code !== 429; $i++) {
        $code = $ask();
    }
    is("$name ends", [429, $most[$name] ?? null], [$code, $i - 1]);
    foreach (array_diff_key($kinds, [$name => 1]) + $others as $other => $asks) {
        $code = $asks();
        is("$name used up, $other open", true, $code !== 429 && $code < 500);
    }
}
done();
