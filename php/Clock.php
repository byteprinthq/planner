<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Support\Facades\DB;

/** The scheduler of the panel comes by once a minute. When nothing is due that costs one short question to the database. */
final class Clock
{
    public static function waits(): bool
    {
        return rescue(fn (): bool => DB::selectOne("select exists(select 1 from plnr_works where status in ('planned', 'running', 'held', 'stopping') and wake_at <= ?) or exists(select 1 from plnr_works where status = 'held' and quiet = 1 and began_at is not null) or exists(select 1 from plnr_works where status = 'planned' and quiet = 1 and start_at between ? and ?) or exists(select 1 from plnr_spreads where status in ('moving', 'back') and wake_at <= ?) as waits", [time(), time() - Worker::LATE, time() + 90, time()])->waits == 1, false, false);
    }

    public static function tick(): void
    {
        Options::read();
        // Those that wait for somebody after they began, and those that begin in a moment: the panel looks for what is due before Planner begins anything.
        $quiet = Work::query()->where('quiet', true)->where(fn ($some) => $some->where(fn ($held) => $held->where('status', 'held')->whereNotNull('began_at'))
            ->orWhere(fn ($soon) => $soon->where('status', 'planned')->whereBetween('start_at', [time() - Worker::LATE, time() + 90])));
        foreach ($quiet->get() as $work) {
            rescue(fn () => Worker::quiet($work));
        }
        // Forgotten: said once more.
        foreach (Work::query()->where('status', 'held')->where('wake_at', '<=', time())->get() as $work) {
            Work::query()->whereKey($work->id)->where('status', 'held')->where('wake_at', $work->wake_at)->update(['wake_at' => null]) === 1 && rescue(fn () => Tell::still($work));
        }
        $here = [];
        foreach (Work::query()->whereIn('status', ['planned', 'running', 'stopping'])->where('wake_at', '<=', time())->orderBy('wake_at')->pluck('id') as $id) {
            self::next($id) || $here[] = $id;
        }
        // Without a queue the scheduler does it, all of them in turn, and is back before the next minute.
        for ($until = time() + 45; $here !== [] && time() < $until;) {
            foreach ($here as $place => $id) {
                if (rescue(fn (): ?int => Worker::turn($id)) === null) {
                    unset($here[$place]);
                }
            }
            $here === [] || sleep(2);
        }
        foreach (DB::table('plnr_spreads')->whereIn('status', ['moving', 'back'])->where('wake_at', '<=', time())->pluck('id') as $id) {
            rescue(fn () => Spread::move($id));
        }
    }

    /** A new chain of jobs for a work. Older ones find another number and stop. @return bool false: there is no queue */
    public static function next(int $id): bool
    {
        Work::query()->whereKey($id)->update(['turn' => DB::raw('turn + 1'), 'wake_at' => config('queue.default') === 'sync' ? time() : time() + 60]);

        return Turn::send($id, (int) Work::query()->whereKey($id)->value('turn'));
    }
}
