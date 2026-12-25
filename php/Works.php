<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** Planning, moving and steering of works, for people of a server and for administrators alike. */
final class Works
{
    public const int SERVERS = 2000;

    private const int YEAR = 366 * 86400;

    /** @param array<array-key, mixed> $in @param Server|null $server null: an administrator plans for whatever is chosen in $in */
    public static function save(?Work $work, array $in, ?Server $server, User $user): Work
    {
        $servers = $server !== null ? collect([$server]) : self::chosen($in);
        Shape::must($servers->isNotEmpty(), 'nothing_chosen');
        Shape::must($servers->count() <= self::SERVERS, 'too_many', ['most' => self::SERVERS]);
        $pace = $servers->count() === 1 ? 'together' : Shape::one($in['pace'] ?? 'together', ['together', 'each'], 'step');
        $steps = Shape::steps($in['steps'] ?? null, $pace, $servers->count());
        $tell = Shape::tell($in['tell'] ?? null);
        if ($server !== null) {
            $tell['news'] = false;
            foreach (Shape::rights($steps, $tell, ($in['quiet'] ?? true) !== false) as $right) {
                throw_unless($user->can($right, $server), new Refused('right', 403, ['right' => $right]));
            }
            if ($tell['console'] && $tell['with'] === null) {
                Shape::must(Say::with($server) !== null, 'no_way_to_say');
            }
        }
        $start = Shape::number($in['start'] ?? null, 0, PHP_INT_MAX, 'start');
        Shape::must($start >= time() - 60, 'start_past');
        Shape::must($start <= time() + self::YEAR, 'start_far');
        $minutes = Shape::number($in['minutes'] ?? null, 5, 7 * 1440, 'lasts');
        $new = [
            'server_id' => $server?->id, 'user_id' => $user->id, 'user_name' => $user->username, 'title' => Shape::name($in['title'] ?? null), 'about' => Shape::text($in['about'] ?? '', 0, 500, 'about', true) ?: null,
            'zone' => Shape::zone($in['zone'] ?? null), 'start_at' => $start, 'minutes' => $minutes, 'tell' => $tell, 'steps' => $steps, 'pace' => $pace,
            'at_once' => Shape::number($in['at_once'] ?? 2, 1, 50, 'at_once'), 'quiet' => ($in['quiet'] ?? true) !== false,
        ];

        return Lock::hold('plan', function () use ($work, $in, $server, $new, $servers): Work {
            $ids = $servers->pluck('id')->all();
            $other = self::meet($ids, $new['start_at'], $new['start_at'] + $new['minutes'] * 60, $work?->id);
            throw_if($other !== null, new Refused('overlap', 409, ['title' => $other->title ?? '', 'name' => $other->name ?? '']));
            if ($work === null) {
                $open = $server === null ? 0 : Work::query()->where('server_id', $server->id)->whereIn('status', Work::OPEN)->count();
                Shape::must($server === null || $open < Options::works($server), 'works_enough', ['most' => $server === null ? 0 : Options::works($server)]);
                $saved = new Work($new + ['made_at' => time()]);
            } else {
                $saved = $work->fresh();
                throw_if($saved === null || $saved->status !== 'planned', new Refused('begun', 409));
                throw_if($saved->mark() !== ($in['mark'] ?? ''), new Refused('changed', 409));
                $moved = $saved->start_at !== $new['start_at'] || $saved->minutes !== $new['minutes'];
                $saved->fill($new);
                // What was said about the old time does not count for the new one.
                $moved && $saved->told = array_diff_key($saved->told, ['minutes' => 1]);
            }
            // Warnings whose moment is over already are not caught up with, except the nearest one.
            $past = array_values(array_filter($new['tell']['minutes'], fn (int $minutes): bool => $new['start_at'] - $minutes * 60 < time() - 30));
            array_pop($past);
            $saved->told = ['minutes' => array_values(array_unique([...($saved->told['minutes'] ?? []), ...$past]))] + $saved->told;
            $saved->ring();
            DB::transaction(function () use ($saved, $servers): void {
                $saved->save();
                Part::query()->where('work_id', $saved->id)->delete();
                foreach ($servers->chunk(500) as $some) {
                    DB::table('plnr_parts')->insert($some->map(fn (Server $one): array => ['work_id' => $saved->id, 'server_id' => $one->id, 'node_id' => $one->node_id, 'name' => mb_substr($one->name, 0, 191), 'status' => 'ready', 'step' => 0, 'back' => false, 'data' => '{}', 'log' => '[]'])->values()->all());
                }
            });
            $saved->moved = $moved ?? false;

            return $saved;
        }, 5);
    }

