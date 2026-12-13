<?php

declare(strict_types=1);

namespace Infocyph;

use Fiber;
use Infocyph\DBLayer\Migration\MigrationRunner;
use Infocyph\Foundation\Auth\Account\Account;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerAccountStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerSessionStore;
use Infocyph\Foundation\Auth\Adapter\Uid\UidAuthIdGenerator;
use Infocyph\Foundation\Auth\Authentication\Session\AuthSession;
use Infocyph\Foundation\Auth\Authentication\Session\SessionManager;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Id\AuthIdGeneratorInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\SessionStoreInterface;
use Infocyph\Foundation\Auth\Exception\SessionException;
use Infocyph\Foundation\Auth\Support\InMemoryAccountStore;
use Infocyph\Foundation\Auth\Support\InMemorySessionStore;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Database\AuthSchema\AuthSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
use Infocyph\Foundation\Database\DatabaseConnectionResolver;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Http\Resolver\SessionPrincipalResolver;
use Infocyph\Foundation\Tests\Fixtures\OAuth21FlowFixture;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;

/**
 * @return array{SessionStoreInterface, InMemoryAccountStore|DBLayerAccountStore}
 * @throws \Infocyph\Foundation\Exception\ConfigurationException
 * @throws \LogicException
 * @throws \Psr\Container\ContainerExceptionInterface
 * @throws \Psr\Container\NotFoundExceptionInterface
 * @throws \Infocyph\DBLayer\Exceptions\MigrationException
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \Infocyph\DBLayer\Exceptions\SchemaException
 * @throws \Throwable
 */
function atomicAuthSessionOwners(string $backend): array
{
    if ($backend === 'memory') {
        $accounts = new InMemoryAccountStore();
        $accounts->save(new Account('owner', 'owner@example.test'));

        return [new InMemorySessionStore(), $accounts];
    }

    $config = new ConfigRepository(['database' => [
        'default' => 'auth-rotation',
        'connections' => ['auth-rotation' => ['driver' => 'sqlite', 'database' => ':memory:']],
    ]]);
    $factory = new DBLayerFactory(new DatabaseConnectionResolver($config), RuntimeStateContainer::execution());
    $tables = new AuthTables();
    new MigrationRunner($factory->connection(), [new AuthSchema($tables)])->run();

    $state = new RuntimeStateContainer([DBLayerFactory::class => $factory]);
    $accounts = new DBLayerAccountStore($state, $tables);
    $accounts->save(new Account('owner', 'owner@example.test'));

    return [new DBLayerSessionStore($state, $tables), $accounts];
}

it('allows only one rotation and rejects revoked changed expired and cross-account sessions', function (string $backend): void {
    [$store, $accounts] = atomicAuthSessionOwners($backend);
    $now = time();
    $original = new AuthSession('original', 'owner', null, $now, $now, $now + 300, securityEpoch: 1);
    $first = new AuthSession('first', 'owner', null, $now, $now, $now + 300, securityEpoch: 1);
    $second = new AuthSession('second', 'owner', null, $now, $now, $now + 300, securityEpoch: 1);
    $store->create($original);
    expect($store->rotate($original, $first, $now, $accounts))->toBeTrue()
        ->and($store->rotate($original, $second, $now, $accounts))->toBeFalse()
        ->and($store->find('second'))->toBeNull();

    $store->revokeAllForAccount('owner');
    expect($store->rotate($first, $second, $now, $accounts))->toBeFalse()
        ->and($store->find('second'))->toBeNull();

    $store->create($original);
    $store->touch('original', $now + 1);
    expect($store->rotate($original, $second, $now, $accounts))->toBeFalse();
    $fresh = $store->find('original');
    \PHPUnit\Framework\Assert::assertNotNull($fresh);
    expect($store->rotate($fresh, $second, $now + 301, $accounts))->toBeFalse()
        ->and($store->rotate($fresh, new AuthSession('foreign', 'other', null, $now, $now, $now + 300, securityEpoch: 1), $now, $accounts))->toBeFalse()
        ->and($store->find('original'))->not->toBeNull();
})->with(['memory', 'sqlite']);

