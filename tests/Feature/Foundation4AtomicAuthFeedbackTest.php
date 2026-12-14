<?php

declare(strict_types=1);

namespace Infocyph;

use LogicException;
use RuntimeException;
use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Migration\MigrationRunner;
use Infocyph\Epicrypt\Security\RememberToken as EpicryptRememberToken;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerPasswordResetStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerRefreshTokenStore;
use Infocyph\Foundation\Auth\Authentication\EmailVerification\EmailVerificationRequest;
use Infocyph\Foundation\Auth\Authentication\PasswordReset\PasswordResetRequest;
use Infocyph\Foundation\Auth\Authentication\RememberMe\RememberTokenStatus;
use Infocyph\Foundation\Auth\Authentication\TokenAuth\RefreshTokenRecord;
use Infocyph\Foundation\Auth\AuthServices;
use Infocyph\Foundation\Auth\Contract\Storage\RefreshTokenStoreInterface;
use Infocyph\Foundation\Auth\Internal\AuthSecretResolver;
use Infocyph\Foundation\Auth\Support\InMemoryEmailVerificationStore;
use Infocyph\Foundation\Auth\Support\InMemoryPasswordResetStore;
use Infocyph\Foundation\Auth\Support\SystemClock;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Database\AuthSchema\AuthSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
use Infocyph\Foundation\Database\DatabaseConnectionResolver;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;

it('atomically consumes a password reset once and restores it when account mutation fails', function (): void {
    $store = new InMemoryPasswordResetStore();
    $now = time();
    $store->save(new PasswordResetRequest('reset', 'account', $now, $now + 300));
    $count = 0;

    expect($store->consumeAndApply('reset', static function () use (&$count): void {
        $count++;
    }))->toBeTrue()
        ->and($store->consumeAndApply('reset', static function (): void {}))->toBeFalse()
        ->and($count)->toBe(1);
    expect(fn() => $store->save(new PasswordResetRequest('reset', 'account', $now, $now + 300)))->toThrow(\LogicException::class)
        ->and($store->wasConsumed('reset'))->toBeTrue();

    $store->save(new PasswordResetRequest('retry', 'account', $now, $now + 300));
    expect(fn() => $store->consumeAndApply('retry', static function (): void {
        throw new RuntimeException('account persistence failed');
    }))->toThrow(RuntimeException::class, 'account persistence failed')
        ->and($store->wasConsumed('retry'))->toBeFalse()
        ->and($store->consumeAndApply('retry', static function (): void {}))->toBeTrue();
});

it('prevents duplicate email verification consumption and rolls back failed mutation', function (): void {
    $store = new InMemoryEmailVerificationStore();
    $now = time();
    $store->save(new EmailVerificationRequest('email', 'account', 'a@example.test', $now, $now + 300));

    expect(fn() => $store->consumeAndApply('email', static function (): void {
        throw new RuntimeException('account update failed');
    }))->toThrow(RuntimeException::class)
        ->and($store->find('email')?->isConsumed())->toBeFalse()
        ->and($store->consumeAndApply('email', static function (): void {}))->toBeTrue()
        ->and($store->consumeAndApply('email', static function (): void {}))->toBeFalse();
    expect(fn() => $store->save(new EmailVerificationRequest('email', 'account', 'a@example.test', $now, $now + 300)))->toThrow(\LogicException::class)
        ->and($store->find('email')?->isConsumed())->toBeTrue();
});

it('rejects application refresh replay after an atomic rotation', function (): void {
    $app = Foundation::web(['app' => ['base_path' => sys_get_temp_dir()], 'router' => ['files' => []]]);
    $app->container()->withinScope('webrick.request', static function () use ($app): void {
        $services = $app->make(AuthServices::class);
        $account = $services->accounts()->create('refresh@example.test')->account;
        \PHPUnit\Framework\Assert::assertNotNull($account);
        $tokens = $services->tokens();
        $issued = $tokens->issueRefreshToken($account);
        $old = $issued->refreshToken;
        if ($old === null) {
            throw new LogicException('Expected a newly issued refresh token.');
        }

        expect($old->tokenHash)->toBe(hash('sha3-256', $issued->token ?? ''))
            ->and($tokens->verifyRefreshToken($issued->token ?? '')->successful())->toBeTrue();
        $first = $tokens->rotateRefreshToken($old);
        expect($first->successful())->toBeTrue()
            ->and($tokens->verifyRefreshToken($issued->token ?? '')->failed())->toBeTrue()
            ->and($tokens->verifyRefreshToken($first->token ?? '')->successful())->toBeTrue();
        $stored = $app->make(RefreshTokenStoreInterface::class)->find($old->id);
        expect($stored?->rotatedAt)->not->toBeNull()
            ->and($tokens->rotateRefreshToken($old)->failed())->toBeTrue()
            ->and($tokens->rotateRefreshToken($stored ?? $old)->failed())->toBeTrue()
            ->and($tokens->verifyRefreshToken($first->token ?? '')->failed())->toBeTrue();
    });
});