    /** The first other work that has one of these servers in this time. @param list<int> $ids @param list<string> $status */
    public static function meet(array $ids, int $from, int $to, ?int $but, array $status = Work::OPEN): ?object
    {
        foreach (array_chunk($ids, 1000) as $some) {
            $found = DB::table('plnr_works')->join('plnr_parts', 'plnr_parts.work_id', '=', 'plnr_works.id')->whereIn('plnr_works.status', $status)->whereIn('plnr_parts.server_id', $some)->whereNot('plnr_parts.status', 'out')
                ->when($but !== null, fn ($query) => $query->where('plnr_works.id', '!=', $but))
                ->when($status !== Work::OPEN, fn ($query) => $query->where(fn ($begun) => $begun->where('plnr_works.status', '!=', 'held')->orWhereNotNull('plnr_works.began_at')))
                ->when($status === Work::OPEN, fn ($query) => $query->where('plnr_works.start_at', '<', $to)->whereRaw('plnr_works.start_at + plnr_works.minutes * 60 > ?', [$from]))
                ->first(['plnr_works.title', 'plnr_parts.name']);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** @param array<array-key, mixed> $in @return Collection<int, Server> */
    private static function chosen(array $in): Collection
    {
        $ids = fn (mixed $list): array => is_array($list) ? array_values(array_unique(array_filter($list, is_int(...)))) : [];
        $nodes = $ids($in['nodes'] ?? null);
        $servers = $ids($in['servers'] ?? null);
        Shape::must(count($nodes) <= 500 && count($servers) <= self::SERVERS, 'too_many', ['most' => self::SERVERS]);
        $query = Server::query()->select(['id', 'uuid', 'name', 'node_id', 'owner_id'])->orderBy('node_id')->orderBy('id')->limit(self::SERVERS + 1);
        $nodes !== [] ? $query->whereIn('node_id', $nodes) : $query->whereIn('id', $servers);

        return $query->get();
    }

    public static function begin(Work $work, User $user): void
    {
        $begun = Work::query()->whereKey($work->id)->where('status', 'planned')->update(['start_at' => time(), 'wake_at' => time(), 'user_id' => $user->id]);
        throw_if($begun === 0, new Refused('begun', 409));
        Clock::next($work->id);
    }

    public static function off(Work $work): void
    {
        if (Work::query()->whereKey($work->id)->where('status', 'planned')->update(['status' => 'cancelled', 'ended_at' => time(), 'wake_at' => null, 'cancel' => true]) === 1) {
            Tell::off($work->refresh());

            return;
        }
        $changed = Work::query()->whereKey($work->id)->whereIn('status', ['running', 'held'])->update(['cancel' => true]);
        throw_if($changed === 0, new Refused('over', 409));
        // One that waits for a person has nobody working on it.
        if (Work::query()->whereKey($work->id)->where('status', 'held')->update(['status' => 'stopping', 'note' => null]) === 1) {
            Clock::next($work->id);
        }
    }

    /**
     * What a person decides when the work cannot go on by itself.
     *
     * @param string $what go: on after a planned stop or a missed beginning; again, skip or leave: for the servers that are stuck
     * @param list<int>|null $parts null: all that are stuck
     */
    public static function steer(Work $work, User $user, string $what, ?array $parts): void
    {
        Lock::hold("work:$work->id", function () use ($work, $user, $what, $parts): void {
            $work->refresh();
            throw_unless(in_array($work->status, ['held', 'running'], true) && ! $work->cancel, new Refused('over', 409));
            if ($what === 'go') {
                throw_unless($work->status === 'held' && in_array($work->note, ['wait', 'missed', 'overlap'], true), new Refused('changed', 409));
                if ($work->note === 'wait') {
                    foreach ($work->parts()->filter->live() as $part) {
                        $part->next('hold');
                        $part->save();
                    }
                } else {
                    $ids = Part::query()->where('work_id', $work->id)->pluck('server_id')->all();
                    $other = self::meet($ids, 0, 0, $work->id, ['running', 'held', 'stopping']);
                    throw_if($other !== null, new Refused('overlap', 409, ['title' => $other->title ?? '', 'name' => $other->name ?? '']));
                    $work->fill(['start_at' => time(), 'began_at' => time()]);
                }
            } else {
                $stuck = $work->parts()->where('status', 'held')->when($parts !== null, fn ($all) => $all->whereIn('id', $parts));
                throw_if($stuck->isEmpty(), new Refused('changed', 409));
                foreach ($stuck as $part) {
                    match ($what) {
                        'again' => $part->fill(['status' => 'ready', 'note' => null]),
                        'skip' => $part->next($work->steps[$part->step]['type'], 'skipped'),
                        'leave' => $part->fill(['status' => 'out', 'note' => 'left']),
                    };
                    $part->calm();
                    $part->save();
                }
            }
            // From here on it acts for whoever pressed the button.
            $work->fill(['status' => 'running', 'note' => null, 'user_id' => $user->id])->save();
        }, 25);
        Clock::next($work->id);
    }

    public static function log(string $what, Work $work, ?Server $server): void
    {
        $entry = Activity::event(($server === null ? 'admin' : 'server').":planner.work_$what")->property('name', $work->title);
        ($server === null ? $entry : $entry->subject($server))->log();
    }
}
