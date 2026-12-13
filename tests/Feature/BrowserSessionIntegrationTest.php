<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cache\CacheInterface;
use Infocyph\CacheLayer\Cache\Lock\LockHandle;
use Infocyph\CacheLayer\Cache\Lock\LockProviderInterface;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\Exceptions\QueryException;
use Infocyph\Foundation\Application\FoundationBuildContext;
use Infocyph\Foundation\Application\ServiceProvider;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Logging\ExceptionReporter;
use Infocyph\Foundation\Session\BrowserSession;
use Infocyph\Foundation\Session\Middleware\CsrfMiddleware;
use Infocyph\Foundation\Session\Middleware\SessionMiddleware;
use Infocyph\Foundation\Session\SessionConfig;
use Infocyph\Foundation\Session\SessionExecutionState;
use Infocyph\Foundation\Session\SessionManager;
use Infocyph\Foundation\Session\SessionStoreInterface;
use Infocyph\Foundation\Session\Store\ArraySessionStore;
use Infocyph\Foundation\Session\Store\CacheSessionStore;
use Infocyph\Foundation\Session\Store\DatabaseSessionStore;
use Infocyph\Foundation\Session\Store\FileSessionStore;
use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;
use Infocyph\Webrick\Runtime\Http\RuntimeRequestContext;
use Psr\Log\AbstractLogger;

final class BrowserSessionResolutionProbe extends ServiceProvider
{
    private bool $resolved = false;

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    #[\Override]
    public function contribute(ContainerBuilder $builder, FoundationBuildContext $context): void
    {
        unset($context);
        $builder->onResolved(SessionManager::class, function (string $service): void {
            $this->resolved = $service === SessionManager::class;
        });
    }

    public function wasResolved(): bool
    {
        return $this->resolved;
    }
}

it('persists session data and expires flash data after its next request', function (): void {
    [$middleware] = browserSessionStack();

    $first = $middleware(
        Request::fake(headers: ['Host' => 'example.test'], uri: 'https://example.test/first'),
        static function (Request $request): Response {
            $session = BrowserSession::fromRequest($request);
            $session->put('user_id', 42);
            $session->flash('notice', 'saved');

            return Response::json(['token' => $session->csrfToken()]);
        },
    );
    $id = browserSessionCookieId($first);

    $second = $middleware(
        Request::fake(headers: ['Host' => 'example.test'], uri: 'https://example.test/second')
            ->withCookieParams(['infbyte_session' => $id]),
        static fn(Request $request): Response => Response::json([
            'user_id' => BrowserSession::fromRequest($request)->get('user_id'),
            'notice' => BrowserSession::fromRequest($request)->get('notice'),
        ]),
    );
    $third = $middleware(
        Request::fake(headers: ['Host' => 'example.test'], uri: 'https://example.test/third')
            ->withCookieParams(['infbyte_session' => $id]),
        static fn(Request $request): Response => Response::json([
            'user_id' => BrowserSession::fromRequest($request)->get('user_id'),
            'notice' => BrowserSession::fromRequest($request)->get('notice'),
        ]),
    );

    expect(browserSessionJson($second))->toBe(['user_id' => 42, 'notice' => 'saved'])
        ->and(browserSessionJson($third))->toBe(['user_id' => 42, 'notice' => null])
        ->and($first->getHeaderLine('Set-Cookie'))->toContain('Secure', 'HttpOnly', 'SameSite=Lax');
});

it('preserves mixed session values across requests without narrowing them to observed samples', function (): void {
    [$middleware] = browserSessionStack();
    $values = ['disabled' => false, 'missing' => null, 'ratio' => 1.25, 'negative' => -7, 'nested' => [false, null]];
    $first = $middleware(
        Request::fake(headers: ['Host' => 'example.test'], uri: 'https://example.test/write'),
        static function (Request $request) use ($values): Response {
            $session = BrowserSession::fromRequest($request);
            foreach ($values as $key => $value) {
                $session->put($key, $value);
            }
            $session->flash('mixed_flash', false);

            return Response::json([]);
        },
    );
    $second = $middleware(
        Request::fake(headers: ['Host' => 'example.test'], uri: 'https://example.test/read')
            ->withCookieParams(['infbyte_session' => browserSessionCookieId($first)]),
        static fn(Request $request): Response => Response::json(BrowserSession::fromRequest($request)->all()),
    );

    expect(browserSessionJson($second))->toBe([...$values, 'mixed_flash' => false]);
});

it('finalizes abandoned browser sessions when their native request scope is discarded', function (): void {
    [, $manager, , , $container] = browserSessionStack();

    $session = browserSessionWithinScope($container, static function () use ($manager): BrowserSession {
        $session = $manager->open(null);
        $manager->enter($session);
        $session->put('scope_owned', true);

        return $session;
    });

    if (!$session instanceof BrowserSession) {
        throw new \UnexpectedValueException('Browser session fixture must return an owned session.');
    }
    expect(function () use ($session): void {
        $session->put('after_scope', true);
    })
        ->toThrow(LogicException::class, 'finalized for this request');
});