it('does not resurrect a session revoked while manager rotation is in flight', function (string $backend): void {
    [$store, $accounts] = atomicAuthSessionOwners($backend);
    $barrier = new class ($store) implements SessionStoreInterface {
        public ?AuthSession $replacement = null;

        public function __construct(private SessionStoreInterface $store) {}

        #[\Override]
        public function accept(string $sessionId, int $now, AccountProviderInterface $accounts): ?AuthSession
        {
            return $this->store->accept($sessionId, $now, $accounts);
        }

        #[\Override]
        public function create(AuthSession $session): void
        {
            $this->store->create($session);
        }

        #[\Override]
        public function createForAccount(AuthSession $session, AccountProviderInterface $accounts): bool
        {
            return $this->store->createForAccount($session, $accounts);
        }

        #[\Override]
        public function find(string $sessionId): ?AuthSession
        {
            return $this->store->find($sessionId);
        }

        #[\Override]
        public function revoke(string $sessionId): void
        {
            $this->store->revoke($sessionId);
        }

        #[\Override]
        public function revokeAllForAccount(string $accountId, ?string $exceptSessionId = null): void
        {
            $this->store->revokeAllForAccount($accountId, $exceptSessionId);
        }

        #[\Override]
        public function rotate(AuthSession $current, AuthSession $replacement, int $now, AccountProviderInterface $accounts): bool
        {
            $this->replacement = $replacement;
            expect(Fiber::suspend())->toBeNull();

            return $this->store->rotate($current, $replacement, $now, $accounts);
        }

        #[\Override]
        public function touch(string $sessionId, int $lastSeenAt): ?AuthSession
        {
            return $this->store->touch($sessionId, $lastSeenAt);
        }
    };
    $now = time();
    $store->create(new AuthSession('race', 'owner', null, $now, $now, $now + 300, securityEpoch: 1));
    $app = Foundation::web(['app' => ['base_path' => sys_get_temp_dir()], 'router' => ['files' => []]]);
    $app->container()->withinScope('webrick.request', static function () use ($app, $store, $barrier, $accounts): void {
        $manager = new SessionManager($barrier, $app->make(AuthIdGeneratorInterface::class), $accounts);
        $rotation = new Fiber(static fn(): AuthSession => $manager->rotate('race'));
        $rotation->start();
        $store->revokeAllForAccount('owner');
        expect(fn(): mixed => $rotation->resume())->toThrow(SessionException::class, 'revoked during rotation')
            ->and($store->find('race'))->toBeNull()
            ->and($barrier->replacement)->not->toBeNull()
            ->and($store->find($barrier->replacement->id ?? 'missing'))->toBeNull();
    });
})->with(['memory', 'sqlite']);

it('preserves the original persisted session when replacement insertion fails', function (): void {
    [$store, $accounts] = atomicAuthSessionOwners('sqlite');
    $now = time();
    $original = new AuthSession('original', 'owner', null, $now, $now, $now + 300, securityEpoch: 1);
    $occupied = new AuthSession('occupied', 'other', null, $now, $now, $now + 300, securityEpoch: 1);
    $store->create($original);
    $store->create($occupied);
    expect(fn() => $store->rotate($original, new AuthSession('occupied', 'owner', null, $now, $now, $now + 300, securityEpoch: 1), $now, $accounts))
        ->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class)
        ->and($store->find('original'))->toEqual($original)
        ->and($store->find('occupied'))->toEqual($occupied);
});