it('invalidates a rotated remember-me credential and denies replay', function (): void {
    $app = Foundation::web(['app' => ['base_path' => sys_get_temp_dir()], 'router' => ['files' => []]]);
    $app->container()->withinScope('webrick.request', static function () use ($app): void {
        $services = $app->make(AuthServices::class);
        $account = $services->accounts()->create('remember@example.test')->account;
        \PHPUnit\Framework\Assert::assertNotNull($account);
        $remember = $services->rememberMe();
        $issued = $remember->issue($account, 'device');
        $old = $issued->record;
        if ($old === null || $issued->token === null) {
            throw new LogicException('Expected a newly issued remember-me credential and token.');
        }

        $rotated = $remember->rotate($old);
        expect($rotated->status)->toBe(RememberTokenStatus::ROTATED)
            ->and($remember->verify($issued->token->value)->status)->toBe(RememberTokenStatus::REUSED)
            ->and($remember->rotate($old)->status)->toBe(RememberTokenStatus::REUSED);
    });
});

it('delegates remember-me signatures and account-device binding to native Epicrypt', function (): void {
    $app = Foundation::web(['app' => ['base_path' => sys_get_temp_dir()], 'router' => ['files' => []]]);
    $app->container()->withinScope('webrick.request', static function () use ($app): void {
        $services = $app->make(AuthServices::class);
        $account = $services->accounts()->create('native-remember@example.test')->account;
        \PHPUnit\Framework\Assert::assertNotNull($account);
        $issued = $services->rememberMe()->issue($account, 'device-1');
        $value = $issued->token->value ?? '';
        $parts = explode('.', $value, 2);
        if (!isset($parts[1])) {
            throw new RuntimeException('Expected a signed remember-me token.');
        }
        expect($parts)->toHaveCount(2);

        $secrets = $app->make(AuthSecretResolver::class);
        $native = new EpicryptRememberToken($secrets->tokenSecret(32));

        expect($native->verify($parts[1], $account->id(), 'device-1'))->toBeTrue()
            ->and($native->verify($parts[1], 'wrong-owner', 'device-1'))->toBeFalse()
            ->and($native->verify($parts[1], $account->id(), 'wrong-device'))->toBeFalse();
    });
});

it('persists single-use reset and refresh transitions through native DBLayer transactions', function (): void {
    DB::purge();
    $configuration = new ConfigRepository([
        'database' => [
            'default' => 'auth',
            'connections' => ['auth' => ['driver' => 'sqlite', 'database' => ':memory:']],
        ],
    ]);
    $factory = new DBLayerFactory(new DatabaseConnectionResolver($configuration), RuntimeStateContainer::execution());
    $tables = new AuthTables();
    $clock = new SystemClock();
    $now = $clock->now();

    try {
        new MigrationRunner($factory->connection(), [new AuthSchema($tables)])->run();
        $resets = new DBLayerPasswordResetStore(new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([\Infocyph\Foundation\Database\DBLayerFactory::class => $factory]), $tables, $clock);
        $resets->save(new PasswordResetRequest('reset-db', 'account', $now, $now + 300));

        expect(fn() => $resets->consumeAndApply('reset-db', static function (): void {
            throw new RuntimeException('account persistence failed');
        }))->toThrow(RuntimeException::class, 'account persistence failed');

        expect($resets->wasConsumed('reset-db'))->toBeFalse()
            ->and($resets->consumeAndApply('reset-db', static function (): void {}))->toBeTrue()
            ->and($resets->consumeAndApply('reset-db', static function (): void {}))->toBeFalse()
            ->and($resets->wasConsumed('reset-db'))->toBeTrue();

        $refresh = new DBLayerRefreshTokenStore(new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([\Infocyph\Foundation\Database\DBLayerFactory::class => $factory]), $tables, $clock);
        $current = new RefreshTokenRecord(
            tokenHash: hash('sha256', 'refresh-1'),
            clientId: null,
            deviceId: null,
            id: 'refresh-db-a',
            accountId: 'account',
            familyId: 'family-db',
            issuedAt: $now,
            expiresAt: $now + 300,
            securityEpoch: 7,
        );
        $replacement = new RefreshTokenRecord(
            tokenHash: hash('sha256', 'refresh-2'),
            clientId: null,
            deviceId: null,
            id: 'refresh-db-b',
            accountId: 'account',
            familyId: 'family-db',
            issuedAt: $now,
            expiresAt: $now + 300,
            securityEpoch: 7,
        );
        $refresh->save($current);
        $wrongEpoch = new RefreshTokenRecord(
            tokenHash: $replacement->tokenHash,
            clientId: null,
            deviceId: null,
            id: $replacement->id,
            accountId: $replacement->accountId,
            familyId: $replacement->familyId,
            issuedAt: $now,
            expiresAt: $now + 300,
            securityEpoch: 8,
        );
        expect($refresh->rotateIfActive($current, $wrongEpoch))->toBeFalse()
            ->and($refresh->find($current->id)?->rotatedAt)->toBeNull()
            ->and($refresh->find($replacement->id))->toBeNull();
        expect($refresh->rotateIfActive($current, $replacement))->toBeTrue()
            ->and($refresh->rotateIfActive($current, $replacement))->toBeFalse()
            ->and($refresh->find($current->id)?->rotatedAt)->toBeInt()
            ->and($refresh->find($replacement->id)?->id)->toBe($replacement->id)
            ->and($refresh->find($current->id)?->securityEpoch)->toBe(7)
            ->and($refresh->find($replacement->id)?->securityEpoch)->toBe(7);

        $refresh->revokeFamily('family-db');
        expect($refresh->wasFamilyRevoked('family-db'))->toBeTrue()
            ->and(fn() => $refresh->save($current))->toThrow(\LogicException::class)
            ->and($refresh->find($current->id)?->isRevoked())->toBeTrue()
            ->and($refresh->find($current->id)?->securityEpoch)->toBe(7);
    } finally {
        DB::purge();
    }
});

