<?php

// For tests/plans.php: a panel with the files next to this one, a stand-in for \Plans\Plans, and requests as a person.
declare(strict_types=1);

namespace Plans {
    /** Set by the test: what the stand-in answers. */
    final class Plans
    {
        public static bool $open = true;

        /** @var array<string, mixed> */
        public static array $limits = [];

        public static function open(string $extension, mixed $server): bool
        {
            return self::$open;
        }

        public static function limit(string $extension, mixed $server, string $key): mixed
        {
            if (array_key_exists($key, self::$limits)) {
                return self::$limits[$key];
            }

            return json_decode((string) file_get_contents(__DIR__.'/../plans.json'), true)['limits'][$key]['default'];
        }
    }
}

namespace {
    use Illuminate\Contracts\Http\Kernel;
    use Illuminate\Http\Request;
    use Pterodactyl\Services\Extensions\ExtensionRepository;

    require '/app/vendor/autoload.php';
    // The files next to this one, not the ones that are installed. Loaded before the panel starts, so that it cannot load the others first.
    $manifest = json_decode((string) file_get_contents(__DIR__.'/../extension.json'), true);
    foreach ($manifest['autoload'] as $namespace => $folder) {
        $root = __DIR__.'/../'.rtrim($folder, '/').'/';
        spl_autoload_register(function (string $class) use ($namespace, $root): void {
            if (str_starts_with($class, $namespace) && is_file($file = $root.str_replace('\\', '/', substr($class, strlen($namespace))).'.php')) {
                require $file;
            }
        }, prepend: true);
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            class_exists($namespace.str_replace(['/', '.php'], ['\\', ''], substr($file->getPathname(), strlen($root))));
        }
    }
    $app = require '/app/bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    $app->instance('request', Request::create('/'));
    $app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class
    {
        public function handle($request, $next)
        {
            return $next($request);
        }
    });

    // Hundreds of questions in a minute are the test, not somebody who should be slowed down. In this process only.
    foreach ([Illuminate\Routing\Middleware\ThrottleRequests::class, Illuminate\Routing\Middleware\ThrottleRequestsWithRedis::class] as $slow) {
        $app->bind($slow, fn () => new class
        {
            public function handle($request, $next)
            {
                return $next($request);
            }
        });
    }

    /** Whether the panel has Plans: the stand-in counts only then. */
    function installed(bool $there): void
    {
        $enabled = app(ExtensionRepository::class)->enabled();
        $there ? $enabled->put('plans', true) : $enabled->forget('plans');
    }

    $wrong = $asked = 0;
    function is(string $what, mixed $want, mixed $got): void
    {
        $GLOBALS['asked']++;
        if ($want !== $got) {
            $GLOBALS['wrong']++;
            echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
        }
    }

    /** @return array{int, mixed} */
    function ask(mixed $user, string $method, string $url, array $body = []): array
    {
        global $app, $kernel;
        $app->forgetScopedInstances();
        $request = Request::create($url, $method, $method === 'GET' ? $body : [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode($body));
        $app->instance('request', $request);
        $app['auth']->forgetGuards();
        $user === null || $app['auth']->guard('web')->setUser($user->fresh());
        $response = $kernel->handle($request);

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    }

    /** The same with a key instead of a session. @return array{int, mixed} */
    function askKey(string $key, string $method, string $url, array $body = []): array
    {
        global $app, $kernel;
        $app->forgetScopedInstances();
        $app['auth']->forgetGuards();
        $request = Request::create($url, $method, $method === 'GET' ? $body : [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => "Bearer $key"], content: $method === 'GET' ? null : json_encode($body));
        $app->instance('request', $request);
        $response = $kernel->handle($request);

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    }

    function done(): never
    {
        echo "{$GLOBALS['asked']} asked, {$GLOBALS['wrong']} wrong\n";
        exit($GLOBALS['wrong'] === 0 ? 0 : 1);
    }
}

