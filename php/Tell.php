<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** Who hears what about a planned work. Each of these is called once, by whoever changed its state. */
final class Tell
{
    /** So many times an hour the people of one server hear of works. */
    private const int MOST = 10;

    public static function planned(Work $work): void
    {
        self::people($work, 'planned');
        self::news($work);
    }

    public static function moved(Work $work): void
    {
        self::people($work, 'moved');
        self::quietNews($work);
        self::news($work);
    }

    public static function off(Work $work): void
    {
        self::people($work, 'off');
        self::quietNews($work);
    }

    public static function over(Work $work): void
    {
        $what = $work->status === 'cancelled' ? 'off' : 'over';
        self::people($work, $what);
        self::planner($work, $what);
        self::quietNews($work);
    }

    /** It needs a person: whoever planned it hears it, nobody else. */
    public static function trouble(Work $work): void
    {
        self::planner($work, $work->note === 'wait' ? 'waits' : (in_array($work->note, ['missed', 'overlap'], true) ? $work->note : 'trouble'));
    }

    /** Nobody has come for a day. */
    public static function still(Work $work): void
    {
        self::planner($work, $work->quiet ? 'still_quiet' : 'still');
    }

    private static function planner(Work $work, string $about): void
    {
        rescue(fn () => Post::dispatch($work->id, $about, [$work->user_id]));
    }

    private static function people(Work $work, string $about): void
    {
        if (! $work->tell['people'] || ($work->server_id !== null && ! RateLimiter::attempt("planner:tell:$work->server_id", self::MOST, fn (): bool => true, 3600))) {
            return;
        }
        rescue(fn () => Post::dispatch($work->id, $about, null));
    }

    /** Whom it could be about: the owners of all its servers; at the work of one server also its helpers. Who of them may hear it is asked when it is sent. @return list<int> */
    public static function candidates(Work $work): array
    {
        $all = DB::table('plnr_parts')->join('servers', 'servers.id', '=', 'plnr_parts.server_id')->where('plnr_parts.work_id', $work->id)->distinct()->pluck('servers.owner_id');
        if ($work->server_id !== null) {
            $all = $all->merge(DB::table('subusers')->where('server_id', $work->server_id)->pluck('user_id'));
        }

        // Whoever planned it knows.
        return $all->unique()->reject(fn (mixed $id): bool => (int) $id === $work->user_id)->map(intval(...))->values()->all();
    }

    /** The names of the servers of this work that a person may hear about right now. Nobody hears of a server they may not see Planner on. @return list<string> */
    public static function servers(Work $work, User $user): array
    {
        return Server::query()->whereIn('id', DB::table('plnr_parts')->where('work_id', $work->id)->select('server_id'))->when($work->server_id === null, fn ($query) => $query->where('owner_id', $user->id))
            ->orderBy('id')->get()->filter(fn (Server $server): bool => Guard::hears($user, $server))->pluck('name')->values()->all();
    }

    /** Whether the person who planned it may still know how it goes. */
    public static function steers(Work $work, User $user): bool
    {
        if ($work->server_id === null) {
            return Guard::looks($user);
        }
        $server = Server::query()->find($work->server_id);

        return $server !== null && Guard::hears($user, $server) && $user->can('ext.planner.work', $server);
    }

    /**
     * One note of the extension News on the servers it is about. News shows it to everybody who can open one of them, also to helpers who may not see
     * Planner. So it says that work is planned and when, in words of ours, and nothing that was written for this work.
     */
    private static function news(Work $work): void
    {
        $author = $work->user();
        if (! $work->tell['news'] || $work->server_id !== null || $author === null || ! Guard::steers($author) || ! Sources::has('news')) {
            return;
        }
        rescue(function () use ($work, $author): void {
            $texts = [];
            foreach (\News\Words::LANGUAGES as $language) {
                $texts[$language] = ['title' => (string) trans('ext-planner::said.news_title', [], $language), 'text' => (string) trans('ext-planner::said.news', [], $language)];
            }
            $open = Server::query()->whereIn('id', DB::table('plnr_parts')->where('work_id', $work->id)->select('server_id'))->get()->filter(fn (Server $server): bool => Allowed::open($server))->modelKeys();
            $notes = [];
            foreach (array_chunk($open, 500) as $ids) {
                $notes[] = \News\Desk::save(new \News\Models\Note, [
                    'published' => true, 'kind' => 'work', 'place' => 'servers', 'targets' => $ids, 'main' => 'en', 'texts' => $texts, 'link' => null, 'signin' => false, 'status' => false, 'closable' => true, 'pinned' => false, 'mail' => false,
                    'starts_at' => now()->setTimestamp($work->start_at)->toIso8601String(), 'ends_at' => now()->setTimestamp($work->end())->toIso8601String(), 'ahead' => 168, 'repeat' => 'none', 'repeat_until' => null, 'zone' => $work->zone,
                ], $author)->id;
            }
            $work->refresh();
            $work->told = ['news' => [...($work->told['news'] ?? []), ...$notes]] + $work->told;
            $work->save();
        });
    }

    /** What it was about is over, so the note is, too. */
    private static function quietNews(Work $work): void
    {
        if (($work->told['news'] ?? []) === [] || ! Sources::has('news')) {
            return;
        }
        rescue(function () use ($work): void {
            // One by one: the times of News pass through its own cast, which a mass update would go round.
            foreach (\News\Models\Note::query()->whereKey($work->told['news'])->get() as $note) {
                if ($note->starts_at?->isFuture()) {
                    // It has not begun and never will.
                    $note->forceFill(['published' => false])->save();
                } elseif ($note->ends_at === null || $note->ends_at->isFuture()) {
                    $note->forceFill(['ends_at' => now()])->save();
                }
            }
            \News\Desk::changed();
        });
    }

    public static function link(Work $work, User $user): string
    {
        if ($work->server_id === null) {
            return Guard::looks($user) ? url('/admin/extensions/planner').'#part=work&work='.$work->id : url('/');
        }

        return url('/server/'.DB::table('servers')->where('id', $work->server_id)->value('uuidShort').'/planner').'#part=work&work='.$work->id;
    }
}