it('rolls back token rotation instead of overwriting an existing replacement identity', function (string $kind): void {
    $config = new ConfigRepository(['database' => [
        'default' => 'collision',
        'connections' => ['collision' => ['driver' => 'sqlite', 'database' => ':memory:']],
    ]]);
    $factory = new DBLayerFactory(new DatabaseConnectionResolver($config), RuntimeStateContainer::execution());
    $tables = new AuthTables();
    new MigrationRunner($factory->connection(), [new AuthSchema($tables)])->run();
    $now = time();
    $state = new RuntimeStateContainer([DBLayerFactory::class => $factory]);
    $clock = new SystemClock();
    if ($kind === 'refresh') {
        $store = new DBLayerRefreshTokenStore($state, $tables, $clock);
        $make = static fn(string $id, string $account, string $family): RefreshTokenRecord
            => new RefreshTokenRecord(hash('sha256', $id), null, null, $id, $account, $family, $now, $now + 300);
        $current = $make('source', 'owner', 'family');
        $occupied = $make('occupied', 'other-account', 'other-family');
        $store->save($current);
        $store->save($occupied);
        $ownerId = hash('sha3-256', 'refreshTokens:family');
        $owner = $factory->connection()->table($tables->tokenFamilies())->where('id', '=', $ownerId);
        $owner->update(['account_id' => 'wrong-owner']);
        expect($store->find('source'))->toBeNull()
            ->and($store->rotateIfActive($current, $make('rejected', 'owner', 'family')))->toBeFalse();
        $owner->update(['account_id' => 'owner']);
        expect(fn() => $store->rotateIfActive($current, $make('occupied', 'owner', 'family')))
            ->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class)
            ->and($store->find('source')?->rotatedAt)->toBeNull()
            ->and($store->find('occupied'))->toEqual($occupied);
        $store->revokeFamily('family');
        expect(fn() => $store->save($current))->toThrow(\LogicException::class)
            ->and(fn() => $store->save($make('new', 'owner', 'family')))->toThrow(\LogicException::class)
            ->and($store->find('source')?->isRevoked())->toBeTrue();
    } else {
        $store = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerRememberTokenStore($state, $tables, $clock);
        $make = static fn(string $id, string $account, string $family): \Infocyph\Foundation\Auth\Authentication\RememberMe\RememberTokenRecord
            => new \Infocyph\Foundation\Auth\Authentication\RememberMe\RememberTokenRecord(
                'device',
                $id,
                hash('sha256', $id),
                $id,
                $account,
                $family,
                $now,
                $now + 300,
            );
        $current = $make('source', 'owner', 'family');
        $occupied = $make('occupied', 'other-account', 'other-family');
        $store->save($current);
        $store->save($occupied);
        $ownerId = hash('sha3-256', 'rememberTokens:family');
        $owner = $factory->connection()->table($tables->tokenFamilies())->where('id', '=', $ownerId);
        $owner->update(['account_id' => 'wrong-owner']);
        expect($store->find('source'))->toBeNull()
            ->and($store->rotateIfActive($current, $make('rejected', 'owner', 'family')))->toBeFalse();
        $owner->update(['account_id' => 'owner']);
        expect(fn() => $store->rotateIfActive($current, $make('occupied', 'owner', 'family')))
            ->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class)
            ->and($store->find('source')?->rotatedAt)->toBeNull()
            ->and($store->find('occupied'))->toEqual($occupied);
        $store->revokeFamily('family');
        expect(fn() => $store->save($current))->toThrow(\LogicException::class)
            ->and(fn() => $store->save($make('new', 'owner', 'family')))->toThrow(\LogicException::class)
            ->and($store->find('source')?->isRevoked())->toBeTrue();
    }
})->with(['refresh', 'remember']);

