<?php

declare(strict_types=1);

namespace Infocyph;

use Infocyph\DBLayer\DB;
use Infocyph\Foundation\Auth\AuthPruner;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptJwtReplayStore;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Database\AuthSchema\AuthOAuthRevisionSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthSchemaInstaller;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
use Infocyph\Foundation\Database\DatabaseConnectionResolver;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;

it('prunes OAuth expiry state idempotently without deleting active authorizations or live replay evidence', function (): void {
    DB::purge();
    $config = new ConfigRepository([
        'database' => [
            'default' => 'oauth-prune',
            'connections' => [
                'oauth-prune' => ['driver' => 'sqlite', 'database' => ':memory:'],
            ],
        ],
    ]);
    $factory = new DBLayerFactory(new DatabaseConnectionResolver($config), RuntimeStateContainer::execution());
    $tables = new AuthTables();
    $schema = new AuthSchema($tables);
    $oauth = new AuthOAuthRevisionSchema($tables);
    $installer = new AuthSchemaInstaller(
        $factory,
        $schema,
        $tables,
        $oauth,
        true,
    );
    $pruner = new AuthPruner($factory, $tables, $installer, true);
    $connection = $factory->connection();
    $now = time();

    try {
        $installer->install();

        $connection->table($tables->oauthAuthorizations())->insert([
            'id' => 'authorization-active',
            'client_id' => 'oc_client',
            'account_id' => 'account-1',
            'scopes' => json_encode(['profile.read'], JSON_THROW_ON_ERROR),
            'audiences' => json_encode(['https://api.example.test'], JSON_THROW_ON_ERROR),
            'created_at' => $now - 100,
            'expires_at' => $now + 3600,
            'revoked_at' => null,
            'metadata' => null,
        ]);
        $connection->table($tables->oauthRefreshTokens())->insert([
            'id' => 'refresh-replay-evidence',
            'token_hash' => hash('sha256', 'live-rotated-token'),
            'family_id' => 'family-live',
            'client_id' => 'oc_client',
            'account_id' => 'account-1',
            'device_id' => null,
            'authorization_id' => 'authorization-active',
            'scopes' => json_encode(['profile.read'], JSON_THROW_ON_ERROR),
            'audiences' => json_encode(['https://api.example.test'], JSON_THROW_ON_ERROR),
            'issued_at' => $now - 200,
            'expires_at' => $now + 3600,
            'rotated_at' => $now - 100,
            'revoked_at' => $now - 90,
            'metadata' => null,
        ]);
        $connection->table($tables->oauthRefreshTokens())->insert([
            'id' => 'refresh-expired',
            'token_hash' => hash('sha256', 'expired-token'),
            'family_id' => 'family-expired',
            'client_id' => 'oc_client',
            'account_id' => 'account-1',
            'device_id' => null,
            'authorization_id' => 'authorization-active',
            'scopes' => json_encode(['profile.read'], JSON_THROW_ON_ERROR),
            'audiences' => json_encode(['https://api.example.test'], JSON_THROW_ON_ERROR),
            'issued_at' => $now - 7200,
            'expires_at' => $now - 1,
            'rotated_at' => $now - 7100,
            'revoked_at' => $now - 7000,
            'metadata' => null,
        ]);

        $connection->table($tables->oauthRefreshFamilies())->insert([
            ['id' => 'family-live', 'authorization_id' => 'authorization-active', 'expires_at' => $now + 3600, 'revision' => 0, 'revoked_at' => $now - 90],
            ['id' => 'family-expired', 'authorization_id' => 'authorization-active', 'expires_at' => $now - 1, 'revision' => 0, 'revoked_at' => $now - 7000],
        ]);

        $connection->table($tables->oauthAuthorizationCodeStates())->insert([
            ['id' => 'code-live', 'authorization_id' => 'authorization-active', 'expires_at' => $now + 3600, 'state_digest' => hash('sha256', 'live'), 'consumed_at' => $now - 10],
            ['id' => 'code-expired', 'authorization_id' => 'authorization-active', 'expires_at' => $now - 1, 'state_digest' => hash('sha256', 'expired'), 'consumed_at' => $now - 100],
        ]);

        $connection->table($tables->oauthAccessStatuses())->insert([
            ['id' => 'status-live', 'issuer' => 'issuer', 'token_id' => 'live', 'subject' => 'account-1', 'client_id' => 'oc_client', 'expires_at' => $now + 3600, 'revoked_at' => $now - 10],
            ['id' => 'status-expired', 'issuer' => 'issuer', 'token_id' => 'expired', 'subject' => 'account-1', 'client_id' => 'oc_client', 'expires_at' => $now - 1, 'revoked_at' => null],
        ]);
        $connection->table($tables->oauthReplayStates())->insert([
            ['id' => 'replay-live', 'namespace_hash' => hash('sha256', 'issuer'), 'token_id' => 'live', 'expires_at' => $now + 3600],
            ['id' => 'replay-expired', 'namespace_hash' => hash('sha256', 'issuer'), 'token_id' => 'expired', 'expires_at' => $now - 1],
        ]);

        expect(fn() => $pruner->prune(retentionHours: -1))->toThrow(\InvalidArgumentException::class)
            ->and(fn() => $pruner->prune(retentionHours: PHP_INT_MAX))->toThrow(\InvalidArgumentException::class)
            ->and($connection->table($tables->oauthRefreshTokens())->count())->toBe(2)
            ->and($connection->table($tables->oauthRefreshFamilies())->count())->toBe(2);

        $first = $pruner->prune(retentionHours: 0);
        $second = $pruner->prune(retentionHours: 0);

        $authorizationRows = $connection->select(
            'SELECT id FROM ' . $tables->oauthAuthorizations() . ' WHERE id = ?',
            ['authorization-active'],
        );
        $replayRows = $connection->select(
            'SELECT id FROM ' . $tables->oauthRefreshTokens() . ' WHERE id = ?',
            ['refresh-replay-evidence'],
        );
        $expiredRows = $connection->select(
            'SELECT id FROM ' . $tables->oauthRefreshTokens() . ' WHERE id = ?',
            ['refresh-expired'],
        );

        expect($first['oauth_authorization_code_states'])->toBe(1)
            ->and($second['oauth_authorization_code_states'])->toBe(0)
            ->and($connection->table($tables->oauthAuthorizationCodeStates())->count())->toBe(1)
            ->and($connection->table($tables->oauthAuthorizationCodeStates())->where('id', '=', 'code-live')->count())->toBe(1)
            ->and($first['oauth_access_statuses'])->toBe(1)
            ->and($second['oauth_access_statuses'])->toBe(0)
            ->and($first['oauth_replay_states'])->toBe(1)
            ->and($second['oauth_replay_states'])->toBe(0)
            ->and($connection->table($tables->oauthAccessStatuses())->where('id', '=', 'status-live')->count())->toBe(1)
            ->and($connection->table($tables->oauthReplayStates())->where('id', '=', 'replay-live')->count())->toBe(1)
            ->and($first['oauth_refresh_tokens'])->toBe(1)
            ->and($second['oauth_refresh_tokens'])->toBe(0)
            ->and($first['oauth_refresh_families'])->toBe(1)
            ->and($second['oauth_refresh_families'])->toBe(0)
            ->and($connection->select('SELECT id FROM ' . $tables->oauthRefreshFamilies()))->toBe([['id' => 'family-live']])
            ->and($authorizationRows)->toHaveCount(1)
            ->and($replayRows)->toHaveCount(1)
            ->and($expiredRows)->toBe([]);

        $replay = new DBLayerEpicryptJwtReplayStore(new RuntimeStateContainer([DBLayerFactory::class => $factory]), $tables);
        $expires = $now + 3600;
        expect($replay->isRevoked('test-namespace', 'test-jti', $expires))->toBeFalse()
            ->and($replay->consume('test-namespace', 'test-jti', $expires))->toBeTrue()
            ->and($replay->consume('test-namespace', 'test-jti', $expires + 1))->toBeFalse()
            ->and($replay->isRevoked('test-namespace', 'test-jti', $expires))->toBeTrue()
            ->and($replay->isRevoked('test-namespace', 'test-jti', $expires + 1))->toBeFalse();

        $connection->table($tables->oauthReplayStates())->where('token_id', '=', 'test-jti')
            ->update(['namespace_hash' => hash('sha256', 'corrupt-namespace')]);
        expect($replay->isRevoked('test-namespace', 'test-jti', $expires))->toBeTrue()
            ->and($replay->isRevoked('test-namespace', 'test-jti', $expires + 1))->toBeTrue();
    } finally {
        DB::purge();
    }
});