it('finalizes browser sessions before deferred response bodies are produced', function (): void {
    [$middleware, $manager, $store, , $container] = browserSessionStack();

    $response = $middleware(
        Request::fake(headers: ['Host' => 'example.test'], uri: 'https://example.test/stream'),
        static function (Request $request): Response {
            $session = BrowserSession::fromRequest($request);
            $session->put('before_stream', true);

            return Response::stream(static function () use ($session): iterable {
                $session->put('late_stream_write', true);
                yield 'streamed';
            });
        },
    );
    $id = browserSessionCookieId($response);
    $producer = $response->getProducer();
    if ($producer === null) {
        throw new \RuntimeException('Expected the finalized stream producer.');
    }
    expect(fn() => iterator_to_array($producer()))
        ->toThrow(LogicException::class, 'finalized for this request');

    $saved = browserSessionWithinScope(
        $container,
        static fn(): array => $manager->open($id)->all(),
    );
    expect($saved)->toBe(['before_stream' => true])
        ->and($store->load($id, time())?->data)->toBe(['before_stream' => true]);
});

it('regenerates identifiers without retaining the old session record', function (): void {
    [$middleware, $manager, $store, , $container] = browserSessionStack();

    $first = $middleware(
        Request::fake(headers: ['Host' => 'example.test'], uri: 'https://example.test/login'),
        static function (Request $request): Response {
            BrowserSession::fromRequest($request)->put('before', true);

            return Response::json(['ok' => true]);
        },
    );
    $oldId = browserSessionCookieId($first);
    $second = $middleware(
        Request::fake(headers: ['Host' => 'example.test'], uri: 'https://example.test/rotate')
            ->withCookieParams(['infbyte_session' => $oldId]),
        static function (Request $request): Response {
            $session = BrowserSession::fromRequest($request);
            $session->regenerate();

            return Response::json(['before' => $session->get('before')]);
        },
    );
    $newId = browserSessionCookieId($second);
    $before = browserSessionWithinScope(
        $container,
        static fn(): mixed => $manager->open($newId)->get('before'),
    );

    expect($newId)->not->toBe($oldId)
        ->and($store->load($oldId, time()))->toBeNull()
        ->and($before)->toBeTrue();
});

it('accepts CSRF tokens only from the configured header or body', function (): void {
    [$sessionMiddleware, , $store, $config] = browserSessionStack();
    $csrf = new CsrfMiddleware($config);
    $bootstrap = $sessionMiddleware(
        Request::fake(headers: ['Host' => 'example.test'], uri: 'https://example.test/form'),
        static fn(Request $request): Response => Response::json([
            'token' => BrowserSession::fromRequest($request)->csrfToken(),
        ]),
    );
    $id = browserSessionCookieId($bootstrap);
    $token = browserSessionJson($bootstrap)['token'] ?? null;
    if (!is_string($token)) {
        throw new \UnexpectedValueException('CSRF bootstrap must issue a string token.');
    }

    $header = $sessionMiddleware(
        Request::fake(
            headers: ['Host' => 'example.test', 'Origin' => 'https://example.test', 'X-CSRF-Token' => $token],
            method: 'POST',
            uri: 'https://example.test/save',
        )->withCookieParams(['infbyte_session' => $id]),
        static fn(Request $request): Response => $csrf($request, static fn(): Response => Response::json(['ok' => true])),
    );
    $body = $sessionMiddleware(
        Request::fake(
            post: ['_token' => $token],
            headers: ['Host' => 'example.test'],
            method: 'POST',
            uri: 'https://example.test/save',
        )->withCookieParams(['infbyte_session' => $id]),
        static fn(Request $request): Response => $csrf($request, static fn(): Response => Response::json(['ok' => true])),
    );
    $query = $sessionMiddleware(
        Request::fake(
            query: ['_token' => $token],
            headers: ['Host' => 'example.test'],
            method: 'POST',
            uri: 'https://example.test/save',
        )->withCookieParams(['infbyte_session' => $id]),
        static fn(Request $request): Response => $csrf($request, static fn(): Response => Response::json(['ok' => true])),
    );
    $foreignOrigin = $sessionMiddleware(
        Request::fake(
            headers: ['Host' => 'example.test', 'Origin' => 'https://attacker.test', 'X-CSRF-Token' => $token],
            method: 'POST',
            uri: 'https://example.test/save',
        )->withCookieParams(['infbyte_session' => $id]),
        static fn(Request $request): Response => $csrf($request, static fn(): Response => Response::json(['ok' => true])),
    );

    expect($header->getStatusCode())->toBe(200)
        ->and($body->getStatusCode())->toBe(200)
        ->and($query->getStatusCode())->toBe(419)
        ->and($foreignOrigin->getStatusCode())->toBe(419)
        ->and($store->load($id, time()))->not->toBeNull();
});