it('does not delete expired lockouts during reads and unlocks only exact account identities', function (): void {
    $config = new ConfigRepository(['database' => [
        'default' => 'lockout',
        'connections' => ['lockout' => ['driver' => 'sqlite', 'database' => ':memory:']],
    ]]);
    $factory = new DBLayerFactory(new DatabaseConnectionResolver($config), RuntimeStateContainer::execution());
    $tables = new AuthTables();
    $db = $factory->connection();
    new MigrationRunner($db, [new AuthSchema($tables), new \Infocyph\Foundation\Database\AuthSchema\AuthLockoutBudgetSchema($tables)])->run();
    $clock = new \Infocyph\Foundation\Testing\FrozenClock(100);
    $store = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerLockoutStore(
        new RuntimeStateContainer([DBLayerFactory::class => $factory]), $tables, $clock,
    );
    $reason = \Infocyph\Foundation\Auth\Contract\Storage\LockoutReason::TOO_MANY_LOGIN_ATTEMPTS;
    $store->lock('owner', $reason, 100);
    expect($store->isLocked('owner'))->toBeFalse()
        ->and($db->table($tables->lockouts())->where('account_id', '=', 'owner')->first())->not->toBeNull();
    $store->lock('owner', $reason, 200);
    $db->transaction(function () use ($store, $reason): void {
        expect(fn() => $store->lock('owner', $reason, 300))->toThrow(\LogicException::class, 'fresh owning transaction')
            ->and(fn() => $store->unlock('owner'))->toThrow(\LogicException::class, 'fresh owning transaction');
    });
    expect($store->lock('owner', $reason, 150)->lockedUntil)->toBe(200);
    $db->getPdo()->exec('CREATE TRIGGER ignore_lockout_update BEFORE UPDATE ON auth_lockouts BEGIN SELECT RAISE(IGNORE); END');
    $db->getPdo()->exec('CREATE TRIGGER ignore_lockout_delete BEFORE DELETE ON auth_lockouts BEGIN SELECT RAISE(IGNORE); END');
    expect(fn() => $store->lock('owner', $reason, 300))->toThrow(\RuntimeException::class, 'Atomic claim requires an eligible ordinary table')
        ->and(fn() => $store->unlock('owner'))->toThrow(\RuntimeException::class, 'not removed')
        ->and($store->isLocked('owner'))->toBeTrue();
    $db->getPdo()->exec('DROP TRIGGER ignore_lockout_update');
    $db->getPdo()->exec('DROP TRIGGER ignore_lockout_delete');
    expect($store->lock('owner', $reason, 150)->lockedUntil)->toBe(200);
    $store->unlock('OWNER');
    expect($store->isLocked('OWNER'))->toBeFalse()
        ->and($store->isLocked('owner'))->toBeTrue();
    $store->unlock('owner');
    expect($store->isLocked('owner'))->toBeFalse();
});

