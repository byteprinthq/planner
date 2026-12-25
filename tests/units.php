<?php

// Pure arithmetic: cron against the panel's own library, plain words there and back, the clocks that change. No table is touched.
declare(strict_types=1);

require __DIR__.'/stand.php';

use Planner\Cron;
use Planner\Days;
use Planner\Moments;
use Planner\Refused;
use Planner\Shape;

mt_srand(20261225);
$pick = fn (array $all): mixed => $all[mt_rand(0, count($all) - 1)];
$minutes = ['0', '5', '59', '*/5', '*/15', '*', '10-20', '3,33', '*/7', '1-50/9', '*/45', '30-59/40'];
$hours = ['*', '0', '2', '3', '4', '23', '*/6', '*/5', '1,13', '2-3', '22-23', '*/23'];
$days = ['*', '*', '*', '1', '31', '29', '1,15', '*/10', 'L', '15W', '?'];
$months = ['*', '*', '*', '*', '2', 'MAR', '10', '3,10', '*/3'];
$weekdays = ['*', '*', '*', '0', '7', 'SUN', '1-5', 'MON-FRI', '6', '5L', '1#2', '0,3', '*/2'];
$zones = ['UTC', 'Europe/Vienna', 'America/New_York', 'Asia/Kolkata', 'Australia/Lord_Howe', 'America/St_Johns', 'Africa/Casablanca'];
$starts = [strtotime('2026-03-26 UTC'), strtotime('2026-10-22 UTC'), strtotime('2027-02-25 UTC'), strtotime('2026-12-29 UTC'), strtotime('2027-10-30 UTC')];
for ($round = 0; $round < 1500; $round++) {
    $cron = implode(' ', [$pick($minutes), $pick($hours), $pick($days), $pick($months), $pick($weekdays)]);
    $zone = $pick($zones);
    if (! Cron::valid($cron)) {
        continue;
    }
    $from = $pick($starts) + mt_rand(0, 86400 * 4);
    $to = $from + 86400 * 6;
    $want = [];
    for ($at = $from - 1; count($want) < 60 && ($at = Cron::after($cron, $at, $zone)) !== null && $at < $to;) {
        if ($want !== [] && $at <= end($want)) {
            break;
        }
        $want[] = $at;
    }
    is("$cron in $zone from ".gmdate('c', $from), $want, Cron::between($cron, $zone, $from, $to, 60));
}