it('rejects cross-session and superseded CSRF tokens without invalidating other sessions', function (): void {
    [$sessionMiddleware, , , $config] = browserSessionStack();
    $csrf = new CsrfMiddleware($config);
    $bootstrap = static fn(): Response => $sessionMiddleware(
        Request::fake(headers: ['Host' => 'example.test'], uri: 'https://example.test/form'),
        static fn(Request $request): Response => Response::json([
            'token' => BrowserSession::fromRequest($request)->csrfToken(),
        ]),
    );
    $first = $bootstrap();
    $second = $bootstrap();
    $firstId = browserSessionCookieId($first);
    $secondId = browserSessionCookieId($second);
    $firstToken = browserSessionJson($first)['token'];
    $secondToken = browserSessionJson($second)['token'] ?? null;
    if (!is_string($firstToken) || !is_string($secondToken)) {
        throw new \UnexpectedValueException('CSRF session bootstrap must return string tokens.');
    }
    $submit = static fn(string $id, string $token): Response => $sessionMiddleware(
        Request::fake(
            headers: [
                'Host' => 'example.test',
                'Origin' => 'https://example.test',
                'X-CSRF-Token' => $token,
            ],
            method: 'POST',
            uri: 'https://example.test/save',
        )->withCookieParams(['infbyte_session' => $id]),
        static fn(Request $request): Response => $csrf(
            $request,
            static fn(): Response => Response::json(['ok' => true]),
        ),
    );

    expect($firstId)->not->toBe($secondId)
        ->and($firstToken)->not->toBe($secondToken)
        ->and($submit($secondId, $firstToken)->getStatusCode())->toBe(419)
        ->and($submit($firstId, $firstToken)->getStatusCode())->toBe(200);

    $rotated = $sessionMiddleware(
        Request::fake(headers: ['Host' => 'example.test'], uri: 'https://example.test/rotate')
            ->withCookieParams(['infbyte_session' => $firstId]),
        static fn(Request $request): Response => Response::json([
            'token' => BrowserSession::fromRequest($request)->regenerateCsrfToken(),
        ]),
    );
    $replacementToken = browserSessionJson($rotated)['token'] ?? null;
    if (!is_string($replacementToken)) {
        throw new \UnexpectedValueException('CSRF rotation must return a string token.');
    }

    expect($replacementToken)->not->toBe($firstToken)
        ->and($submit($firstId, $firstToken)->getStatusCode())->toBe(419)
        ->and($submit($firstId, $replacementToken)->getStatusCode())->toBe(200)
        ->and($submit($secondId, $secondToken)->getStatusCode())->toBe(200);
});

it('does not activate session services for routes that do not select them', function (): void {
    $project = browserSessionProject([
        'routes/web.php' => <<<'PHP'
<?php
use Infocyph\Foundation\Session\BrowserSession;
use Infocyph\Webrick\Response\Response;
use Infocyph\Webrick\Router\Facade\Router;
Router::get('/lean', static fn(): Response => Response::json(['ok' => true]));
Router::get('/state', static function (BrowserSession $session): Response {
    $session->put('visited', true);
    return Response::json(['has' => true]);
}, ['middleware' => ['session']]);
PHP,
    ]);

    try {
        $probe = new BrowserSessionResolutionProbe();
        $app = Foundation::web([
            'base_path' => $project,
            'session' => ['driver' => 'array'],
            'providers' => ['web' => [$probe]],
        ]);
        expect($probe->wasResolved())->toBeFalse();
        $leanResponse = $app->handle(Request::fake(
            headers: ['Host' => 'example.test'],
            uri: 'https://example.test/lean',
        ));
        expect($leanResponse->getStatusCode())->toBe(200)
            ->and($probe->wasResolved())->toBeFalse();
        $stateResponse = $app->handle(Request::fake(
            headers: ['Host' => 'example.test'],
            uri: 'https://example.test/state',
        ));
        expect($stateResponse->getStatusCode())->toBe(200)
            ->and(browserSessionJson($stateResponse))->toBe(['has' => true])
            ->and($probe->wasResolved())->toBeTrue();
    } finally {
        browserSessionRemoveDirectory($project);
    }
});

it('persists payloads through file and cache stores and prunes expired files', function (): void {
    $directory = sys_get_temp_dir() . '/foundation-session-store-' . bin2hex(random_bytes(5));
    $payload = new \Infocyph\Foundation\Session\SessionPayload(['account' => 7], ['notice'], time() + 60);

    try {
        $file = new FileSessionStore($directory);
        $file->save(str_repeat('a', 64), $payload);
        $cache = new CacheSessionStore(Cache::memory('foundation-session-test'));
        $cache->save(str_repeat('b', 64), $payload);
        expect($file->load(str_repeat('a', 64), time())?->data)->toBe(['account' => 7])
            ->and($cache->load(str_repeat('b', 64), time())?->flashKeys)->toBe(['notice']);
        $file->save(str_repeat('c', 64), new \Infocyph\Foundation\Session\SessionPayload([], [], time() - 1));
        expect($file->prune(time()))->toBe(1);
    } finally {
        browserSessionRemoveDirectory($directory);
    }
});

it('bounds file-session prune mutations and removes corrupt records on read', function (): void {
    $directory = sys_get_temp_dir() . '/foundation-session-prune-' . bin2hex(random_bytes(5));
    $store = new FileSessionStore($directory);
    $now = time();

    try {
        for ($index = 0; $index < 12; ++$index) {
            $store->save(
                str_pad((string) $index, 64, 'a'),
                new \Infocyph\Foundation\Session\SessionPayload([], [], $now - 1),
            );
        }
        $validId = str_repeat('f', 64);
        $store->save(
            $validId,
            new \Infocyph\Foundation\Session\SessionPayload(['valid' => true], [], $now + 60),
        );

        expect($store->prune($now, 0))->toBe(0)
            ->and($store->prune($now, -1))->toBe(0)
            ->and($store->prune($now, 5))->toBe(5)
            ->and($store->prune($now, 5))->toBe(5)
            ->and($store->prune($now, 5))->toBe(2)
            ->and($store->load($validId, $now)?->data)->toBe(['valid' => true]);

        $corruptId = str_repeat('e', 64);
        $corruptPath = $directory . DIRECTORY_SEPARATOR
            . hash('sha3-256', "foundation.session.file\0" . $corruptId)
            . '.json';
        file_put_contents($corruptPath, '{');

        expect($store->load($corruptId, $now))->toBeNull()
            ->and($corruptPath)->not->toBeFile();

        file_put_contents($corruptPath, json_encode(['expires_at' => $now + 60], JSON_THROW_ON_ERROR));
        expect($store->prune($now, 1))->toBe(1)
            ->and($corruptPath)->not->toBeFile()
            ->and($store->load($validId, $now)?->data)->toBe(['valid' => true]);
    } finally {
        browserSessionRemoveDirectory($directory);
    }
});