it('preserves OIDC authentication evidence through rotation and native session principal resolution', function (): void {
    $now = 1_700_000_000;
    $fixture = new OAuth21FlowFixture(now: $now);
    $store = new InMemorySessionStore();
    $accounts = new InMemoryAccountStore();
    $accounts->save(new Account('account-1', 'account-1@example.test'));
    $authenticatedAt = $now - 3_600;
    $stored = new AuthSession(
        'verified-session',
        'account-1',
        'device-1',
        $now - 5_000,
        $now - 5_000,
        $now + 5_000,
        recentAuthAt: $authenticatedAt,
        securityEpoch: 1,
    );
    $store->create($stored);
    $config = new ConfigRepository();
    $services = new RuntimeStateContainer([
        SessionStoreInterface::class => $store,
        AccountProviderInterface::class => $accounts,
        ClockInterface::class => $fixture->clock,
    ]);
    $resolver = new SessionPrincipalResolver($config, $services);
    $manager = new SessionManager($store, new UidAuthIdGenerator($config), $accounts, clock: $fixture->clock);

    try {
        $original = $resolver->resolve(\Infocyph\Webrick\Request\Request::fake(
            headers: ['Host' => 'issuer.example.test', 'X-Session-Id' => $stored->id],
            uri: 'https://issuer.example.test/profile',
        ));
        expect($original?->metadata()['auth_time'] ?? null)->toBe($authenticatedAt);

        $rotated = $manager->rotate($stored->id);
        expect($rotated->recentAuthAt)->toBe($authenticatedAt)
            ->and($rotated->createdAt)->toBe($now)
            ->and($store->find($stored->id))->toBeNull();
        $current = $resolver->resolve(\Infocyph\Webrick\Request\Request::fake(
            headers: ['Host' => 'issuer.example.test', 'X-Session-Id' => $rotated->id],
            uri: 'https://issuer.example.test/profile',
        ));
        expect($current?->metadata()['auth_time'] ?? null)->toBe($authenticatedAt)
            ->and($current?->metadata()['auth_via'] ?? null)->toBe('session')
            ->and($current?->metadata()['session_id'] ?? null)->toBe($rotated->id);

        $store->create(new AuthSession('unknown-auth', 'account-1', null, $now - 100, $now - 100, $now + 5_000, securityEpoch: 1));
        $unknown = $manager->rotate('unknown-auth');
        expect($unknown->recentAuthAt)->toBeNull();
        $unverified = $resolver->resolve(\Infocyph\Webrick\Request\Request::fake(
            headers: ['Host' => 'issuer.example.test', 'X-Session-Id' => $unknown->id],
            uri: 'https://issuer.example.test/profile',
        ));
        expect($unverified?->metadata()['auth_time'] ?? null)->toBeNull();
    } finally {
        $fixture->close();
    }
});

it('preserves the selected string session identity during account-wide revocation', function (string $backend): void {
    [$store] = atomicAuthSessionOwners($backend);
    $now = time();
    $selected = new AuthSession('1', 'owner', null, $now, $now, $now + 300, securityEpoch: 1);
    $other = new AuthSession('01', 'owner', null, $now, $now, $now + 300, securityEpoch: 1);
    $foreign = new AuthSession('2', 'other', null, $now, $now, $now + 300, securityEpoch: 1);

    foreach ([$selected, $other, $foreign] as $session) {
        $store->create($session);
    }

    $store->revokeAllForAccount('owner', '1');
    expect($store->find('1'))->toEqual($selected)
        ->and($store->find('01'))->toBeNull()
        ->and($store->find('2'))->toEqual($foreign);

    $store->revokeAllForAccount('owner');
    expect($store->find('1'))->toBeNull()
        ->and($store->find('2'))->toEqual($foreign);
})->with(['memory', 'sqlite']);

it('returns only authoritative live sessions and preserves monotonic activity', function (string $backend): void {
    [$store] = atomicAuthSessionOwners($backend);
    $now = time();
    $session = new AuthSession('activity', 'owner', null, $now, $now, $now + 300, securityEpoch: 1);
    $store->create($session);

    expect($store->touch('ACTIVITY', $now + 1))->toBeNull()
        ->and($store->touch('activity', $now + 2)?->lastSeenAt)->toBe($now + 2)
        ->and($store->touch('activity', $now + 1)?->lastSeenAt)->toBe($now + 2)
        ->and($store->touch('activity', $now + 300))->toBeNull()
        ->and($store->find('activity')?->lastSeenAt)->toBe($now + 2);
    $store->revoke('activity');
    expect($store->touch('activity', $now + 3))->toBeNull()
        ->and($store->find('activity'))->toBeNull();
})->with(['memory', 'sqlite']);

