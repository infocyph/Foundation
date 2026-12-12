<?php

declare(strict_types=1);

namespace Infocyph;

use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Migration\MigrationRunner;
use Infocyph\Epicrypt\Auth\OAuth\AuthorizationCodeConsumeStatus;
use Infocyph\Epicrypt\Auth\OAuth\AuthorizationCodeRecord;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAccessTokenStatusRecord;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationRecord;
use Infocyph\Foundation\Auth\Account\Account;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerAccountStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptAccessTokenStatusStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptAuthorizationCodeStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptJwtReplayStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptOAuthAuthorizationStore;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Database\AuthSchema\AuthOAuthRevisionSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
use Infocyph\Foundation\Database\DatabaseConnectionResolver;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;

it('persists only authorization-code state and consumes it atomically', function (): void {
    DB::purge();
    $factory = new DBLayerFactory(new DatabaseConnectionResolver(new ConfigRepository([
        'database' => [
            'default' => 'oauth-code-state',
            'connections' => [
                'oauth-code-state' => ['driver' => 'sqlite', 'database' => ':memory:'],
            ],
        ],
    ])), RuntimeStateContainer::execution());
    $tables = new AuthTables();
    oauth21EpicryptStateMigrations($factory, $tables);
    $store = new DBLayerEpicryptAuthorizationCodeStore(new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([\Infocyph\Foundation\Database\DBLayerFactory::class => $factory]), $tables);
    $now = 1_700_000_000;
    $record = new AuthorizationCodeRecord(
        codeId: str_repeat('A', 32),
        authorizationId: 'authorization-1',
        expiresAt: $now + 60,
        stateDigest: hash('sha256', 'authorization-code-state'),
    );

    try {
        $accounts = new DBLayerAccountStore(new RuntimeStateContainer([DBLayerFactory::class => $factory]), $tables);
        $accounts->save(new Account('code-owner', 'code-owner@example.test'));
        $grants = new DBLayerEpicryptOAuthAuthorizationStore(new RuntimeStateContainer([DBLayerFactory::class => $factory]), $tables);
        $authorization = new OAuthAuthorizationRecord($record->authorizationId, 'code-owner', 'client', ['profile.read'], ['https://api.example.test'], $now, $now + 3600);
        expect($grants->create($authorization))->toBeTrue()
            ->and($grants->bindAccountEpoch($authorization, 1, $accounts))->toBeTrue();
        expect($store->create($record))->toBeTrue()
            ->and($store->create($record))->toBeFalse();

        $wrong = new AuthorizationCodeRecord(
            codeId: $record->codeId,
            authorizationId: $record->authorizationId,
            expiresAt: $record->expiresAt,
            stateDigest: hash('sha256', 'different-state'),
        );
        expect($store->consume($wrong, $now))->toBe(AuthorizationCodeConsumeStatus::INVALID)
            ->and($store->consume($record, $now))->toBe(AuthorizationCodeConsumeStatus::CONSUMED)
            ->and($store->consume($record, $now))->toBe(AuthorizationCodeConsumeStatus::REPLAYED);

        $rows = $factory->connection()->select(
            'SELECT * FROM ' . $tables->oauthAuthorizationCodeStates() . ' WHERE id = ?',
            [$record->codeId],
        );
        expect($rows)->toHaveCount(1)
            ->and($rows[0]['authorization_id'] ?? null)->toBe($record->authorizationId)
            ->and($rows[0]['state_digest'] ?? null)->toBe($record->stateDigest)
            ->and($rows[0]['consumed_at'] ?? null)->toBe($now);

        $pending = new AuthorizationCodeRecord(str_repeat('C', 32), $record->authorizationId, $now + 60, hash('sha256', 'pending-state'));
        expect($store->create($pending))->toBeTrue();
        $accounts->updatePasswordHash('code-owner', 'reset');
        expect($store->consume($pending, $now))->toBe(AuthorizationCodeConsumeStatus::INVALID)
            ->and($factory->connection()->table($tables->oauthAuthorizationCodeStates())->where('id', '=', $pending->codeId)->value('consumed_at'))->toBeNull();
    } finally {
        DB::purge();
    }
});