it('resolves role and permission joins using the configured physical table prefix', function (): void {
    $config = new ConfigRepository(['database' => [
        'default' => 'prefixed-auth',
        'connections' => ['prefixed-auth' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'tenant_']],
    ]]);
    $factory = new DBLayerFactory(new DatabaseConnectionResolver($config), RuntimeStateContainer::execution());
    $tables = new AuthTables();
    new MigrationRunner($factory->connection(), [new AuthSchema($tables)])->run();
    $state = new RuntimeStateContainer([DBLayerFactory::class => $factory]);
    $clock = new SystemClock();
    $roles = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerRoleStore($state, $tables, $clock);
    $permissions = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerPermissionStore($state, $tables, $clock);
    $roles->save(new \Infocyph\Foundation\Auth\Authorization\Role\Role('reader', 'reader'));
    $permissions->save(new \Infocyph\Foundation\Auth\Authorization\Permission\Permission('read', 'reports:read', ['policy' => 'local']));
    $roles->assignRole('owner', 'reader');
    $permissions->assignPermissionToAccount('owner', 'read');
    $permissions->assignPermissionToRole('reader', 'read');
    $roles->save(new \Infocyph\Foundation\Auth\Authorization\Role\Role('01', 'numeric-reader'));
    $roles->save(new \Infocyph\Foundation\Auth\Authorization\Role\Role('1', 'numeric-writer'));
    $permissions->save(new \Infocyph\Foundation\Auth\Authorization\Permission\Permission('write', 'reports:write'));
    $permissions->assignPermissionToRole('01', 'read');
    $permissions->assignPermissionToRole('1', 'write');
    expect($roles->rolesForAccount('owner'))->toHaveCount(1)
        ->and($permissions->permissionsForAccount('owner'))->toHaveCount(1)
        ->and($permissions->permissionsForRoles(array_fill(0, 2200, 'reader')))->toHaveCount(1)
        ->and($permissions->permissionsForRoles(['READER']))->toBe([])
        ->and($permissions->permissionsForRoles(['reader', '01', '01']))->toHaveCount(1)
        ->and($permissions->permissionsForRoles(['01'])[0]->id ?? null)->toBe('read')
        ->and($permissions->permissionsForRoles(['1'])[0]->id ?? null)->toBe('write')
        ->and($permissions->permissionsForRoles(['1', '01', '1']))->toHaveCount(2);
});

it('invalidates application refresh and remember credentials after account security changes', function (): void {
    $app = Foundation::web(['app' => ['base_path' => sys_get_temp_dir()], 'router' => ['files' => []]]);
    $app->container()->withinScope('webrick.request', static function () use ($app): void {
        $services = $app->make(AuthServices::class);
        $account = $services->accounts()->create('epoch-tokens@example.test')->account;
        \PHPUnit\Framework\Assert::assertNotNull($account);
        $tokens = $services->tokens();
        $remember = $services->rememberMe();
        $refresh = $tokens->issueRefreshToken($account);
        $cookie = $remember->issue($account, 'device');
        \PHPUnit\Framework\Assert::assertNotNull($refresh->refreshToken);
        \PHPUnit\Framework\Assert::assertNotNull($refresh->token);
        \PHPUnit\Framework\Assert::assertNotNull($cookie->record);
        \PHPUnit\Framework\Assert::assertNotNull($cookie->token);
        expect($tokens->verifyRefreshToken($refresh->token)->successful())->toBeTrue()
            ->and($remember->verify($cookie->token->value)->verified())->toBeTrue();

        $owner = $app->make(\Infocyph\Foundation\Auth\Contract\Storage\AccountStoreInterface::class);
        $owner->updatePasswordHash($account->id(), 'reset');
        expect($tokens->verifyRefreshToken($refresh->token)->failed())->toBeTrue()
            ->and($remember->verify($cookie->token->value)->verified())->toBeFalse()
            ->and($tokens->issueRefreshToken($account)->failed())->toBeTrue()
            ->and($remember->issue($account, 'device')->status)->toBe(RememberTokenStatus::INVALID)
            ->and($tokens->rotateRefreshToken($refresh->refreshToken)->failed())->toBeTrue()
            ->and($remember->rotate($cookie->record)->status)->not->toBe(RememberTokenStatus::ROTATED);

        $fresh = $services->accountProvider()->findById($account->id());
        \PHPUnit\Framework\Assert::assertNotNull($fresh);
        $newRefresh = $tokens->issueRefreshToken($fresh);
        $newCookie = $remember->issue($fresh, 'device');
        \PHPUnit\Framework\Assert::assertNotNull($newRefresh->token);
        \PHPUnit\Framework\Assert::assertNotNull($newCookie->token);
        $owner->updateStatus($fresh->id(), \Infocyph\Foundation\Auth\Account\AccountStatus::DISABLED);
        $owner->updateStatus($fresh->id(), \Infocyph\Foundation\Auth\Account\AccountStatus::ACTIVE);
        expect($tokens->verifyRefreshToken($newRefresh->token)->failed())->toBeTrue()
            ->and($remember->verify($newCookie->token->value)->verified())->toBeFalse();
    });
});

