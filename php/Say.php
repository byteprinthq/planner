<?php

declare(strict_types=1);

namespace Planner;

use Pterodactyl\Models\Server;

/** How a game says something to everybody who plays: a command of its console with {text} in it. */
final class Say
{
    /** Words in the name of the egg or its start command. The first that fits counts. */
    private const array GAMES = [
        'bungee|waterfall' => 'alert {text}',
        // A proxy without such a command, and games whose console takes none.
        'velocity|valheim|satisfactory|enshrouded|v ?rising' => null,
        'zomboid' => 'servermsg "{text}"',
        '7 ?days|7dtd|7daystodie' => 'say "{text}"',
        'ark[: ]|ark$|shootergame|arkascended' => 'ServerChat {text}',
        'factorio' => '{text}',
        'minecraft|paper|purpur|spigot|bukkit|forge|fabric|quilt|sponge|bedrock|vanilla|terraria|tshock|tmodloader|rust|counter|csgo|cs2|garry|srcds|team fortress|left 4 dead|unturned' => 'say {text}',
    ];

    /** Null: not known for this game. The server has its egg with it. */
    public static function with(Server $server): ?string
    {
        if (in_array('eula', (array) $server->egg->inherit_features, true)) {
            return 'say {text}';
        }
        foreach ([$server->egg->name, $server->egg->startup] as $where) {
            foreach (self::GAMES as $words => $with) {
                if (preg_match("/($words)/i", (string) $where) === 1) {
                    return $with;
                }
            }
        }

        return null;
    }

    public static function line(string $with, string $text): string
    {
        // A quotation mark would end the text too early, and a second line would be a second command.
        $text = trim((string) preg_replace('/[\p{Cc}\x{2028}\x{2029}]+/u', ' ', strtr(mb_scrub(substr($text, 0, 1600)), ['"' => "'", '\\' => '/'])));

        return str_replace('{text}', mb_substr($text, 0, 200), $with);
    }
}
