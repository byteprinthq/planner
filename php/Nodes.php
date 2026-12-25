<?php

declare(strict_types=1);

namespace Planner;

use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Throwable;

/** What servers do right now, in as few questions as possible. */
final class Nodes
{
    /** From so many servers of one machine on it is asked once about all it has. */
    private const int FEW = 4;

    /**
     * @param array<int, Server> $servers
     * @return array<int, array{state: string, uptime: int}|null> by server: running, starting, stopping or offline, and since how many seconds it runs. Null: the machine does not answer.
     */
    public static function states(array $servers): array
    {
        $found = [];
        foreach (collect($servers)->groupBy('node_id') as $some) {
            if ($some->count() < self::FEW) {
                foreach ($some as $server) {
                    $found[$server->id] = rescue(fn (): array => self::read(Daemon::server($server)->details()), null, false);
                }

                continue;
            }
            $all = self::all($some->first()->node);
            foreach ($some as $server) {
                $found[$server->id] = $all === null ? null : ($all[$server->uuid] ?? ['state' => 'offline', 'uptime' => 0]);
            }
        }

        return $found;
    }

    /** @return array<string, array{state: string, uptime: int}>|null */
    private static function all(Node $node): ?array
    {
        try {
            $answer = Http::withToken($node->getDecryptedKey())->acceptJson()->connectTimeout(3)->timeout(12)->withOptions(['verify' => App::isProduction()])->get($node->getConnectionAddress().'/api/servers');
            $list = $answer->successful() ? $answer->json() : null;
        } catch (Throwable) {
            return null;
        }
        if (! is_array($list)) {
            return null;
        }
        $all = [];
        foreach ($list as $one) {
            if (is_string($one['configuration']['uuid'] ?? null)) {
                $all[$one['configuration']['uuid']] = self::read($one);
            }
        }

        return $all;
    }

    /** @param array<string, mixed> $one @return array{state: string, uptime: int} */
    private static function read(array $one): array
    {
        $state = $one['state'] ?? 'offline';

        return ['state' => is_string($state) ? $state : 'offline', 'uptime' => intdiv((int) ($one['utilization']['uptime'] ?? 0), 1000)];
    }
}
