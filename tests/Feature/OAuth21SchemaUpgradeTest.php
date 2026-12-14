<?php

declare(strict_types=1);

namespace Infocyph;

use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Migration\MigrationRunner;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationRecord;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptOAuthAuthorizationStore;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Database\AuthSchema\AuthLockoutBudgetSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthOAuthRevisionSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthSchemaInstaller;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
use Infocyph\Foundation\Database\DatabaseConnectionResolver;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;

it('installs optional OAuth schema alongside current auth state without disturbing existing records', function (): void {
    DB::purge();
    $config = new ConfigRepository([
        'database' => [
            'default' => 'oauth-upgrade',
            'connections' => [
                'oauth-upgrade' => ['driver' => 'sqlite', 'database' => ':memory:'],
            ],
        ],
    ]);
    $factory = new DBLayerFactory(new DatabaseConnectionResolver($config), RuntimeStateContainer::execution());
    $connection = $factory->connection();
    $tables = new AuthTables();
    $base = new AuthSchema($tables);
    $oauth = new AuthOAuthRevisionSchema($tables);
    $baseRunner = new MigrationRunner($connection, [$base]);
    $installer = new AuthSchemaInstaller(
        $factory,
        $base,
        $tables,
        $oauth,
        true,
    );
    $now = time();

    try {
        expect($baseRunner->run())->toBe([$base->id()]);

        $connection->table($tables->accounts())->insert([
            'id' => 'account-current',
            'identifier' => 'upgrade@example.test',
            'status' => 'active',
            'password_hash' => 'existing-password-hash',
            'metadata' => json_encode(['version' => 'current'], JSON_THROW_ON_ERROR),
        ]);
        $connection->table($tables->sessions())->insert([
            'id' => 'session-current',
            'account_id' => 'account-current',
            'device_id' => null,
            'created_at' => $now - 10,
            'last_seen_at' => $now,
            'expires_at' => $now + 3600,
            'recent_auth_at' => $now,
            'metadata' => json_encode(['source' => 'current'], JSON_THROW_ON_ERROR),
        ]);
        $connection->table($tables->refreshTokens())->insert([
            'id' => 'application-refresh-current',
            'account_id' => 'account-current',
            'client_id' => 'current-app-client',
            'device_id' => null,
            'token_hash' => hash('sha256', 'current-application-refresh'),
            'family_id' => 'current-family',
            'issued_at' => $now,
            'expires_at' => $now + 3600,
            'rotated_at' => null,
            'revoked_at' => null,
            'metadata' => null,
        ]);

        $connection->table($tables->lockouts())->insert([
            'account_id' => 'account-current',
            'reason' => 'administrative',
            'until_at' => $now + 600,
        ]);

        $before = $installer->readiness();
        expect($before['installed'])->toBeFalse()
            ->and($before['missing_columns'])->toBe([])
            ->and($before['missing_tables'])->toContain($tables->lockoutBudgets());
        foreach ($tables->oauth() as $oauthTable) {
            expect($before['missing_tables'])->toContain($oauthTable);
        }

        expect($installer->runner()->run())->toBe([$oauth->id(), new AuthLockoutBudgetSchema($tables)->id()]);
        $after = $installer->readiness();

        expect($after['installed'])->toBeTrue()
            ->and($after['missing_tables'])->toBe([])
            ->and($after['missing_columns'])->toBe([])
            ->and($installer->runner()->run())->toBe([])
            ->and($connection->select('SELECT id FROM ' . $tables->accounts() . ' WHERE id = ?', ['account-current']))->toHaveCount(1)
            ->and($connection->select('SELECT id FROM ' . $tables->sessions() . ' WHERE id = ?', ['session-current']))->toHaveCount(1)
            ->and($connection->select('SELECT id FROM ' . $tables->refreshTokens() . ' WHERE id = ?', ['application-refresh-current']))->toHaveCount(1);

        foreach ($tables->oauth() as $oauthTable) {
            expect($after['installed_tables'])->toContain($oauthTable);
        }
        expect($after['installed_tables'])->toContain($tables->lockoutBudgets())
            ->and($connection->table($tables->lockouts())->where('account_id', '=', 'account-current')->value('reason'))->toBe('administrative')
            ->and(\foundationFixtureInteger($connection->table($tables->lockouts())->where('account_id', '=', 'account-current')->value('until_at')))->toBe($now + 600);
        $connection->table($tables->lockoutBudgets())->insert(['account_id' => 'account-current']);
        $budget = $connection->table($tables->lockoutBudgets())->where('account_id', '=', 'account-current')->first();
        expect(\foundationFixtureInteger($budget['login_count'] ?? null))->toBe(0)
            ->and(\foundationFixtureInteger($budget['mfa_count'] ?? null))->toBe(0)
            ->and(\foundationFixtureInteger($budget['passkey_count'] ?? null))->toBe(0)
            ->and(\foundationFixtureInteger($budget['expires_at'] ?? null))->toBe(0)
            ->and($budget['login_until'] ?? null)->toBeNull()
            ->and($budget['mfa_until'] ?? null)->toBeNull()
            ->and($budget['passkey_until'] ?? null)->toBeNull();

        $store = new DBLayerEpicryptOAuthAuthorizationStore(
            new RuntimeStateContainer([DBLayerFactory::class => $factory]),
            $tables,
        );
        $accounts = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerAccountStore(new RuntimeStateContainer([DBLayerFactory::class => $factory]), $tables);
        $record = new OAuthAuthorizationRecord('epoch-grant', 'account-current', 'client', ['profile.read'], ['https://resource.example.test'], $now, $now + 300);
        expect($store->create($record))->toBeTrue()
            ->and($store->bindAccountEpoch($record, 0, $accounts))->toBeFalse()
            ->and($store->bindAccountEpoch($record, 2, $accounts))->toBeFalse()
            ->and($store->bindAccountEpoch($record, 1, $accounts))->toBeTrue()
            ->and($store->bindAccountEpoch($record, 1, $accounts))->toBeFalse();
        $connection->table($tables->accounts())->where('id', '=', 'account-current')->update(['security_epoch' => 2]);
        expect($store->bindAccountEpoch($record, 2, $accounts))->toBeFalse();
        $row = $connection->table($tables->oauthAuthorizations())->where('id', '=', 'epoch-grant')->first();
        expect(\foundationFixtureInteger($row['security_epoch'] ?? null))->toBe(1);
    } finally {
        DB::purge();
    }
});