it('accepts sessions only against the authoritative epoch without touching rejected rows', function (): void {
    $config = new ConfigRepository(['database' => [
        'default' => 'auth-epoch',
        'connections' => ['auth-epoch' => ['driver' => 'sqlite', 'database' => ':memory:']],
    ]]);
    $factory = new DBLayerFactory(new DatabaseConnectionResolver($config), RuntimeStateContainer::execution());
    $tables = new AuthTables();
    new MigrationRunner($factory->connection(), [new AuthSchema($tables)])->run();
    $state = new RuntimeStateContainer([DBLayerFactory::class => $factory]);
    $accounts = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerAccountStore($state, $tables);
    $store = new DBLayerSessionStore($state, $tables);
    $accounts->save(new \Infocyph\Foundation\Auth\Account\Account('owner', 'owner@example.test', passwordHash: 'original'));
    $now = time();
    $store->create(new AuthSession('bound', 'owner', null, $now, $now, $now + 300, securityEpoch: 1));
    $store->create(new AuthSession('unbound', 'owner', null, $now, $now, $now + 300));
    expect($store->accept('bound', $now + 1, $accounts)?->lastSeenAt)->toBe($now + 1)
        ->and($store->accept('unbound', $now + 1, $accounts))->toBeNull();
    $accounts->updatePasswordHash('owner', 'reset');
    expect($store->accept('bound', $now + 2, $accounts))->toBeNull()
        ->and($store->find('bound')?->lastSeenAt)->toBe($now + 1);
    $store->create(new AuthSession('fresh', 'owner', null, $now, $now, $now + 300, securityEpoch: 2));
    expect($store->accept('fresh', $now + 3, $accounts)?->securityEpoch)->toBe(2);
    $accounts->updateStatus('owner', \Infocyph\Foundation\Auth\Account\AccountStatus::DISABLED);
    $accounts->updateStatus('owner', \Infocyph\Foundation\Auth\Account\AccountStatus::ACTIVE);
    expect($store->accept('fresh', $now + 4, $accounts))->toBeNull()
        ->and($store->find('fresh')?->lastSeenAt)->toBe($now + 3);
});

it('creates sessions only against a current eligible account and preserves existing sessions', function (string $backend): void {
    $config = new ConfigRepository(['database' => [
        'default' => 'auth-create-epoch',
        'connections' => ['auth-create-epoch' => ['driver' => 'sqlite', 'database' => ':memory:']],
    ]]);
    $factory = new DBLayerFactory(new DatabaseConnectionResolver($config), RuntimeStateContainer::execution());
    $tables = new AuthTables();
    if ($backend === 'sqlite') {
        new MigrationRunner($factory->connection(), [new AuthSchema($tables)])->run();
    }
    $state = new RuntimeStateContainer([DBLayerFactory::class => $factory]);
    $accounts = $backend === 'memory'
        ? new \Infocyph\Foundation\Auth\Support\InMemoryAccountStore()
        : new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerAccountStore($state, $tables);
    $store = $backend === 'memory' ? new InMemorySessionStore() : new DBLayerSessionStore($state, $tables);
    $accounts->save(new \Infocyph\Foundation\Auth\Account\Account('owner', 'owner@example.test', passwordHash: 'original'));
    $now = time();
    $stale = new AuthSession('stale', 'owner', null, $now, $now, $now + 300, securityEpoch: 1);
    $accounts->updatePasswordHash('owner', 'reset');

    expect($store->createForAccount($stale, $accounts))->toBeFalse()
        ->and($store->find('stale'))->toBeNull();
    $fresh = new AuthSession('fresh', 'owner', null, $now, $now, $now + 300, securityEpoch: 2);
    expect($store->createForAccount($fresh, $accounts))->toBeTrue()
        ->and($store->find('fresh'))->toEqual($fresh);
    $accounts->updateStatus('owner', \Infocyph\Foundation\Auth\Account\AccountStatus::DISABLED);
    $replacement = new AuthSession('rotated', 'owner', null, $now, $now, $now + 300, securityEpoch: 2);
    expect($store->rotate($fresh, $replacement, $now, $accounts))->toBeFalse()
        ->and($store->find('rotated'))->toBeNull()
        ->and($store->find('fresh'))->toEqual($fresh);
    $disabled = new AuthSession('disabled', 'owner', null, $now, $now, $now + 300, securityEpoch: 3);
    expect($store->createForAccount($disabled, $accounts))->toBeFalse()
        ->and($store->find('disabled'))->toBeNull()
        ->and($store->find('fresh'))->toEqual($fresh);
})->with(['memory', 'sqlite']);

it('rejects future negative and expired recent-authentication evidence without arithmetic overflow', function (): void {
    $clock = new \Infocyph\Foundation\Testing\FrozenClock(100);
    [$store, $accounts] = atomicAuthSessionOwners('memory');
    $manager = new SessionManager($store, new UidAuthIdGenerator(new ConfigRepository()), $accounts, clock: $clock);
    $session = static fn(?int $authenticatedAt, int $expiresAt = 200): AuthSession => new AuthSession(
        'recent', 'owner', null, 50, 50, $expiresAt, recentAuthAt: $authenticatedAt, securityEpoch: 1,
    );

    expect($manager->isRecentlyAuthenticated($session(90), 10))->toBeTrue()
        ->and($manager->isRecentlyAuthenticated($session(89), 10))->toBeFalse()
        ->and($manager->isRecentlyAuthenticated($session(101), 10))->toBeFalse()
        ->and($manager->isRecentlyAuthenticated($session(-1), PHP_INT_MAX))->toBeFalse()
        ->and($manager->isRecentlyAuthenticated($session(100), -1))->toBeFalse()
        ->and($manager->isRecentlyAuthenticated($session(100, 100), 10))->toBeFalse()
        ->and($manager->isRecentlyAuthenticated($session(null), 10))->toBeFalse();
});