it('distinguishes expired authorization-code state without consuming it', function (): void {
    DB::purge();
    $factory = new DBLayerFactory(new DatabaseConnectionResolver(new ConfigRepository([
        'database' => [
            'default' => 'oauth-code-expired',
            'connections' => [
                'oauth-code-expired' => ['driver' => 'sqlite', 'database' => ':memory:'],
            ],
        ],
    ])), RuntimeStateContainer::execution());
    $tables = new AuthTables();
    oauth21EpicryptStateMigrations($factory, $tables);
    $store = new DBLayerEpicryptAuthorizationCodeStore(new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([\Infocyph\Foundation\Database\DBLayerFactory::class => $factory]), $tables);
    $record = new AuthorizationCodeRecord(
        codeId: str_repeat('B', 32),
        authorizationId: 'authorization-expired',
        expiresAt: 1_700_000_000,
        stateDigest: hash('sha256', 'expired-state'),
    );

    try {
        $accounts = new DBLayerAccountStore(new RuntimeStateContainer([DBLayerFactory::class => $factory]), $tables);
        $accounts->save(new Account('code-owner', 'code-owner@example.test'));
        $grants = new DBLayerEpicryptOAuthAuthorizationStore(new RuntimeStateContainer([DBLayerFactory::class => $factory]), $tables);
        $authorization = new OAuthAuthorizationRecord($record->authorizationId, 'code-owner', 'client', ['profile.read'], ['https://api.example.test'], 1_699_999_900, 1_700_003_600);
        expect($grants->create($authorization))->toBeTrue()
            ->and($grants->bindAccountEpoch($authorization, 1, $accounts))->toBeTrue();
        expect($store->create($record))->toBeTrue()
            ->and($store->consume($record, 1_700_000_000))->toBe(AuthorizationCodeConsumeStatus::EXPIRED);
    } finally {
        DB::purge();
    }
});

it('projects Epicrypt authorizations through the authoritative Foundation authorization table', function (): void {
    DB::purge();
    $factory = new DBLayerFactory(new DatabaseConnectionResolver(new ConfigRepository([
        'database' => [
            'default' => 'oauth-authorization-state',
            'connections' => [
                'oauth-authorization-state' => ['driver' => 'sqlite', 'database' => ':memory:'],
            ],
        ],
    ])), RuntimeStateContainer::execution());
    $tables = new AuthTables();
    oauth21EpicryptStateMigrations($factory, $tables);
    $store = new DBLayerEpicryptOAuthAuthorizationStore(new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([\Infocyph\Foundation\Database\DBLayerFactory::class => $factory]), $tables);
    $record = new OAuthAuthorizationRecord(
        authorizationId: 'authorization-1',
        subject: 'account-1',
        clientId: 'oc_client',
        scopes: ['profile.read'],
        audiences: ['https://api.example.test'],
        authorizedAt: 1_700_000_000,
        expiresAt: 1_700_003_600,
    );

    try {
        $accounts = new DBLayerAccountStore(new RuntimeStateContainer([DBLayerFactory::class => $factory]), $tables);
        $accounts->save(new Account('account-1', 'account@example.test'));
        expect($store->create($record))->toBeTrue()
            ->and($store->create($record))->toBeFalse()
            ->and($store->find($record->authorizationId))->toBeNull()
            ->and($store->bindAccountEpoch($record, 1, $accounts))->toBeTrue()
            ->and($store->find($record->authorizationId)?->subject)->toBe('account-1')
            ->and($store->findBound($record->authorizationId)['securityEpoch'] ?? null)->toBe(1)
            ->and($store->recent(1, 'oc_client')[0]->authorizationId)->toBe($record->authorizationId)
            ->and($store->recent(1, 'OC_CLIENT'))->toBe([]);

        $accounts->updatePasswordHash('account-1', 'reset');
        expect($store->find($record->authorizationId))->toBeNull()
            ->and($store->findBound($record->authorizationId))->toBeNull()
            ->and($store->recent(1, 'oc_client')[0]->authorizationId)->toBe($record->authorizationId);

        $revocation = $store->revokeWithResult($record->authorizationId, 1_700_000_100);
        $revoked = $revocation['record'];
        $again = $store->revoke($record->authorizationId, 1_700_000_200);
        expect($revocation['changed'])->toBeTrue()
            ->and($store->revokeWithResult($record->authorizationId, 1_700_000_300)['changed'])->toBeFalse()
            ->and($revoked?->revokedAt)->toBe(1_700_000_100)
            ->and($again?->revokedAt)->toBe(1_700_000_100);
    } finally {
        DB::purge();
    }
});