// Plain words and the cron line for them mean the same, on the panel's clock and on another one.
foreach (['0 4 * * *', '30 4,16 * * *', '*/15 * * * *', '5 */6 * * *', '7 * * * *', '0 4 * * 0', '0 4 * * 1-5', '0 4 * * 7', '15 3 1 * *', '0 0 L * *', '0 4 * * SUN'] as $cron) {
    $at = Cron::words($cron, 'Europe/Vienna');
    is("$cron has words", false, $at['kind'] === 'cron');
    $from = strtotime('2026-01-10 UTC');
    is("$cron means the same", Cron::between($cron, 'Europe/Vienna', $from, $from + 40 * 86400, 5000), Moments::between($at, $from, $from + 40 * 86400, 5000));
    is("$cron comes back the same in meaning", Cron::between($cron, 'Europe/Vienna', $from, $from + 40 * 86400, 5000), Cron::between(Cron::of($at, 'Europe/Vienna', $from), 'Europe/Vienna', $from, $from + 40 * 86400, 5000));
}
foreach (['*/7 * * * *', '0 4 31 * *', '0 4 1 1 *', '0 4 1 * 1', '0,30 4 * * *', '0 4 L * 1', '0 */5 * * *'] as $cron) {
    is("$cron has no plain words", 'cron', Cron::words($cron, 'UTC')['kind']);
}
$winter = strtotime('2026-01-15 12:00 UTC');
$summer = strtotime('2026-07-15 12:00 UTC');
$daily = ['kind' => 'daily', 'times' => ['04:00'], 'zone' => 'Europe/Vienna'];
is('04:00 in Vienna on a panel in UTC, winter', '0 3 * * *', Cron::of($daily, 'UTC', $winter));
is('and in summer', '0 2 * * *', Cron::of($daily, 'UTC', $summer));
is('a Monday just after midnight is a Sunday for the panel', '30 23 * * 0', Cron::of(['kind' => 'weekly', 'days' => [1], 'times' => ['00:30'], 'zone' => 'Europe/Vienna'], 'UTC', $winter));
is('the first just after midnight is the last day before', '30 23 L * *', Cron::of(['kind' => 'monthly', 'day' => 1, 'times' => ['00:30'], 'zone' => 'Europe/Vienna'], 'UTC', $winter));
is('the last day late in New York is the first', '0 4 1 * *', Cron::of(['kind' => 'monthly', 'day' => 0, 'times' => ['23:00'], 'zone' => 'America/New_York'], 'UTC', $winter));
is('half an hour of difference', '30 22 * * *', Cron::of(['kind' => 'daily', 'times' => ['04:00'], 'zone' => 'Asia/Kolkata'], 'UTC', $winter));
is('every quarter of an hour stays', '*/15 * * * *', Cron::of(['kind' => 'minutes', 'every' => 15, 'zone' => 'Asia/Kolkata'], 'UTC', $winter));
is('every six hours in India', '30 */6 * * *', Cron::of(['kind' => 'hours', 'every' => 6, 'minute' => 0, 'zone' => 'Asia/Kolkata'], 'UTC', $winter));
foreach ([[['kind' => 'daily', 'times' => ['04:00', '05:30'], 'zone' => 'UTC'], 'minutes_differ'], [['kind' => 'weekly', 'days' => [1], 'times' => ['00:30', '12:30'], 'zone' => 'Europe/Vienna'], 'over_midnight']] as [$at, $word]) {
    try {
        Cron::of($at, 'UTC', $winter);
        is("$word is refused", $word, 'nothing');
    } catch (Refused $refused) {
        is("$word is refused", $word, $refused->getMessage());
    }
}
// Every kind of plain words, in many zones: the line written for the next time hits exactly that time on the panel's clock.
for ($round = 0; $round < 600; $round++) {
    $at = ['zone' => $pick($zones)] + $pick([
        ['kind' => 'daily', 'times' => [sprintf('%02d:%02d', mt_rand(0, 23), mt_rand(0, 59))]],
        ['kind' => 'weekly', 'days' => [mt_rand(0, 6)], 'times' => [sprintf('%02d:%02d', mt_rand(0, 23), mt_rand(0, 59))]],
        ['kind' => 'monthly', 'day' => mt_rand(0, 28), 'times' => [sprintf('%02d:%02d', mt_rand(0, 23), mt_rand(0, 59))]],
        ['kind' => 'hours', 'every' => $pick([1, 2, 3, 4, 6, 8, 12]), 'minute' => mt_rand(0, 59)],
    ]);
    $panel = $pick(['UTC', 'Europe/Vienna', 'America/New_York']);
    $now = strtotime('2026-06-01 UTC') + mt_rand(0, 60 * 86400);
    $next = Moments::next($at, $now);
    try {
        $line = Cron::of($at, $panel, $next);
    } catch (Refused $refused) {
        is('only the day before the last has no line', [0, 'over_midnight'], [$at['day'] ?? null, $refused->getMessage()]);

        continue;
    }
    is(json_encode($at)." on $panel", $next, Cron::after($line, $next - 1, $panel));
}

// The clocks change: 25 October 2026, 03:00 becomes 02:00; 28 March 2027, 02:00 becomes 03:00.
$night = fn (string $time, string $day): array => array_map(fn (int $one): string => gmdate('H:i', $one), Moments::between(['kind' => 'daily', 'times' => [$time], 'zone' => 'Europe/Vienna'], Days::at(intdiv(strtotime("$day UTC"), 86400), 0, 0, 'Europe/Vienna'), Days::at(intdiv(strtotime("$day UTC"), 86400) + 1, 0, 0, 'Europe/Vienna')));
is('02:30 comes once when it is there twice', ['00:30'], $night('02:30', '2026-10-25'));
is('02:30 comes an hour later when it is left out', ['01:30'], $night('02:30', '2027-03-28'));
is('04:00 after the change', ['02:00'], $night('04:00', '2027-03-28'));
is('04:00 the day before', ['03:00'], $night('04:00', '2027-03-27'));
$long = Moments::between(['kind' => 'hours', 'every' => 1, 'minute' => 0, 'zone' => 'Europe/Vienna'], Days::at(intdiv(strtotime('2026-10-25 UTC'), 86400), 0, 0, 'Europe/Vienna'), Days::at(intdiv(strtotime('2026-10-26 UTC'), 86400), 0, 0, 'Europe/Vienna'));
is('the long day has 25 hours', 25, count($long));