it('maintains exact in-memory account identifier ownership across replacement and collision', function (): void {
    $accounts = new InMemoryAccountStore();
    $accounts->save(new Account('1', 'owner'));
    $accounts->save(new Account('01', 'other'));
    expect($accounts->findByIdentifier('owner')?->id())->toBe('1')
        ->and(fn() => $accounts->save(new Account('01', 'owner')))->toThrow(\RuntimeException::class, 'different exact identity')
        ->and($accounts->findByIdentifier('other')?->id())->toBe('01')
        ->and($accounts->createIfAbsent(new Account('new', 'owner')))->toBeFalse();

    $accounts->save(new Account('1', 'renamed'));
    expect($accounts->findByIdentifier('owner'))->toBeNull()
        ->and($accounts->findByIdentifier('renamed')?->securityEpoch())->toBe(2)
        ->and($accounts->createIfAbsent(new Account('new', 'owner')))->toBeTrue()
        ->and($accounts->findByIdentifier('owner')?->id())->toBe('new');
});

it('rejects noncanonical persisted account and session security epochs', function (): void {
    $config = new ConfigRepository(['database' => [
        'default' => 'auth-invalid-epoch',
        'connections' => ['auth-invalid-epoch' => ['driver' => 'sqlite', 'database' => ':memory:']],
    ]]);
    $factory = new DBLayerFactory(new DatabaseConnectionResolver($config), RuntimeStateContainer::execution());
    $connection = $factory->connection();
    $tables = new AuthTables();
    new MigrationRunner($connection, [new AuthSchema($tables)])->run();
    $state = new RuntimeStateContainer([DBLayerFactory::class => $factory]);
    $accounts = new DBLayerAccountStore($state, $tables);
    $sessions = new DBLayerSessionStore($state, $tables);
    $accounts->save(new Account('owner', 'owner@example.test'));
    $now = time();
    $sessions->create(new AuthSession('bound', 'owner', null, $now, $now, $now + 300, securityEpoch: 1));

    $connection->table($tables->accounts())->where('id', '=', 'owner')->update(['security_epoch' => '1.5']);
    expect($accounts->findById('owner')?->securityEpoch())->toBe(0)
        ->and($sessions->accept('bound', $now, $accounts))->toBeNull();

    $resets = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerPasswordResetStore($state, $tables, new \Infocyph\Foundation\Testing\FrozenClock($now));
    $request = new \Infocyph\Foundation\Auth\Authentication\PasswordReset\PasswordResetRequest(
        'reset', 'owner', $now, $now + 300, context: ['security_epoch' => 1],
    );
    $resets->save($request);
    expect($resets->consumeAtEpoch($request, 1, 'new-hash', $accounts))->toBeFalse()
        ->and($resets->wasConsumed('reset'))->toBeFalse();

    $connection->table($tables->accounts())->where('id', '=', 'owner')->update(['security_epoch' => 1]);
    $connection->table($tables->sessions())->where('id', '=', 'bound')->update(['security_epoch' => '1.5']);
    expect($sessions->find('bound')?->securityEpoch)->toBe(0)
        ->and($sessions->accept('bound', $now, $accounts))->toBeNull();
});

it('rejects password changes after account eligibility or credential epoch changes', function (string $backend): void {
    [, $accounts] = atomicAuthSessionOwners($backend);
    $accounts->updatePasswordHash('owner', 'original');
    $accounts->updateStatus('owner', \Infocyph\Foundation\Auth\Account\AccountStatus::DISABLED);
    expect($accounts->compareAndSwapPasswordHash('owner', 'original', 'changed', 3))->toBeFalse();
    $accounts->updateStatus('owner', \Infocyph\Foundation\Auth\Account\AccountStatus::ACTIVE);
    expect($accounts->compareAndSwapPasswordHash('owner', 'original', 'changed', 2))->toBeFalse()
        ->and($accounts->compareAndSwapPasswordHash('owner', 'original', 'changed', 4))->toBeTrue()
        ->and($accounts->findById('owner')?->securityEpoch())->toBe(5);
    $accounts->updateStatus('owner', \Infocyph\Foundation\Auth\Account\AccountStatus::PASSWORD_CHANGE_REQUIRED);
    expect($accounts->compareAndSwapPasswordHash('owner', 'changed', 'new', 6))->toBeTrue();
})->with(['memory', 'sqlite']);

