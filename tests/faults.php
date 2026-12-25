<?php

// What a second person found: each of these was wrong once. On people and servers of its own.
declare(strict_types=1);

require __DIR__.'/stand.php';

use Illuminate\Support\Facades\DB;
use Planner\Clock;
use Planner\Conflicts;
use Planner\Cron;
use Planner\Planner;
use Planner\Refused;
use Planner\Series;
use Planner\Spread;
use Planner\Timed;
use Planner\Work;
use Planner\Works;
use Pterodactyl\Models\Schedule;

register_shutdown_function(sweep(...));
sweep();
$owner = person('owner');
$admin = person('admin', true);
$server = paper($owner, 'plan-test faults');
$other = paper($owner, 'plan-test faults two');

// A wipe or an update that is still at work when the server is started.
$at = time() + 3600;
foreach (['wipe', 'update'] as $does) {
    $all = [new Series('x:a:1', 'a', $server->id, 'A', [[0, $does, 900]], null, [$at]), new Series('s:1', 'panel', $server->id, 'Start', [[0, 'start', 120]], null, [$at + 300])];
    is("a start during a $does is in its way", 1, count(Conflicts::find($all, time(), time() + 86400)));
}

// Day 28 on the other side of midnight would be the 29th, which February mostly has not.
$word = null;
try {
    Cron::of(['kind' => 'monthly', 'day' => 28, 'times' => ['23:00'], 'zone' => 'America/New_York'], 'UTC', strtotime('2026-01-15 UTC'));
} catch (Refused $refused) {
    $word = $refused->getMessage();
}
is('the 28th late in New York has no line', 'over_midnight', $word);
is('the 27th has one', '0 4 28 * *', Cron::of(['kind' => 'monthly', 'day' => 27, 'times' => ['23:00'], 'zone' => 'America/New_York'], 'UTC', strtotime('2026-01-15 UTC')));

/** A schedule of the panel, due at a moment. */
$due = function (int $server, int $at, string $line = '0 4 * * *'): Schedule {
    [$minute, $hour, $day, $month, $weekday] = explode(' ', $line);
    $id = DB::table('schedules')->insertGetId(['server_id' => $server, 'name' => 'plan-test faults', 'cron_minute' => $minute, 'cron_hour' => $hour, 'cron_day_of_month' => $day, 'cron_month' => $month, 'cron_day_of_week' => $weekday,
        'is_active' => 1, 'is_processing' => 0, 'only_when_online' => 0, 'next_run_at' => Timed::stored($at), 'created_at' => now(), 'updated_at' => now()]);

    return Schedule::query()->findOrFail($id);
};
$moved = fn (Schedule $one): bool => $one->next_run_at->getTimestamp() !== Schedule::query()->find($one->id)->next_run_at->getTimestamp();
$work = fn (array $servers, array $with = []): Work => Works::save(null, $with + ['title' => 'plan-test faults', 'zone' => 'UTC', 'start' => time() + 45, 'minutes' => 30, 'quiet' => true, 'servers' => $servers,
    'tell' => ['console' => false], 'steps' => [['type' => 'wait', 'minutes' => 1]]], null, $admin);

// Due in the very minute the work begins: the panel looks for what is due before Planner begins anything.
$soon = $work([$server->id]);
$same = $due($server->id, $soon->start_at);
$before = $due($server->id, $soon->start_at - 90);
is('the clock has something to do', true, Clock::waits());
Clock::tick();
is('what is due at the beginning is left out ahead of it', true, $moved($same));
is('what is due before the beginning still runs', false, $moved($before));
$soon->delete();
$same->delete();
$before->delete();

// Missed: it never began, so nothing waits for it.
$missed = $work([$server->id]);
$missed->update(['status' => 'held', 'note' => 'missed', 'start_at' => time() - 7200, 'wake_at' => null]);
$night = $due($server->id, time() + 30);
Clock::tick();
is('a work that never began leaves no schedule out', false, $moved($night));
is('and nobody else has to wait for it', false, Planner::working($server->id));

// Two that were missed do not block each other.
$second = $work([$server->id], ['start' => time() + 10000]);
$second->update(['status' => 'held', 'note' => 'missed', 'start_at' => time() - 3600, 'wake_at' => null]);
$word = 'went';
try {
    Works::steer($second, $admin, 'go', null);
} catch (Refused $refused) {
    $word = $refused->getMessage();
}
is('one of two missed works can begin', 'went', $word);
is('and then leaves schedules out', true, Planner::working($server->id));
$missed->delete();
$second->delete();
$night->delete();

