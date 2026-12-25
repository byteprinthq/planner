<?php

// What runs later, from the queue or the scheduler, asks for every right again at that moment. Nothing here reaches a machine: what would be sent is counted.
declare(strict_types=1);

namespace News {
    final class Words
    {
        public const array LANGUAGES = ['en', 'ar', 'de', 'fr', 'es', 'ru', 'zh-Hans'];
    }
    final class Desk
    {
        public static array $saved = [];

        public static function save(object $note, array $input, object $author): object
        {
            self::$saved[] = $input;

            return (object) ['id' => count(self::$saved)];
        }

        public static function changed(): void {}
    }
}

namespace News\Models {
    final class Note {}
}

namespace ZrzurBot {
    final class Hand
    {
        public static array $told = [];

        public static function person(string $id, object $user, string $kind, array $words, ?string $url, array $actions): bool
        {
            self::$told[] = [$user->id, $kind, $words, $url];

            return true;
        }
    }
}

namespace {
    require __DIR__.'/stand.php';

    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Notification;
    use Illuminate\Support\Facades\Queue;
    use Planner\Bell;
    use Planner\Part;
    use Planner\Post;
    use Planner\Tell;
    use Planner\Work;
    use Planner\Worker;
    use Pterodactyl\Contracts\Servers\SendsServerCommands;
    use Pterodactyl\Models\Server;
    use Pterodactyl\Models\Subuser;
    use Pterodactyl\Services\Extensions\ExtensionRepository;

    register_shutdown_function(sweep(...));
    sweep();
    Queue::fake();
    Notification::fake();
    $sent = [];
    $app->instance(SendsServerCommands::class, new class($sent) implements SendsServerCommands
    {
        public function __construct(private array &$sent) {}

        public function send(Server $server, string $command): void
        {
            $this->sent[] = $command;
        }
    });
    $owner = person('owner');
    $helper = person('helper');
    $looker = person('looker');
    $admin = person('admin', true);
    $server = paper($owner);
    $make = function (?int $of, int $user, array $with = []) use ($server): array {
        DB::table('plnr_works')->whereIn('id', DB::table('plnr_parts')->where('server_id', $server->id)->pluck('work_id'))->delete();
        $work = Work::query()->create($with + ['server_id' => $of, 'user_id' => $user, 'user_name' => 'x', 'title' => 'CANARY title', 'about' => 'CANARY about', 'zone' => 'UTC', 'start_at' => time() + 290, 'minutes' => 30, 'pace' => 'together', 'at_once' => 2, 'quiet' => false, 'made_at' => time(),
            'tell' => ['console' => true, 'minutes' => [5], 'text' => 'Soon: {minutes}', 'with' => 'say {text}', 'people' => true, 'news' => true], 'steps' => [['type' => 'command', 'text' => 'CANARY command']]]);

        return [$work, Part::query()->create(['work_id' => $work->id, 'server_id' => $server->id, 'node_id' => $server->node_id, 'name' => $server->name])];
    };

    // Every kind of step, with its right and without it.
    $hindered = fn (Work $work, array $step): ?string => Worker::hindered($work, Server::query()->findOrFail($server->id), $work->user(), $step);
    $rights = ['command' => 'control.console', 'backup' => 'backup.create', 'stop' => 'control.stop', 'start' => 'control.start', 'restart' => 'control.restart', 'check' => null, 'wait' => null];
    [$work] = $make($server->id, $helper->id);
    foreach ($rights as $type => $right) {
        helper($helper, $server, array_filter(['ext.planner.view', 'ext.planner.work', $right]));
        is("$type with its right", null, $hindered($work, ['type' => $type]));
        if ($right !== null) {
            helper($helper, $server, ['ext.planner.view', 'ext.planner.work', ...array_diff(array_filter($rights), [$right])]);
            is("$type without $right", 'rights', $hindered($work, ['type' => $type]));
        }
        helper($helper, $server, ['ext.planner.view', ...array_filter($rights)]);
        is("$type without the right to plan", 'rights', $hindered($work, ['type' => $type]));
        Subuser::query()->where('user_id', $helper->id)->delete();
        is("$type after the help has ended", 'rights', $hindered($work, ['type' => $type]));
    }
    helper($helper, $server, ['ext.planner.view', 'ext.planner.work', ...array_filter($rights)]);
    installed(true);
    Plans\Plans::$open = false;
    is('closed by Plans', 'closed', $hindered($work, ['type' => 'command']));
    Plans\Plans::$open = true;
    installed(false);
    DB::table('servers')->where('id', $server->id)->update(['status' => 'suspended']);
    is('suspended', 'busy', $hindered($work, ['type' => 'command']));
    DB::table('servers')->where('id', $server->id)->update(['status' => null]);
    DB::table('plnr_works')->where('id', $work->id)->update(['user_id' => null]);
    is('whoever planned it is deleted', 'rights', $hindered($work->fresh(), ['type' => 'check']));