it('rejects malformed persisted remember and refresh token epochs at authoritative acceptance', function (): void {
    $config = new ConfigRepository(['database' => [
        'default' => 'auth-token-invalid-epoch',
        'connections' => ['auth-token-invalid-epoch' => ['driver' => 'sqlite', 'database' => ':memory:']],
    ]]);
    $factory = new DBLayerFactory(new DatabaseConnectionResolver($config), RuntimeStateContainer::execution());
    $connection = $factory->connection();
    $tables = new AuthTables();
    new MigrationRunner($connection, [new AuthSchema($tables)])->run();
    $state = new RuntimeStateContainer([DBLayerFactory::class => $factory]);
    $accounts = new DBLayerAccountStore($state, $tables);
    $accounts->save(new Account('owner', 'owner@example.test'));
    $now = time();
    $clock = new \Infocyph\Foundation\Testing\FrozenClock($now);
    $refresh = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerRefreshTokenStore($state, $tables, $clock);
    $remember = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerRememberTokenStore($state, $tables, $clock);
    $refreshRecord = new \Infocyph\Foundation\Auth\Authentication\TokenAuth\RefreshTokenRecord(
        'token-hash', null, null, 'refresh', 'owner', 'refresh-family', $now, $now + 300, securityEpoch: 1,
    );
    $rememberRecord = new \Infocyph\Foundation\Auth\Authentication\RememberMe\RememberTokenRecord(
        'device', 'selector', 'verifier-hash', 'remember', 'owner', 'remember-family', $now, $now + 300, securityEpoch: 1,
    );
    expect($refresh->saveForAccount($refreshRecord, $accounts))->toBeTrue()
        ->and($remember->saveForAccount($rememberRecord, $accounts))->toBeTrue()
        ->and($refresh->accept($refreshRecord, $accounts))->toBeTrue()
        ->and($remember->markUsed($rememberRecord, $now + 1, $accounts)?->lastUsedAt)->toBe($now + 1);

    $connection->table($tables->refreshTokens())->where('id', '=', 'refresh')->update(['security_epoch' => '1.5']);
    $connection->table($tables->rememberTokens())->where('id', '=', 'remember')->update(['security_epoch' => '1.5']);
    expect($refresh->find('refresh')?->securityEpoch)->toBe(0)
        ->and($remember->find('remember')?->securityEpoch)->toBe(0)
        ->and($refresh->accept($refreshRecord, $accounts))->toBeFalse()
        ->and($remember->markUsed($rememberRecord, $now + 2, $accounts))->toBeNull()
        ->and($remember->find('remember')?->lastUsedAt)->toBe($now + 1);
});

it('rejects malformed persisted MFA revision without replacing or removing the factor', function (): void {
    $config = new ConfigRepository(['database' => [
        'default' => 'auth-mfa-invalid-revision',
        'connections' => ['auth-mfa-invalid-revision' => ['driver' => 'sqlite', 'database' => ':memory:']],
    ]]);
    $factory = new DBLayerFactory(new DatabaseConnectionResolver($config), RuntimeStateContainer::execution());
    $connection = $factory->connection();
    $tables = new AuthTables();
    new MigrationRunner($connection, [new AuthSchema($tables)])->run();
    $state = new RuntimeStateContainer([DBLayerFactory::class => $factory]);
    $store = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerMfaFactorStore($state, $tables);
    $factor = new \Infocyph\Foundation\Auth\Mfa\MfaFactor('factor', 'owner', 'totp', 'Primary', false, 100);
    expect($store->compareAndSwap(null, $factor))->toBeTrue();
    $connection->table($tables->mfaFactors())->where('id', '=', 'factor')->update(['revision' => '0.5']);

    expect(fn() => $store->findFactor('owner', 'factor'))->toThrow(\RuntimeException::class, 'revision or creation time')
        ->and($store->compareAndSwap($factor, $factor->activated()))->toBeFalse()
        ->and($store->remove($factor))->toBeFalse();

    $connection->table($tables->mfaFactors())->where('id', '=', 'factor')->update(['revision' => 0]);
    expect($store->findFactor('owner', 'factor'))->toEqual($factor)
        ->and($store->compareAndSwap($factor, $factor->activated()))->toBeTrue();
});