it('enforces account epochs before native and memory family credential transitions', function (string $backend): void {
    $clock = new SystemClock();
    if ($backend === 'sqlite') {
        $config = new ConfigRepository(['database' => [
            'default' => 'family-epoch',
            'connections' => ['family-epoch' => ['driver' => 'sqlite', 'database' => ':memory:']],
        ]]);
        $factory = new DBLayerFactory(new DatabaseConnectionResolver($config), RuntimeStateContainer::execution());
        $tables = new AuthTables();
        new MigrationRunner($factory->connection(), [new AuthSchema($tables)])->run();
        $state = new RuntimeStateContainer([DBLayerFactory::class => $factory]);
        $accounts = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerAccountStore($state, $tables);
        $refresh = new DBLayerRefreshTokenStore($state, $tables, $clock);
        $remember = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerRememberTokenStore($state, $tables, $clock);
    } else {
        $accounts = new \Infocyph\Foundation\Auth\Support\InMemoryAccountStore();
        $refresh = new \Infocyph\Foundation\Auth\Support\InMemoryRefreshTokenStore($clock);
        $remember = new \Infocyph\Foundation\Auth\Support\InMemoryRememberTokenStore($clock);
    }

    $accounts->save(new \Infocyph\Foundation\Auth\Account\Account('owner', 'owner@example.test'));
    $now = $clock->now();
    $makeRefresh = static fn(string $id, string $family, int $epoch): RefreshTokenRecord
        => new RefreshTokenRecord(hash('sha3-256', $id), null, null, $id, 'owner', $family, $now, $now + 300, securityEpoch: $epoch);
    $makeRemember = static fn(string $id, string $family, int $epoch): \Infocyph\Foundation\Auth\Authentication\RememberMe\RememberTokenRecord
        => new \Infocyph\Foundation\Auth\Authentication\RememberMe\RememberTokenRecord('device', $id, hash('sha3-256', $id), $id, 'owner', $family, $now, $now + 300, securityEpoch: $epoch);

    $oldRefresh = $makeRefresh('refresh-old', 'refresh-family', 1);
    $oldRemember = $makeRemember('remember-old', 'remember-family', 1);
    expect($refresh->saveForAccount($oldRefresh, $accounts))->toBeTrue()
        ->and($remember->saveForAccount($oldRemember, $accounts))->toBeTrue()
        ->and($refresh->accept($oldRefresh, $accounts))->toBeTrue()
        ->and($remember->markUsed($oldRemember, $now, $accounts)?->lastUsedAt)->toBe($now);

    $accounts->updatePasswordHash('owner', 'reset');
    expect($refresh->accept($oldRefresh, $accounts))->toBeFalse()
        ->and($remember->markUsed($oldRemember, $now + 1, $accounts))->toBeNull()
        ->and($remember->find('remember-old')?->lastUsedAt)->toBe($now)
        ->and($refresh->rotateIfActive($oldRefresh, $makeRefresh('refresh-successor', 'refresh-family', 1), $accounts))->toBeFalse()
        ->and($remember->rotateIfActive($oldRemember, $makeRemember('remember-successor', 'remember-family', 1), $accounts))->toBeFalse()
        ->and($refresh->find('refresh-successor'))->toBeNull()
        ->and($remember->find('remember-successor'))->toBeNull()
        ->and($refresh->find('refresh-old')?->rotatedAt)->toBeNull()
        ->and($remember->find('remember-old')?->rotatedAt)->toBeNull();

    $legacyRefresh = $makeRefresh('legacy-refresh', 'legacy-refresh-family', 0);
    $legacyRemember = $makeRemember('legacy-remember', 'legacy-remember-family', 0);
    $refresh->save($legacyRefresh);
    $remember->save($legacyRemember);
    expect($refresh->accept($legacyRefresh, $accounts))->toBeFalse()
        ->and($remember->markUsed($legacyRemember, $now, $accounts))->toBeNull()
        ->and($refresh->saveForAccount($makeRefresh('stale-issue', 'stale-family', 1), $accounts))->toBeFalse()
        ->and($remember->saveForAccount($makeRemember('stale-issue', 'stale-family', 1), $accounts))->toBeFalse();

    $freshRefresh = $makeRefresh('refresh-new', 'refresh-new-family', 2);
    $freshRemember = $makeRemember('remember-new', 'remember-new-family', 2);
    expect($refresh->saveForAccount($freshRefresh, $accounts))->toBeTrue()
        ->and($remember->saveForAccount($freshRemember, $accounts))->toBeTrue()
        ->and($refresh->rotateIfActive($freshRefresh, $makeRefresh('refresh-current', 'refresh-new-family', 2), $accounts))->toBeTrue()
        ->and($remember->rotateIfActive($freshRemember, $makeRemember('remember-current', 'remember-new-family', 2), $accounts))->toBeTrue();
})->with(['memory', 'sqlite']);

