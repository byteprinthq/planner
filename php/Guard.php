<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Http\Request;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** Who may do what. The panel lets every person of a server through to the routes of an extension. */
final class Guard
{
    public static function let(Request $request, Server $server, string ...$rights): User
    {
        $user = $request->user();
        abort_unless($user->can('ext.planner.view', $server) && Allowed::open($server), 403);
        foreach ($rights as $right) {
            throw_unless($user->can($right, $server), new Refused('right', 403, ['right' => $right]));
        }

        return $user;
    }

    /** Who may know that work is planned for a server, now. Asked again whenever something is sent later. */
    public static function hears(User $user, Server $server): bool
    {
        return $user->can('ext.planner.view', $server) && Allowed::open($server);
    }

    /** Something two versions of a thing are told apart by. With the key of the panel, so that nobody can try out what a command in it may be. */
    public static function mark(mixed ...$of): string
    {
        return substr(hash_hmac('sha256', (string) json_encode($of), (string) config('app.key')), 0, 16);
    }

    /** Administrators who may look at all servers. */
    public static function looks(User $user): bool
    {
        return (bool) $user->root_admin && $user->can('admin:servers.read');
    }

    /** ... and who may do something to them. */
    public static function steers(User $user): bool
    {
        return (bool) $user->root_admin && $user->can(['admin:servers.read', 'admin:servers.update']);
    }
}