it('creates and uses the portable DBLayer session schema on SQLite', function (): void {
    expect(extension_loaded('pdo_sqlite'))->toBeTrue();
    $project = sys_get_temp_dir() . '/foundation-session-db-' . bin2hex(random_bytes(5));
    mkdir($project . '/database', 0775, true);

    try {
        $app = Foundation::cli([
            'base_path' => $project,
            'session' => [
                'driver' => 'database',
                'stores' => ['database' => ['connection' => 'session', 'table' => 'browser_sessions']],
            ],
            'database' => [
                'default' => 'session',
                'connections' => ['session' => ['driver' => 'sqlite', 'database' => 'database/session.sqlite']],
            ],
        ]);
        $app->execution()->run(static function () use ($app): void {
            $schema = $app->make(\Infocyph\Foundation\Session\SessionDatabaseSchema::class);
            $schema->install();
            $connection = $app->make(DBLayerFactory::class)->connection('session');
            $store = new DatabaseSessionStore($connection, 'browser_sessions');
            $id = str_repeat('d', 64);
            $payload = new \Infocyph\Foundation\Session\SessionPayload(['role' => 'admin'], [], time() + 60);
            $store->save($id, $payload);
            expect($schema->readiness()['installed'])->toBeTrue()
                ->and($store->load($id, time())?->data)->toBe(['role' => 'admin']);
            $mismatched = str_repeat('f', 64);
            $store->save($mismatched, new \Infocyph\Foundation\Session\SessionPayload(['role' => 'admin'], [], time() - 1));
            $connection->table('browser_sessions')->where('id', '=', $mismatched)->update(['expires_at' => time() + 60]);
            expect($store->load($mismatched, time()))->toBeNull();
            $store->delete($mismatched);
            $store->save(str_repeat('e', 64), new \Infocyph\Foundation\Session\SessionPayload([], [], time() - 1));
            expect($store->load(str_repeat('e', 64), time()))->toBeNull()
                ->and($connection->table('browser_sessions')->where('id', '=', str_repeat('e', 64))->first())->not->toBeNull();
            expect($store->prune(time(), 0))->toBe(0)
                ->and($store->prune(time(), -1))->toBe(0)
                ->and($store->prune(time(), 1))->toBe(1)
                ->and($store->load($id, time())?->data)->toBe(['role' => 'admin']);
        });
    } finally {
        \Infocyph\DBLayer\DB::purge();
        browserSessionRemoveDirectory($project);
    }
});

it('reports file session persistence failures without leaking PHP warnings', function (): void {
    $payload = new \Infocyph\Foundation\Session\SessionPayload(['account' => 7], [], time() + 60);
    $root = sys_get_temp_dir() . '/foundation-session-blocked-' . bin2hex(random_bytes(5));
    mkdir($root, 0700, true);
    $directory = $root . '/sessions';
    file_put_contents($directory, 'not-a-directory');

    try {
        expect(fn() => (new FileSessionStore($directory))->save(str_repeat('a', 64), $payload))
            ->toThrow(RuntimeException::class, 'Unable to create session directory');
    } finally {
        browserSessionRemoveDirectory($root);
    }
});

it('refuses nonregular session read targets without changing external files', function (): void {
    $root = sys_get_temp_dir() . '/foundation-session-target-' . bin2hex(random_bytes(5));
    $directory = $root . '/sessions';
    mkdir($directory, 0700, true);
    $id = str_repeat('d', 64);
    $path = $directory . DIRECTORY_SEPARATOR . hash('sha3-256', "foundation.session.file\0" . $id) . '.json';
    $external = $root . '/outside.json';
    $payload = new \Infocyph\Foundation\Session\SessionPayload(['outside' => true], [], time() - 60);
    file_put_contents($external, $payload->toJson());
    $store = new FileSessionStore($directory);

    try {
        mkdir($path, 0700);
        expect(fn() => $store->load($id, time()))->toThrow(RuntimeException::class, 'Invalid browser session file');
        rmdir($path);
        symlink($external, $path);
        expect(fn() => $store->load($id, time()))->toThrow(RuntimeException::class, 'Invalid browser session file')
            ->and($store->prune(time()))->toBe(0)
            ->and(is_link($path))->toBeTrue()
            ->and(file_get_contents($external))->toBe($payload->toJson());
    } finally {
        browserSessionRemoveDirectory($root);
    }
});

it('reports cache session persistence failures', function (): void {
    if (PHP_SAPI !== 'cli') {
        throw new LogicException('The PHPUnit stub requires PHP CLI.');
    }
    $payload = new \Infocyph\Foundation\Session\SessionPayload(['account' => 7], [], time() + 60);
    $cache = $this->createStub(CacheInterface::class);
    $cache->method('set')->willReturn(false);
    expect(fn() => (new CacheSessionStore($cache))->save(str_repeat('b', 64), $payload))
        ->toThrow(RuntimeException::class, 'Unable to persist the browser session');
});

