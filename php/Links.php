<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** The calendar as an address for the calendar program of a person. Whoever has the address can read it, so it can be renewed. */
final class Links
{
    private const int AHEAD = 60;

    private const int MOST = 2000;

    /** @return array{url: string, made: int, used: int|null}|null */
    public static function of(User $user, int $server): ?array
    {
        $row = DB::table('plnr_links')->where('user_id', $user->id)->where('server_id', $server)->first();

        return $row === null ? null : ['url' => url('/extensions/planner/calendar/'.Crypt::decryptString($row->secret).'.ics'), 'made' => (int) $row->made_at, 'used' => $row->used_at === null ? null : (int) $row->used_at];
    }

    /** A new address. The old one is worth nothing from then on. @return array{url: string, made: int, used: int|null} */
    public static function make(User $user, int $server): array
    {
        $secret = Str::random(48);
        DB::table('plnr_links')->upsert([['user_id' => $user->id, 'server_id' => $server, 'hash' => hash('sha256', $secret), 'secret' => Crypt::encryptString($secret), 'language' => mb_substr($user->language ?? 'en', 0, 10), 'made_at' => time(), 'used_at' => null]], ['user_id', 'server_id'], ['hash', 'secret', 'language', 'made_at', 'used_at']);

        return self::of($user, $server);
    }

    public static function drop(User $user, int $server): void
    {
        DB::table('plnr_links')->where('user_id', $user->id)->where('server_id', $server)->delete();
    }

    /** The route has no session: the secret in the address is all there is. What its person may see is asked anew every time. */
    public static function serve(Request $request, string $secret): Response
    {
        $row = strlen($secret) === 48 ? DB::table('plnr_links')->where('hash', hash('sha256', $secret))->first() : null;
        $user = $row === null ? null : User::query()->find($row->user_id);
        $server = $row === null || (int) $row->server_id === 0 ? null : Server::query()->find($row->server_id);
        $good = $user !== null && ((int) $row->server_id === 0
            ? Guard::looks($user) && Options::links()
            : $server !== null && $server->status !== 'suspended' && $user->can('ext.planner.view', $server) && Allowed::open($server) && Options::links($server));
        if ($row !== null && ! self::entitled($user, (int) $row->server_id, $server)) {
            // Gone for good: it does not come to life again when the person comes back.
            DB::table('plnr_links')->where('id', $row->id)->delete();
        }
        // Every no looks the same, so that nobody can find out what there once was.
        abort_unless($good, 404);
        if ((int) $row->used_at < time() - 3600) {
            DB::table('plnr_links')->where('id', $row->id)->update(['used_at' => time()]);
        }
        App::setLocale($row->language);
        // What is kept for five minutes belongs to these rights. With others it is written anew.
        $rights = $server === null ? '' : md5((string) json_encode([$user->root_admin, $server->owner_id === $user->id, $server->subusers->firstWhere('user_id', $user->id)?->permissions]));
        $text = Cache::remember("planner:ics:$row->hash:$rights", 300, fn (): string => self::write($user, $server));

        return new Response($text, 200, ['Content-Type' => 'text/calendar; charset=utf-8', 'Content-Disposition' => 'inline; filename="planner.ics"', 'Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex', 'Referrer-Policy' => 'no-referrer']);
    }

    private static function entitled(?User $user, int $id, ?Server $server): bool
    {
        return $user !== null && ($id === 0 ? Guard::looks($user) : $server !== null && $user->can('ext.planner.view', $server));
    }

    /** Takes addresses away whose person may not look any more: at once when somebody is removed or loses the right, and once a day for the rest. */
    public static function weed(?int $user = null, ?int $server = null): void
    {
        foreach (DB::table('plnr_links')->when($user !== null, fn ($query) => $query->where('user_id', $user))->when($server !== null, fn ($query) => $query->where('server_id', $server))->orderBy('id')->lazyById(200) as $row) {
            if (! self::entitled(User::query()->find($row->user_id), (int) $row->server_id, (int) $row->server_id === 0 ? null : Server::query()->find($row->server_id))) {
                DB::table('plnr_links')->where('id', $row->id)->delete();
            }
        }
    }

    private static function write(User $user, ?Server $server): string
    {
        $say = fn (string $word, array $with = []): string => (string) trans("ext-planner::ui.$word", $with);
        $from = time() - 86400;
        $to = time() + self::AHEAD * 86400;
        $all = $server !== null ? Sources::server($server, $user, $from, $to) : Sources::everywhere($from, $to);
        $names = $server !== null ? [$server->id => $server->name] : DB::table('servers')->pluck('name', 'id')->all();
        $title = $server !== null ? "$server->name, Planner" : 'Planner';
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Zrzur//Planner//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH', 'X-WR-CALNAME:'.self::plain($title), 'REFRESH-INTERVAL;VALUE=DURATION:PT1H', 'X-PUBLISHED-TTL:PT1H'];
        $stamp = gmdate('Ymd\THis\Z');
        // With thousands of schedules the nearest days count, not the first servers of the list.
        $holds = Calendar::holds($server !== null ? [$server->id] : null);
        $times = [];
        foreach ($all as $place => $one) {
            if (! $one->often()) {
                foreach ($one->between(max($from, $one->at === null ? 0 : $one->next ?? 0), $to, self::MOST) as $at) {
                    if (! Calendar::held($holds, $one, $at)) {
                        $times[] = [$at, $place];
                    }
                }
            }
            if (count($times) > self::MOST * 20) {
                sort($times);
                $times = array_slice($times, 0, self::MOST);
            }
        }
        sort($times);
        foreach (array_slice($times, 0, self::MOST) as [$at, $place]) {
            $one = $all[$place];
            $does = implode(', ', array_map(fn (string $does): string => $say("does.$does"), array_values(array_unique(array_column($one->marks, 1)))));
            $name = $one->name ?? $does;
            array_push($lines, 'BEGIN:VEVENT', 'UID:'.sha1($one->key).'-'.$at.'@planner', "DTSTAMP:$stamp", 'DTSTART:'.gmdate('Ymd\THis\Z', $at), 'DTEND:'.gmdate('Ymd\THis\Z', $at + max(300, $one->length())),
                'SUMMARY:'.self::plain($server === null && isset($names[$one->server]) ? "{$names[$one->server]}: $name" : $name), 'DESCRIPTION:'.self::plain($does), 'TRANSP:TRANSPARENT', 'END:VEVENT');
        }
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(self::fold(...), $lines))."\r\n";
    }

    private static function plain(string $text): string
    {
        return str_replace(['\\', ';', ',', "\r\n", "\n", "\r"], ['\\\\', '\;', '\,', '\n', '\n', '\n'], (string) preg_replace('/[\x00-\x09\x0b\x0c\x0e-\x1f\x7f]/', ' ', mb_scrub(substr($text, 0, 8000))));
    }

    /** Lines of a calendar are at most 75 bytes long; the next one goes on after a space. */
    private static function fold(string $line): string
    {
        $out = '';
        while (strlen($line) > 73) {
            $piece = mb_strcut($line, 0, 73);
            $out .= $piece."\r\n ";
            $line = substr($line, strlen($piece));
        }

        return $out.$line;
    }
}