    // A whole turn of the queue.
    [$work, $part] = $make($server->id, $helper->id, ['status' => 'running']);
    helper($helper, $server, ['ext.planner.view', 'ext.planner.work']);
    Worker::turn($work->id);
    is('the queue sends nothing without the right', [[], 'held', 'rights', 'held'], [$sent, $part->refresh()->status, $part->note, $work->refresh()->status]);
    helper($helper, $server, ['ext.planner.view', 'ext.planner.work', 'control.console']);
    [$work, $part] = $make($server->id, $helper->id, ['status' => 'running']);
    Worker::turn($work->id);
    is('with it once', [['CANARY command'], 'done'], [$sent, $work->refresh()->status]);

    // Warnings to the players.
    $sent = [];
    [$work] = $make($server->id, $helper->id);
    Bell::ring($work);
    is('a warning', ['say Soon: 5'], $sent);
    $sent = [];
    [$work] = $make($server->id, $helper->id);
    helper($helper, $server, ['ext.planner.view', 'ext.planner.work']);
    Bell::ring($work);
    is('none without the console', [], $sent);

    // An administrator who is none any more.
    [$work] = $make(null, $admin->id);
    is('an administrator', null, $hindered($work, ['type' => 'stop']));
    DB::table('users')->where('id', $admin->id)->update(['root_admin' => false]);
    is('who is none any more', 'rights', $hindered($work, ['type' => 'stop']));
    is('hears nothing of it either', false, Tell::steers($work, $admin->fresh()));
    $enabled = app(ExtensionRepository::class)->enabled();
    $enabled->put('news', true);
    Tell::planned($work);
    is('and News gets no note from them', [], News\Desk::$saved);
    DB::table('users')->where('id', $admin->id)->update(['root_admin' => true]);

    // News: everybody who can open the server reads it, so nothing written for this work is in it.
    Tell::planned($work);
    $note = News\Desk::$saved[0] ?? [];
    is('a note for this server only', ['servers', [$server->id]], [$note['place'] ?? null, $note['targets'] ?? null]);
    is('without title, text and commands of the work', false, str_contains(json_encode($note), 'CANARY'));
    is('in every language', News\Words::LANGUAGES, array_keys($note['texts'] ?? []));
    News\Desk::$saved = [];
    installed(true);
    Plans\Plans::$open = false;
    Tell::planned($work->refresh());
    is('no note where Plans has closed Planner', [], array_merge(...array_column(News\Desk::$saved, 'targets')));
    Plans\Plans::$open = true;
    installed(false);
    $enabled->forget('news');

    // The bot.
    $enabled->put('zrzurbot', true);
    helper($helper, $server, ['websocket.connect']);
    helper($looker, $server, ['ext.planner.view']);
    [$work] = $make($server->id, $owner->id);
    (new Post($work->id, 'planned', null))->handle();
    is('the bot is given only who may look', [$looker->id], array_column(ZrzurBot\Hand::$told, 0));
    is('and no command', false, str_contains(json_encode(ZrzurBot\Hand::$told), 'CANARY command'));
    ZrzurBot\Hand::$told = [];
    DB::table('plnr_works')->where('id', $work->id)->update(['user_id' => $helper->id]);
    (new Post($work->id, 'trouble', [$helper->id]))->handle();
    is('whoever planned it and may no longer look hears nothing', [], ZrzurBot\Hand::$told);
    $enabled->forget('zrzurbot');
    is('and no mail instead', false, array_any(Notification::sentNotifications()[Pterodactyl\Models\User::class] ?? [], fn (array $of): bool => isset($of[Planner\Letter::class])));
    done();
}