it('retains exact indexed passkey identity ownership after revocation', function (): void {
    $store = new \Infocyph\Foundation\Auth\Support\InMemoryPasskeyCredentialStore();
    $first = new \Infocyph\Foundation\Auth\Passkey\PasskeyCredential('internal', 'owner', '123', null, 'key', 0, [], 100);
    $second = new \Infocyph\Foundation\Auth\Passkey\PasskeyCredential('other', 'owner', '0123', null, 'key', 0, [], 100);
    $duplicate = new \Infocyph\Foundation\Auth\Passkey\PasskeyCredential('duplicate', 'other', '123', null, 'key', 0, [], 100);
    expect($store->compareAndSwap(null, $first))->toBeTrue();
    $store->save($second);
    expect($store->findByCredentialId('123'))->toBe($first)
        ->and($store->findByCredentialId('0123'))->toBe($second)
        ->and($store->compareAndSwap(null, $duplicate))->toBeFalse();
    $store->revoke('123');
    expect($store->findByCredentialId('123'))->toBeNull()
        ->and($store->compareAndSwap(null, $duplicate))->toBeFalse()
        ->and(fn() => $store->save($duplicate))->toThrow(\LogicException::class)
        ->and($store->findByCredentialId('0123'))->toBe($second);
});

it('rejects malformed passkey numeric state instead of coercing persisted credentials', function (): void {
    $config = new ConfigRepository(['database' => [
        'default' => 'auth-passkey-invalid-state',
        'connections' => ['auth-passkey-invalid-state' => ['driver' => 'sqlite', 'database' => ':memory:']],
    ]]);
    $factory = new DBLayerFactory(new DatabaseConnectionResolver($config), RuntimeStateContainer::execution());
    $connection = $factory->connection();
    $tables = new AuthTables();
    new MigrationRunner($connection, [new AuthSchema($tables)])->run();
    $state = new RuntimeStateContainer([DBLayerFactory::class => $factory]);
    $store = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerPasskeyCredentialStore(
        $state, $tables, new \Infocyph\Foundation\Testing\FrozenClock(200),
    );
    $credential = new \Infocyph\Foundation\Auth\Passkey\PasskeyCredential('internal', 'owner', 'opaque', null, 'key', 0, [], 100);
    expect($store->compareAndSwap(null, $credential))->toBeTrue();
    $connection->table($tables->passkeyCredentials())->where('id', '=', 'internal')->update(['sign_count' => '0.5']);
    expect(fn() => $store->findByCredentialId('opaque'))->toThrow(\RuntimeException::class, 'sign_count is malformed');
    $connection->table($tables->passkeyCredentials())->where('id', '=', 'internal')->update(['sign_count' => 0, 'revision' => '0.5']);
    expect(fn() => $store->findByCredentialId('opaque'))->toThrow(\RuntimeException::class, 'revision is malformed')
        ->and($store->compareAndSwap($credential, $credential->used(1, 200)))->toBeFalse()
        ->and(fn() => $store->revoke('opaque'))->toThrow(\RuntimeException::class, 'revision is malformed');
    $connection->table($tables->passkeyCredentials())->where('id', '=', 'internal')->update(['revision' => 0]);
    expect($store->compareAndSwap($credential, $credential->used(1, 200)))->toBeTrue();
});

it('does not expose session credentials in rotation failures', function (): void {
    [$store, $accounts] = atomicAuthSessionOwners('memory');
    $clock = new \Infocyph\Foundation\Testing\FrozenClock(100);
    $manager = new SessionManager($store, new UidAuthIdGenerator(new ConfigRepository()), $accounts, clock: $clock);
    $secret = 'session-credential-sentinel';
    expect(fn() => $manager->rotate($secret))->toThrow(SessionException::class, 'Session was not found.');
    $store->create(new AuthSession($secret, 'owner', null, 50, 50, 100, securityEpoch: 1));
    expect(fn() => $manager->rotate($secret))->toThrow(SessionException::class, 'Session has expired.');
});