it('never shortens an existing lockout through a later lock request', function (string $backend): void {
    $clock = new \Infocyph\Foundation\Testing\FrozenClock(100);
    if ($backend === 'sqlite') {
        $config = new ConfigRepository(['database' => [
            'default' => 'lock-duration',
            'connections' => ['lock-duration' => ['driver' => 'sqlite', 'database' => ':memory:']],
        ]]);
        $factory = new DBLayerFactory(new DatabaseConnectionResolver($config), RuntimeStateContainer::execution());
        $tables = new AuthTables();
        new MigrationRunner($factory->connection(), [new AuthSchema($tables), new \Infocyph\Foundation\Database\AuthSchema\AuthLockoutBudgetSchema($tables)])->run();
        $store = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerLockoutStore(
            new RuntimeStateContainer([DBLayerFactory::class => $factory]), $tables, $clock,
        );
    } else {
        $store = new \Infocyph\Foundation\Auth\Support\InMemoryLockoutStore($clock);
    }

    $manual = \Infocyph\Foundation\Auth\Contract\Storage\LockoutReason::ADMINISTRATIVE;
    $automatic = \Infocyph\Foundation\Auth\Contract\Storage\LockoutReason::TOO_MANY_LOGIN_ATTEMPTS;
    expect($store->lock('owner', $manual, 300)->lockedUntil)->toBe(300);
    $retained = $store->lock('owner', $automatic, 150);
    expect($retained->lockedUntil)->toBe(300)
        ->and($retained->reason)->toBe($manual);
    $clock->advance(100);
    expect($store->isLocked('owner'))->toBeTrue()
        ->and($store->lock('owner', $automatic, 400)->lockedUntil)->toBe(400)
        ->and($store->lock('owner', $manual)->lockedUntil)->toBeNull();
    $indefinite = $store->lock('owner', $automatic, 500);
    expect($indefinite->lockedUntil)->toBeNull()
        ->and($indefinite->reason)->toBe($manual);
    $clock->advance(500);
    expect($store->isLocked('owner'))->toBeTrue();
    $store->unlock('owner');
    expect($store->isLocked('owner'))->toBeFalse()
        ->and($store->lock('owner', $automatic, 800)->lockedUntil)->toBe(800);
    $clock->advance(100);
    expect($store->isLocked('owner'))->toBeFalse();
})->with(['memory', 'sqlite']);

it('owns fixed-window failure budgets and restrictions together', function (string $backend): void {
    $clock = new \Infocyph\Foundation\Testing\FrozenClock(100);
    if ($backend === 'sqlite') {
        $config = new ConfigRepository(['database' => [
            'default' => 'lock-budget',
            'connections' => ['lock-budget' => ['driver' => 'sqlite', 'database' => ':memory:']],
        ]]);
        $factory = new DBLayerFactory(new DatabaseConnectionResolver($config), RuntimeStateContainer::execution());
        $tables = new AuthTables();
        $db = $factory->connection();
        new MigrationRunner($db, [new AuthSchema($tables), new \Infocyph\Foundation\Database\AuthSchema\AuthLockoutBudgetSchema($tables)])->run();
        $store = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerLockoutStore(
            new RuntimeStateContainer([DBLayerFactory::class => $factory]), $tables, $clock,
        );
    } else {
        $store = new \Infocyph\Foundation\Auth\Support\InMemoryLockoutStore($clock);
    }
    $policy = new \Infocyph\Foundation\Auth\Authentication\Lockout\LockoutConfig(2, 2, 2, 10, 30);
    $login = \Infocyph\Foundation\Auth\Contract\Storage\LockoutReason::TOO_MANY_LOGIN_ATTEMPTS;
    $mfa = \Infocyph\Foundation\Auth\Contract\Storage\LockoutReason::TOO_MANY_MFA_FAILURES;
    $passkey = \Infocyph\Foundation\Auth\Contract\Storage\LockoutReason::TOO_MANY_PASSKEY_FAILURES;
    expect($store->recordFailure('owner', $login, $policy)->attempts)->toBe(1)
        ->and($store->recordFailure('owner', $mfa, $policy)->attempts)->toBe(1)
        ->and($store->recordFailure('owner', $passkey, $policy)->attempts)->toBe(1);
    $clock->set(105);
    $result = $store->recordFailure('owner', $login, $policy);
    expect($result->attempts)->toBe(2)
        ->and($result->lockedUntil)->toBe(135)
        ->and($store->isLocked('owner'))->toBeTrue();
    $clock->set(110);
    expect($store->recordFailure('owner', $login, $policy)->attempts)->toBe(1);
    $store->unlock('owner');
    expect($store->isLocked('owner'))->toBeFalse()
        ->and($store->recordFailure('owner', $login, $policy)->attempts)->toBe(1)
        ->and($store->recordFailure('owner', $mfa, $policy)->attempts)->toBe(1)
        ->and($store->recordFailure('owner', $passkey, $policy)->attempts)->toBe(1);
})->with(['memory', 'sqlite']);