// What comes in from outside.
$refuses = function (string $what, callable $do, string $word): void {
    try {
        $do();
        is($what, $word, 'taken');
    } catch (Refused $refused) {
        is($what, $word, $refused->getMessage());
    }
};
$refuses('cron with six fields', fn () => Shape::at(['kind' => 'cron', 'cron' => '0 0 4 * * *']), 'cron');
$refuses('cron with rubbish', fn () => Shape::at(['kind' => 'cron', 'cron' => "0 4 * * *\n* * * * *;"]), 'cron');
$refuses('a cron that never comes', fn () => Shape::at(['kind' => 'cron', 'cron' => '0 4 31 2 *']), 'cron');
$refuses('a zone that is none', fn () => Shape::at(['kind' => 'daily', 'times' => ['04:00'], 'zone' => 'Mars/Base']), 'zone');
$refuses('25 o\'clock', fn () => Shape::at(['kind' => 'daily', 'times' => ['25:00'], 'zone' => 'UTC']), 'time');
$refuses('no day', fn () => Shape::at(['kind' => 'weekly', 'days' => [], 'times' => ['04:00'], 'zone' => 'UTC']), 'days');
$refuses('two commands in one', fn () => Shape::steps([['type' => 'command', 'text' => "say a\nop me"]], 'together', 1), 'text');
$refuses('a step nobody knows', fn () => Shape::steps([['type' => 'format']], 'together', 1), 'step');
$refuses('no steps', fn () => Shape::steps([], 'together', 1), 'steps');
$refuses('21 steps', fn () => Shape::steps(array_fill(0, 21, ['type' => 'stop']), 'together', 1), 'steps');
$refuses('waiting for a person, server by server', fn () => Shape::steps([['type' => 'hold', 'text' => '']], 'each', 3), 'hold_each');
$refuses('a warning a week before', fn () => Shape::tell(['console' => true, 'minutes' => [10080], 'text' => 'x']), 'warnings');
$refuses('a way of speaking without the text', fn () => Shape::tell(['console' => true, 'minutes' => [5], 'text' => 'x', 'with' => 'say hello']), 'with');
// Far too long: the ordinary refusal, before anything reads through it.
$long = str_repeat(" \u{a0}\u{2003}\x01\u{202e}", 200000);
$refused = function (callable $do): string {
    try {
        $do();
    } catch (Planner\Refused $refused) {
        return $refused->getMessage();
    }

    return 'taken';
};
$tell = ['console' => true, 'minutes' => [5], 'text' => 'Soon', 'with' => '{text}'];
foreach (['name' => fn () => Shape::name($long), 'about' => fn () => Shape::text($long, 0, 1000, 'about', true), 'warning' => fn () => Shape::tell(['text' => $long] + $tell), 'with' => fn () => Shape::tell(['with' => $long] + $tell),
    'text' => fn () => Shape::steps([['type' => 'command', 'text' => $long]], 'together', 1), 'cron' => fn () => Shape::at(['kind' => 'cron', 'cron' => str_repeat(' ', 2000000)]), 'warnings' => fn () => Shape::tell(['minutes' => range(1, 100000)] + $tell),
    'time' => fn () => Shape::at(['kind' => 'daily', 'zone' => 'UTC', 'times' => range(1, 100000)])] as $word => $do) {
    $from = microtime(true);
    is("a $word that is far too long", [$word, true], [$refused($do), microtime(true) - $from < 0.05]);
}
is('a name of an extension is cut, not refused', 120, mb_strlen(Shape::cut(str_repeat('x', 5000000), 120)));
is('a name in many bytes keeps its length', 80, mb_strlen(Shape::name(str_repeat('👩', 80))));
is('a name with a trick in it', 'abc txt', Shape::name("abc\u{202e}txt"));
is('who stops needs the right to start again', ['control.stop', 'control.start'], Shape::rights([['type' => 'stop']], Shape::tell([])));
is('years', 1, count(Moments::several(['kind' => 'monthly', 'day' => 0, 'times' => ['23:59'], 'zone' => 'UTC'], time(), 1)));
$began = hrtime(true);
for ($i = 0; $i < 5000; $i++) {
    Cron::between(($i % 60).' '.($i % 24).' * * '.($i % 7 === 0 ? '*' : $i % 7), 'Europe/Vienna', strtotime('2026-11-02 UTC'), strtotime('2026-12-07 UTC'), 1000);
}
fwrite(STDERR, 'a month of 5000 schedules: '.round((hrtime(true) - $began) / 1e6)." ms\n");
done();