namespace {
    /** The same test script twice at the same moment, as `<script> one <arguments>`; what each printed last. @return list<string> */
    function twice(string $script, array $arguments): array
    {
        $start = microtime(true) + 10;
        $running = [];
        foreach ([1, 2] as $one) {
            $process = proc_open([PHP_BINARY, $script, 'one', (string) $start, ...array_map('strval', $arguments)], [1 => ['pipe', 'w']], $pipes);
            $running[] = [$process, $pipes[1]];
        }

        return array_map(function (array $one): string {
            $out = trim((string) stream_get_contents($one[1]));
            proc_close($one[0]);

            return (string) strrchr("\n".$out, "\n") === '' ? '' : trim((string) strrchr("\n".$out, "\n"));
        }, $running);
    }
}

namespace {
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Str;
    use Pterodactyl\Models\Server;
    use Pterodactyl\Models\Subuser;
    use Pterodactyl\Models\User;

    /** People and servers of this test only, all called "plan-test...". Everything is taken away at the end, also after an error. */
    function person(string $name, bool $admin = false): User
    {
        $name = "plan-test-$name-".Str::lower(Str::random(5));

        return User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => $name, 'email' => "$name@example.test", 'name_first' => 'Plan', 'name_last' => 'Test', 'password' => '!', 'language' => 'en', 'root_admin' => $admin])->fresh();
    }

    /** A server in the database only: no machine knows it. */
    function paper(User $owner, string $name = 'plan-test', array $with = []): Server
    {
        $uuid = (string) Str::uuid();
        $copy = array_diff_key((array) DB::table('servers')->orderBy('id')->first(), ['id' => 1]);
        // An address nothing listens on: every server of the panel needs one of its own.
        $address = DB::table('allocations')->insertGetId(['node_id' => $copy['node_id'], 'ip' => '192.0.2.1', 'port' => 1024 + (int) DB::table('allocations')->max('id') % 60000, 'notes' => 'plan-test']);

        return Server::query()->findOrFail(DB::table('servers')->insertGetId($with + ['uuid' => $uuid, 'uuidShort' => substr($uuid, 0, 8), 'name' => $name, 'owner_id' => $owner->id, 'allocation_id' => $address, 'external_id' => null, 'status' => null, 'backup_limit' => 5] + $copy));
    }

    /** @param list<string> $rights */
    function helper(User $user, Server $server, array $rights): void
    {
        Subuser::query()->where('user_id', $user->id)->where('server_id', $server->id)->delete();
        Subuser::query()->forceCreate(['user_id' => $user->id, 'server_id' => $server->id, 'permissions' => $rights]);
    }

    function sweep(): void
    {
        $people = User::query()->where('username', 'like', 'plan-test-%')->pluck('id');
        $servers = DB::table('servers')->whereIn('owner_id', $people)->pluck('id');
        DB::table('plnr_works')->whereIn('user_id', $people)->delete();
        DB::table('plnr_spreads')->whereIn('user_id', $people)->delete();
        DB::table('activity_logs')->whereIn('id', DB::table('activity_log_subjects')->where('subject_type', 'server')->whereIn('subject_id', $servers)->pluck('activity_log_id'))->delete();
        foreach (['backups', 'subusers'] as $table) {
            DB::table($table)->whereIn('server_id', $servers)->delete();
        }
        DB::table('servers')->whereIn('id', $servers)->delete();
        DB::table('allocations')->where('notes', 'plan-test')->delete();
        DB::table('api_keys')->whereIn('user_id', $people)->delete();
        DB::table('users')->whereIn('id', $people)->delete();
    }

    /** What the panel wrote into its log since this began. */
    function written(): string
    {
        static $size = null;
        $logs = glob('/app/storage/logs/laravel-*.log') ?: [];
        if ($size === null) {
            $size = array_combine($logs, array_map(filesize(...), $logs));

            return '';
        }
        clearstatcache();

        return implode("\n", array_map(fn (string $file): string => (string) file_get_contents($file, offset: $size[$file] ?? 0), $logs));
    }
}