it('rolls back failure escalation and unlock when restriction persistence refuses a write', function (): void {
    $clock = new \Infocyph\Foundation\Testing\FrozenClock(100);
    $config = new ConfigRepository(['database' => [
        'default' => 'lock-budget-rollback',
        'connections' => ['lock-budget-rollback' => ['driver' => 'sqlite', 'database' => ':memory:']],
    ]]);
    $factory = new DBLayerFactory(new DatabaseConnectionResolver($config), RuntimeStateContainer::execution());
    $tables = new AuthTables();
    $db = $factory->connection();
    new MigrationRunner($db, [new AuthSchema($tables), new \Infocyph\Foundation\Database\AuthSchema\AuthLockoutBudgetSchema($tables)])->run();
    $store = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerLockoutStore(
        new RuntimeStateContainer([DBLayerFactory::class => $factory]), $tables, $clock,
    );
    $policy = new \Infocyph\Foundation\Auth\Authentication\Lockout\LockoutConfig(2, 2, 2, 10, 30);
    $reason = \Infocyph\Foundation\Auth\Contract\Storage\LockoutReason::TOO_MANY_LOGIN_ATTEMPTS;
    expect($store->recordFailure('owner', $reason, $policy)->attempts)->toBe(1);
    $db->getPdo()->exec('CREATE TRIGGER refuse_restriction_insert BEFORE INSERT ON auth_lockouts BEGIN SELECT RAISE(IGNORE); END');
    expect(fn() => $store->recordFailure('owner', $reason, $policy))->toThrow(\RuntimeException::class, 'Atomic claim requires an eligible ordinary table')
        ->and(\foundationFixtureInteger($db->table($tables->lockoutBudgets())->where('account_id', '=', 'owner')->value('login_count')))->toBe(1)
        ->and($store->isLocked('owner'))->toBeFalse()
        ->and($db->transactionLevel())->toBe(0);
    $db->getPdo()->exec('DROP TRIGGER refuse_restriction_insert');
    expect($store->recordFailure('owner', $reason, $policy)->attempts)->toBe(2)
        ->and($store->isLocked('owner'))->toBeTrue();
    $db->getPdo()->exec('CREATE TRIGGER refuse_restriction_delete BEFORE DELETE ON auth_lockouts BEGIN SELECT RAISE(IGNORE); END');
    expect(fn() => $store->unlock('owner'))->toThrow(\RuntimeException::class, 'not removed')
        ->and(\foundationFixtureInteger($db->table($tables->lockoutBudgets())->where('account_id', '=', 'owner')->value('login_count')))->toBe(2)
        ->and($store->isLocked('owner'))->toBeTrue()
        ->and($db->transactionLevel())->toBe(0);
    $db->getPdo()->exec('DROP TRIGGER refuse_restriction_delete');
    $store->unlock('owner');
    expect($store->isLocked('owner'))->toBeFalse()
        ->and($db->table($tables->lockoutBudgets())->where('account_id', '=', 'owner')->first())->toBeNull();
});

it('requires an owning SQLite mutation transaction without changing account rows', function (): void {
    $fixture = new \Infocyph\Foundation\Tests\Fixtures\AuthContentionFixture(['driver' => 'sqlite', 'database' => ':memory:']);
    $connection = $fixture->factory->connection();
    new MigrationRunner($connection, [new AuthSchema($fixture->tables)])->run();
    $services = new RuntimeStateContainer([DBLayerFactory::class => $fixture->factory]);
    $accounts = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerAccountStore($services, $fixture->tables);
    $accounts->save(new \Infocyph\Foundation\Auth\Account\Account('reservation-owner', 'reservation@example.test'));
    $probe = new readonly class ($services, $fixture->tables) extends \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerStore {
        /**
         * @return array<string, mixed>|null
         * @throws \Throwable
         */
        public function reservedAccount(): ?array
        {
            return $this->mutationQuery($this->query('accounts')->where('id', '=', 'reservation-owner'))->first();
        }
    };
    expect(fn() => $probe->reservedAccount())->toThrow(LogicException::class, 'owning transaction');
    $row = $connection->transaction(static fn(): ?array => $probe->reservedAccount());
    \PHPUnit\Framework\Assert::assertIsArray($row);
    expect($row['id'] ?? null)->toBe('reservation-owner')
        ->and($accounts->findById('reservation-owner')?->securityEpoch())->toBe(1);
});