it('fails browser session invalidation and rotation when native cache deletion fails', function (): void {
    if (PHP_SAPI !== 'cli') {
        throw new LogicException('The PHPUnit stub requires PHP CLI.');
    }
    $id = str_repeat('b', 64);
    $payload = new \Infocyph\Foundation\Session\SessionPayload(['account' => 7], [], time() + 60);
    $cache = $this->createStub(CacheInterface::class);
    $cache->method('get')->willReturn($payload->toArray());
    $cache->method('delete')->willReturn(false);
    $store = new CacheSessionStore($cache);
    $config = SessionConfig::fromRepository(new ConfigRepository([
        'session' => ['driver' => 'cache', 'lock' => ['enabled' => false]],
    ]), sys_get_temp_dir() . '/foundation-browser-sessions');
    $session = new BrowserSession($id, static fn(): SessionStoreInterface => $store, static fn(): null => null, $config);

    try {
        expect(fn() => $session->regenerate())->toThrow(RuntimeException::class, 'Unable to delete the browser session')
            ->and($session->id())->toBe($id)
            ->and(fn() => $session->invalidate())->toThrow(RuntimeException::class, 'Unable to delete the browser session')
            ->and($session->get('account'))->toBe(7);
    } finally {
        $session->release();
    }
});

it('reports database session failures after a connection is lost', function (): void {
    $payload = new \Infocyph\Foundation\Session\SessionPayload(['account' => 7], [], time() + 60);
    $connection = new Connection(new ConnectionConfig(['driver' => 'sqlite', 'database' => ':memory:']));
    $connection->statement(
        'CREATE TABLE browser_sessions (id VARCHAR(64) PRIMARY KEY, payload TEXT NOT NULL, expires_at BIGINT NOT NULL)',
    );
    $database = new DatabaseSessionStore($connection, 'browser_sessions');
    $database->save(str_repeat('c', 64), $payload);
    $connection->disconnect();
    expect(fn() => $database->load(str_repeat('c', 64), time()))->toThrow(QueryException::class);
});