/**
 * @throws \Infocyph\Foundation\Exception\ConfigurationException
 * @throws \LogicException
 * @throws \Psr\Container\ContainerExceptionInterface
 * @throws \Psr\Container\NotFoundExceptionInterface
 * @throws \Infocyph\DBLayer\Exceptions\MigrationException
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \Infocyph\DBLayer\Exceptions\SchemaException
 * @throws \Throwable
 */
function oauth21EpicryptStateMigrations(DBLayerFactory $factory, AuthTables $tables): void
{
    new MigrationRunner($factory->connection(), [
        new AuthSchema($tables),
        new AuthOAuthRevisionSchema($tables),
    ])->run();
}


it('preserves persisted OAuth identities and rejects ambiguous delimiter inputs', function (): void {
    DB::purge();
    $factory = new DBLayerFactory(new DatabaseConnectionResolver(new ConfigRepository([
        'database' => [
            'default' => 'oauth-identity',
            'connections' => [
                'oauth-identity' => ['driver' => 'sqlite', 'database' => ':memory:'],
            ],
        ],
    ])), RuntimeStateContainer::execution());
    $tables = new AuthTables();
    $services = new RuntimeStateContainer([DBLayerFactory::class => $factory]);
    $replay = new DBLayerEpicryptJwtReplayStore($services, $tables);
    $status = new DBLayerEpicryptAccessTokenStatusStore($services, $tables);
    $expiresAt = 1_700_000_100;
    $record = new OAuthAccessTokenStatusRecord('issuer', 'token', 'subject', 'client', $expiresAt);

    try {
        new MigrationRunner($factory->connection(), [
            new AuthOAuthRevisionSchema($tables),
        ])->run();

        expect($replay->consume('issuer', 'token', $expiresAt))->toBeTrue()
            ->and($status->create($record))->toBeTrue();

        foreach ([["issuer\0extra", 'token'], ['issuer', "extra\0token"]] as [$left, $right]) {
            expect(fn() => $replay->consume($left, $right, $expiresAt))->toThrow(\InvalidArgumentException::class)
                ->and(fn() => $replay->isRevoked($left, $right, $expiresAt))->toThrow(\InvalidArgumentException::class)
                ->and(fn() => $status->find($left, $right))->toThrow(\InvalidArgumentException::class)
                ->and(fn() => $status->revoke($left, $right, $expiresAt))->toThrow(\InvalidArgumentException::class);
        }

        $replayRows = $factory->connection()->select('SELECT id FROM ' . $tables->oauthReplayStates());
        $statusRows = $factory->connection()->select('SELECT id FROM ' . $tables->oauthAccessStatuses());
        expect($replayRows)->toBe([['id' => hash('sha256', "foundation.oauth.replay\0issuer\0token")]])
            ->and($statusRows)->toBe([['id' => hash('sha256', "foundation.oauth.access-status\0issuer\0token")]])
            ->and($replay->isRevoked('issuer', 'token', $expiresAt))->toBeTrue()
            ->and($status->find('issuer', 'token')?->revokedAt)->toBeNull();
    } finally {
        DB::purge();
    }
});