// An administrator's work over two servers is in the way of what runs on each.
$many = $work([$server->id, $other->id], ['start' => time() + 3600, 'quiet' => false, 'steps' => [['type' => 'stop'], ['type' => 'start']]]);
$backup = $due($other->id, intdiv($many->start_at - 120, 60) * 60, gmdate('i G', $many->start_at - 120).' * * *');
DB::table('tasks')->insert(['schedule_id' => $backup->id, 'sequence_id' => 1, 'action' => 'backup', 'payload' => '', 'time_offset' => 0, 'is_queued' => 0, 'continue_on_failure' => 0, 'created_at' => now(), 'updated_at' => now()]);
[$code, $found] = ask($admin, 'GET', '/api/admin/extensions/planner/conflicts');
$mine = array_values(array_filter($found['conflicts'] ?? [], fn (array $one): bool => $one['server_name'] === 'plan-test faults two'));
is('administrators see it', [200, 1], [$code, count($mine)]);
$many->delete();
$backup->delete();

// Spreading and taking it back leaves the line as it was written.
$line = '0 4 * * 1-5';
$week = $due($server->id, time() + 86400, $line);
$words = fn (string $time): array => ['kind' => 'weekly', 'days' => [1, 2, 3, 4, 5], 'times' => [$time], 'zone' => Timed::panel()];
$move = (object) ['schedule_id' => $week->id, 'was' => json_encode(['at' => $words('04:00'), 'cron' => $line]), 'now' => json_encode(['at' => $words('04:35'), 'cron' => '35 4 * * 1,2,3,4,5'])];
$one = new ReflectionMethod(Spread::class, 'one');
is('moved', true, $one->invoke(null, $move, false));
is('and back', true, $one->invoke(null, $move, true));
is('to the line it had', $line, Timed::cron(Schedule::query()->find($week->id)));
$week->delete();
// "Wait for me": while the work stands, the schedules are kept out. The calendar does not show them as coming.
Illuminate\Support\Facades\Queue::fake();
$daily = $due($server->id, $next = intdiv(time() + 7200, 60) * 60, gmdate('i G', $next).' * * *');
DB::table('tasks')->insert(['schedule_id' => $daily->id, 'sequence_id' => 1, 'action' => 'backup', 'payload' => '', 'time_offset' => 0, 'is_queued' => 0, 'continue_on_failure' => 0, 'created_at' => now(), 'updated_at' => now()]);
$forgotten = $work([$server->id], ['start' => time() + 3600 * 30, 'minutes' => 1440]);
$forgotten->update(['status' => 'running', 'start_at' => time() - 60, 'began_at' => time() - 60]);
$url = "/api/client/servers/$server->uuid/extensions/planner/calendar";
$outs = function () use ($owner, $url, $daily): array {
    [, $data] = ask($owner, 'GET', $url, ['from' => time(), 'to' => time() + 86400 * 5, 'zone' => 'UTC']);

    return [array_column(array_values(array_filter($data['times'] ?? [], fn (array $one): bool => $one[0] === "s:$daily->id")), 2), $data['held'] ?? null];
};
[$out, $held] = $outs();
is('while it runs, what is due before its end is held back', 2, $out[0] ?? null);
is('and what comes after it is not', 0, end($out));
is('the page is told until when', [false, 'plan-test faults'], [($held['until'] ?? null) === null, $held['title'] ?? null]);
(new ReflectionMethod(\Planner\Worker::class, 'hold'))->invoke(null, $forgotten->fresh(), 'wait');
[$out, $held] = $outs();
is('while it waits, all that is coming is held back', [2], array_values(array_unique($out)));
is('with no end known', [true, null], [is_array($held), $held['until'] ?? null]);
$ics = (new ReflectionMethod(\Planner\Links::class, 'write'))->invoke(null, $owner, $server);
is('the calendar address leaves them out', false, str_contains($ics, sha1("s:$daily->id")));
[, $day] = ask($admin, 'GET', '/api/admin/extensions/planner/day', ['from' => time(), 'to' => time() + 86400, 'zone' => 'UTC', 'search' => 'plan-test faults']);
is('administrators see it too', true, collect($day['entries'] ?? [])->firstWhere('key', "s:$daily->id")['held'] ?? null);
$told = fn (): array => Illuminate\Support\Facades\Queue::pushed(\Planner\Post::class)->map(fn (object $post): string => (new ReflectionProperty($post, 'about'))->getValue($post))->filter(fn (string $about): bool => str_starts_with($about, 'still'))->values()->all();
Clock::tick();
is('nobody is reminded at once', [], $told());
is('a day later it is due', true, $forgotten->fresh()->wake_at > time() + 86000);
$forgotten->fresh()->update(['wake_at' => time() - 1]);
is('the clock has something to do', true, Clock::waits());
Clock::tick();
Clock::tick();
is('after a day the person who planned it is told, once', ['still_quiet'], $told());
$forgotten->fresh()->delete();
is('and when it is gone the schedules are coming again', [[0], null], [array_values(array_unique($outs()[0])), $outs()[1]]);
$daily->delete();

done();