it('reports cleanup failures without replacing the primary session failure', function (): void {
    $config = SessionConfig::fromRepository(new ConfigRepository([
        'session' => ['driver' => 'array', 'lock' => ['enabled' => true]],
    ]), sys_get_temp_dir() . '/foundation-browser-sessions');
    $store = new ArraySessionStore();
    $id = str_repeat('f', 64);
    $store->save($id, new \Infocyph\Foundation\Session\SessionPayload(['value' => 1], [], time() + 60));

    $locks = new class implements LockProviderInterface {
        public int $releases = 0;

        #[\Override]
        public function acquire(string $key, float $waitSeconds, float $leaseSeconds = 30.0): LockHandle
        {
            unset($waitSeconds);

            return new LockHandle($key, 'token', leaseSeconds: $leaseSeconds);
        }

        #[\Override]
        public function refresh(?LockHandle $handle, float $leaseSeconds): bool
        {
            return $handle !== null && $leaseSeconds > 0;
        }

        /**
         * @throws \RuntimeException
         */
        #[\Override]
        public function release(?LockHandle $handle): void
        {
            if ($handle !== null) {
                ++$this->releases;

                throw new RuntimeException('cleanup-secret');
            }
        }
    };
    $logger = new class extends AbstractLogger {
        public bool $fail = false;

        /** @var list<array{level:mixed,message:string,context:array<array-key,mixed>}> */
        public array $records = [];

        /**
         * @throws \RuntimeException
         */
        #[\Override]
        public function log($level, string|Stringable $message, array $context = []): void
        {
            if ($this->fail) {
                throw new RuntimeException('secondary reporting failed');
            }

            $this->records[] = [
                'level' => $level,
                'message' => (string) $message,
                'context' => $context,
            ];
        }
    };
    $container = browserSessionContainer();
    $manager = new SessionManager(
        $config,
        static fn(): SessionStoreInterface => $store,
        static fn(): LockProviderInterface => $locks,
        $container,
    );
    $middleware = new SessionMiddleware($manager, $config, new ExceptionReporter($logger));

    expect(fn(): mixed => browserSessionWithinScope(
        $container,
        static fn(): Response => $middleware(
            Request::fake(uri: 'https://example.test/failure')
                ->withCookieParams(['infbyte_session' => $id]),
            static function (Request $request): never {
                BrowserSession::fromRequest($request)->get('value');

                throw new RuntimeException('primary application failed');
            },
        ),
    ))->toThrow(RuntimeException::class, 'primary application failed');

    \PHPUnit\Framework\Assert::assertIsArray(($logger->records[0]['context']['exception'] ?? null));
    expect($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['level'])->toBe('warning')
        ->and($logger->records[0]['context']['phase'] ?? null)->toBe('browser_session_cleanup')
        ->and($logger->records[0]['context']['exception']['class'] ?? null)->toBe(RuntimeException::class)
        ->and(json_encode($logger->records, JSON_THROW_ON_ERROR))
        ->not->toContain('cleanup-secret')
        ->not->toContain('primary application failed');

    expect($locks->releases)->toBe(1);
    $logger->fail = true;
    $primary = new RuntimeException('primary failure must win');
    $caught = null;

    try {
        browserSessionWithinScope(
            $container,
            static fn(): Response => $middleware(
                Request::fake(uri: 'https://example.test/reporter-failure')
                    ->withCookieParams(['infbyte_session' => $id]),
                static function (Request $request) use ($primary): never {
                    BrowserSession::fromRequest($request)->get('value');

                    throw $primary;
                },
            ),
        );
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    expect($caught)->toBe($primary)
        ->and($locks->releases)->toBe(2)
        ->and($logger->records)->toHaveCount(1);
    expect(fn(): mixed => browserSessionWithinScope($container, static fn(): BrowserSession => $manager->current()))
        ->toThrow(LogicException::class, 'No browser session is active');
});

it('releases CacheLayer session locks when request handling fails', function (): void {
    $config = SessionConfig::fromRepository(new ConfigRepository([
        'session' => ['driver' => 'array', 'lock' => ['enabled' => true]],
    ]), sys_get_temp_dir() . '/foundation-browser-sessions');
    $store = new ArraySessionStore();
    $id = str_repeat('f', 64);
    $store->save($id, new \Infocyph\Foundation\Session\SessionPayload(['value' => 1], [], time() + 60));
    $locks = new class implements LockProviderInterface {
        public int $acquired = 0;

        public bool $failRelease = false;

        public bool $owned = true;

        public int $released = 0;

        #[\Override]
        public function acquire(string $key, float $waitSeconds, float $leaseSeconds = 30.0): LockHandle
        {
            unset($waitSeconds);
            ++$this->acquired;

            return new LockHandle($key, 'token', leaseSeconds: $leaseSeconds);
        }

        #[\Override]
        public function refresh(?LockHandle $handle, float $leaseSeconds): bool
        {
            return $this->owned && $handle !== null && $leaseSeconds > 0;
        }

        /**
         * @throws \RuntimeException
         */
        #[\Override]
        public function release(?LockHandle $handle): void
        {
            if ($handle !== null) {
                ++$this->released;
                if ($this->failRelease) {
                    throw new RuntimeException('lock release failed');
                }
            }
        }
    };
    $container = browserSessionContainer();
    $manager = new SessionManager(
        $config,
        static fn(): SessionStoreInterface => $store,
        static fn(): LockProviderInterface => $locks,
        $container,
    );
    $middleware = new SessionMiddleware($manager, $config);
    $run = static function (Request $request, callable $next) use ($container, $middleware): Response {
        $response = browserSessionWithinScope(
            $container,
            static fn(): Response => $middleware($request, $next),
        );
        if (!$response instanceof Response) {
            throw new LogicException('Session request scope must return a response.');
        }

        return $response;
    };

    expect(fn() => $run(
        Request::fake(headers: ['Host' => 'example.test'], uri: 'https://example.test/fail')
            ->withCookieParams(['infbyte_session' => $id]),
        static function (Request $request): never {
            BrowserSession::fromRequest($request)->get('value');

            throw new RuntimeException('handler failed');
        },
    ))->toThrow(RuntimeException::class, 'handler failed')
        ->and($locks->acquired)->toBe(1)
        ->and($locks->released)->toBe(1);
    expect(fn(): mixed => browserSessionWithinScope($container, static fn(): BrowserSession => $manager->current()))
        ->toThrow(LogicException::class);

    $locks->owned = false;
    expect(fn() => $run(
        Request::fake(headers: ['Host' => 'example.test'], uri: 'https://example.test/lost-lock')
            ->withCookieParams(['infbyte_session' => $id]),
        static function (Request $request): Response {
            BrowserSession::fromRequest($request)->put('value', 2);

            return Response::json(['ok' => true]);
        },
    ))->toThrow(RuntimeException::class, 'lock lease was lost')
        ->and($locks->acquired)->toBe(2)
        ->and($locks->released)->toBe(2);

    $locks->failRelease = true;
    foreach ([true, false] as $handlerFails) {
        $locks->owned = $handlerFails;
        expect(fn() => $run(
            Request::fake(uri: 'https://example.test/failure')
                ->withCookieParams(['infbyte_session' => $id]),
            static function (Request $request) use ($handlerFails): Response {
                BrowserSession::fromRequest($request)->put('value', 3);
                if ($handlerFails) {
                    throw new RuntimeException('primary handler failed');
                }

                return Response::json(['ok' => true]);
            },
        ))->toThrow(RuntimeException::class, $handlerFails ? 'primary handler failed' : 'lock lease was lost');
        expect(fn(): mixed => browserSessionWithinScope($container, static fn(): BrowserSession => $manager->current()))
            ->toThrow(LogicException::class, 'No browser session is active');
    }

    $locks->owned = true;
    expect(fn() => $run(
        Request::fake(uri: 'https://example.test/cleanup')
            ->withCookieParams(['infbyte_session' => $id]),
        static function (Request $request): Response {
            BrowserSession::fromRequest($request)->get('value');

            return Response::json(['ok' => true]);
        },
    ))->toThrow(RuntimeException::class, 'lock release failed');

    browserSessionWithinScope($container, static function () use ($manager, $locks, $id): void {
        $session = $manager->open($id);
        $session->get('value');
        expect(fn() => $session->release())->toThrow(RuntimeException::class, 'lock release failed');
        $released = $locks->released;
        $session->release();
        expect($locks->released)->toBe($released);
    });

    $locks->failRelease = false;
    foreach (['regenerate', 'invalidate'] as $operation) {
        $locks->owned = true;
        browserSessionWithinScope($container, static function () use ($manager, $locks, $store, $id, $operation): void {
            $session = $manager->open($id);
            $session->get('value');
            $locks->owned = false;

            try {
                expect(fn(): mixed => $session->{$operation}())->toThrow(RuntimeException::class, 'lock lease was lost');
                expect($store->load($id, time())?->data['value'])->toBe(1);
            } finally {
                $session->release();
            }
        });
    }

    $locks->owned = true;
    expect(fn() => $run(
        Request::fake(headers: ['Host' => 'example.test'], uri: 'https://example.test/serialization-lock')
            ->withCookieParams(['infbyte_session' => $id]),
        static function (Request $request) use ($locks): Response {
            BrowserSession::fromRequest($request)->put('value', new class(static function () use ($locks): void {
                $locks->owned = false;
            }) implements \JsonSerializable {
                public function __construct(private Closure $loseLock) {}

                #[\Override]
                public function jsonSerialize(): int
                {
                    ($this->loseLock)();

                    return 2;
                }
            });

            return Response::json([]);
        },
    ))->toThrow(RuntimeException::class, 'lock lease was lost')
        ->and($store->load($id, time())?->data)->toBe(['value' => 1]);
});

it('isolates active sessions between concurrent fibers', function (): void {
    [, $manager, , , $container] = browserSessionStack();
    $run = static function () use ($container, $manager): bool {
        $result = browserSessionWithinScope($container, static function () use ($manager): bool {
            $session = $manager->open(null);
            $manager->enter($session);

            try {
                expect(Fiber::suspend())->toBeNull();

                return $manager->current() === $session;
            } finally {
                $manager->leave($session);
            }
        });

        return $result === true;
    };
    $first = new Fiber($run);
    $second = new Fiber($run);
    $first->start();
    $second->start();
    $first->resume();
    $second->resume();
    expect($first->getReturn())->toBeTrue()
        ->and($second->getReturn())->toBeTrue()
        ->and(fn(): mixed => browserSessionWithinScope($container, static fn(): BrowserSession => $manager->current()))
        ->toThrow(LogicException::class);
});

/**
 * @return array{Closure(Request, callable(Request):Response):Response,SessionManager,ArraySessionStore,SessionConfig,Container}
 * @throws \InvalidArgumentException
 * @throws \Infocyph\InterMix\Exceptions\ContainerException
 * @throws \ReflectionException
 */
function browserSessionStack(): array
{
    $config = SessionConfig::fromRepository(new ConfigRepository([
        'session' => ['driver' => 'array', 'cookie' => ['secure' => true]],
    ]), sys_get_temp_dir() . '/foundation-browser-sessions');
    $store = new ArraySessionStore();
    $container = browserSessionContainer();
    $manager = new SessionManager(
        $config,
        static fn(): SessionStoreInterface => $store,
        static fn(): null => null,
        $container,
    );
    $middleware = new SessionMiddleware($manager, $config);
    $run = static function (Request $request, callable $next) use ($container, $middleware): Response {
        $response = browserSessionWithinScope(
            $container,
            static fn(): Response => $middleware($request, $next),
        );
        if (!$response instanceof Response) {
            throw new LogicException('Session request scope must return a response.');
        }

        return $response;
    };

    return [$run, $manager, $store, $config, $container];
}

/**
 * @throws \Infocyph\InterMix\Exceptions\ContainerException
 * @throws \InvalidArgumentException
 * @throws \ReflectionException
 */
function browserSessionContainer(): Container
{
    $builder = ContainerBuilder::create('foundation-browser-session-test');
    $builder->factory(
        SessionExecutionState::class,
        FactoryDefinition::construct(SessionExecutionState::class),
        LifetimeEnum::Scoped,
    );

    return $builder->build();
}

/**
 * @throws \Throwable
 */
function browserSessionWithinScope(Container $container, callable $callback): mixed
{
    return $container->withinScope(RuntimeRequestContext::REQUEST_SCOPE, static fn(): mixed => $callback());
}

/**
 * @throws \InvalidArgumentException
 */
function browserSessionCookieId(Response $response): string
{
    preg_match('/(?:^|;\\s*)infbyte_session=([a-f0-9]{64})/', $response->getHeaderLine('Set-Cookie'), $matches);

    return $matches[1] ?? throw new RuntimeException('The response did not contain a session cookie.');
}

/**
 * @return array<string,mixed>
 * @throws \UnexpectedValueException
 */
function browserSessionJson(Response $response): array
{
    $decoded = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
        throw new \UnexpectedValueException('Expected a session JSON response.');
    }

    return foundationStringMap($decoded);
}

/** @param array<string,string> $files */
function browserSessionProject(array $files): string
{
    $root = sys_get_temp_dir() . '/foundation-session-' . bin2hex(random_bytes(5));
    foreach ($files as $path => $contents) {
        $target = $root . '/' . $path;
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0775, true);
        }
        file_put_contents($target, $contents);
    }

    return $root;
}

/** @throws \UnexpectedValueException */
function browserSessionRemoveDirectory(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($files as $file) {
        if (!($file instanceof \SplFileInfo)) {
            throw new \UnexpectedValueException('Unexpected directory iterator entry.');
        }

        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($directory);
}

it('does not mutate local session records with a nonpositive prune budget', function (): void {
    $store = new ArraySessionStore();
    $now = time();
    $store->save('old', new \Infocyph\Foundation\Session\SessionPayload([], [], $now - 1));

    expect($store->prune($now, 0))->toBe(0)
        ->and($store->prune($now, -1))->toBe(0)
        ->and($store->prune($now, 1))->toBe(1);
});

it('does not persist or reinitialize a browser session after a failed initial read', function (): void {
    $config = SessionConfig::fromRepository(new ConfigRepository([
        'session' => ['driver' => 'array'],
    ]), sys_get_temp_dir() . '/foundation-browser-sessions');
    $store = new class implements SessionStoreInterface {
        public int $reads = 0;
        public int $writes = 0;

        #[\Override]
        public function delete(string $id): void {}

        /** @throws RuntimeException */
        #[\Override]
        public function load(string $id, int $now): never
        {
            unset($id, $now);
            ++$this->reads;

            throw new RuntimeException('Session backend read failed.');
        }

        #[\Override]
        public function prune(int $now, int $limit = 1_000): int
        {
            unset($now, $limit);

            return 0;
        }

        #[\Override]
        public function save(string $id, \Infocyph\Foundation\Session\SessionPayload $payload): void
        {
            unset($id, $payload);
            ++$this->writes;
        }
    };
    $session = new BrowserSession(
        str_repeat('a', 64),
        static fn(): SessionStoreInterface => $store,
        static fn(): null => null,
        $config,
    );

    try {
        expect(fn(): mixed => $session->get('value'))->toThrow(RuntimeException::class, 'backend read failed')
            ->and(fn() => $session->put('value', 'replacement'))->toThrow(LogicException::class, 'initialization did not complete')
            ->and(fn() => $session->commit(time()))->toThrow(LogicException::class, 'initialization did not complete')
            ->and($store->reads)->toBe(1)
            ->and($store->writes)->toBe(0);
    } finally {
        $session->release();
    }
});

it('finalizes every owned browser session when scopes are left out of order', function (): void {
    [, $manager, , , $container] = browserSessionStack();

    browserSessionWithinScope($container, static function () use ($manager): void {
        $outer = $manager->open(null);
        $inner = $manager->open(null);
        $manager->enter($outer);
        $manager->enter($inner);
        $outer->put('outer', true);
        $inner->put('inner', true);

        expect(fn() => $manager->leave($outer))->toThrow(LogicException::class, 'left out of order')
            ->and(fn() => $outer->all())->toThrow(LogicException::class, 'finalized')
            ->and(fn() => $inner->all())->toThrow(LogicException::class, 'finalized')
            ->and(fn() => $manager->current())->toThrow(LogicException::class, 'No browser session');
    });
});

it('rejects unrepresentable session expiry before mutating persisted or flash state', function (): void {
    [, $manager, $store, , $container] = browserSessionStack();
    browserSessionWithinScope($container, static function () use ($manager, $store): void {
        $session = $manager->open(null);
        $manager->enter($session);
        try {
            $session->flash('notice', 'preserve');
            $id = $session->id();
            expect(fn() => $session->commit(PHP_INT_MAX))->toThrow(InvalidArgumentException::class, 'Invalid browser session expiry')
                ->and(fn() => $session->commit(-1))->toThrow(InvalidArgumentException::class, 'Invalid browser session expiry')
                ->and($store->load($id, time()))->toBeNull()
                ->and($session->get('notice'))->toBe('preserve');
            $session->commit(time());
            expect($store->load($id, time())?->flashKeys)->toBe(['notice']);
        } finally {
            $session->release();
            $manager->leave($session);
        }
    });
});

it('does not prune a file session while its cooperating mutation lock is held', function (): void {
    $directory = sys_get_temp_dir() . '/foundation-session-prune-lock-' . bin2hex(random_bytes(5));
    $id = str_repeat('d', 64);
    $store = new FileSessionStore($directory);
    $now = time();
    $store->save($id, new \Infocyph\Foundation\Session\SessionPayload([], [], $now - 1));
    $prefix = substr(hash('sha3-256', "foundation.session.file\0" . $id), 0, 2);
    $lock = fopen($directory . '/.session-lock-' . $prefix, 'c');
    \PHPUnit\Framework\Assert::assertIsResource($lock);

    try {
        expect(flock($lock, LOCK_EX | LOCK_NB))->toBeTrue()
            ->and($store->prune($now))->toBe(0);
        flock($lock, LOCK_UN);
        $store->save($id, new \Infocyph\Foundation\Session\SessionPayload(['renewed' => true], [], $now + 60));
        expect($store->prune($now))->toBe(0)
            ->and($store->load($id, $now)?->data)->toBe(['renewed' => true]);
    } finally {
        fclose($lock);
        browserSessionRemoveDirectory($directory);
    }
});

it('does not delete cache state based on an expired session read', function (): void {
    if (PHP_SAPI !== 'cli') {
        throw new LogicException('The PHPUnit mock requires PHP CLI.');
    }
    $now = time();
    $cache = $this->createMock(CacheInterface::class);
    $cache->method('get')->willReturn(new \Infocyph\Foundation\Session\SessionPayload([], [], $now - 1)->toArray());
    $cache->expects($this->never())->method('delete');

    expect(new CacheSessionStore($cache)->load(str_repeat('a', 64), $now))->toBeNull();
});

it('bounds file-session reads and preserves oversized records for recovery', function (): void {
    $directory = sys_get_temp_dir() . '/foundation-session-budget-' . bin2hex(random_bytes(5));
    $id = str_repeat('e', 64);
    $now = time();
    $store = new FileSessionStore($directory, 128);
    $valid = new \Infocyph\Foundation\Session\SessionPayload(['value' => 'small'], [], $now + 60);
    $large = new \Infocyph\Foundation\Session\SessionPayload(['value' => str_repeat('x', 256)], [], $now + 60);
    $path = $directory . '/' . hash('sha3-256', "foundation.session.file\0" . $id) . '.json';

    try {
        $store->save($id, $valid);
        expect(fn() => $store->save($id, $large))->toThrow(RuntimeException::class, 'Browser session file exceeds the payload limit.')
            ->and($store->load($id, $now)?->data)->toBe($valid->data);
        file_put_contents($path, $large->toJson());
        expect(fn() => $store->load($id, $now))->toThrow(RuntimeException::class, 'Browser session file exceeds the payload limit.')
            ->and($store->prune($now))->toBe(0)
            ->and(file_get_contents($path))->toBe($large->toJson());
    } finally {
        browserSessionRemoveDirectory($directory);
    }
});
