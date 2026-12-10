<?php

declare(strict_types=1);

namespace Infocyph;

use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Migration\MigrationRunner;
use Infocyph\Epicrypt\Auth\OAuth\RefreshTokenGrant;
use Infocyph\Epicrypt\Auth\OAuth\RefreshTokenInspectionStatus;
use Infocyph\Epicrypt\Auth\OAuth\RefreshTokenRecord;
use Infocyph\Epicrypt\Auth\OAuth\RefreshTokenRotationStatus;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptRefreshTokenStore;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Database\AuthSchema\AuthOAuthEpicryptProtocolSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthOAuthRefreshFamilySchema;
use Infocyph\Foundation\Database\AuthSchema\AuthOAuthRevisionSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
use Infocyph\Foundation\Database\DatabaseConnectionResolver;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;

it('rotates the active Epicrypt OAuth refresh token exactly once and revokes the family on replay', function (): void {
    DB::purge();
    $config = new ConfigRepository([
        'database' => [
            'default' => 'oauth',
            'connections' => [
                'oauth' => [
                    'driver' => 'sqlite',
                    'database' => ':memory:',
                ],
            ],
        ],
    ]);
    $factory = new DBLayerFactory(
        new DatabaseConnectionResolver($config),
        RuntimeStateContainer::execution(),
    );
    $tables = new AuthTables();
    $connection = $factory->connection();
    $runner = new MigrationRunner($connection, [
        new AuthOAuthRevisionSchema($tables),
        new AuthOAuthEpicryptProtocolSchema($tables),
        new AuthOAuthRefreshFamilySchema($tables),
    ]);
    $store = new DBLayerEpicryptRefreshTokenStore(new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([\Infocyph\Foundation\Database\DBLayerFactory::class => $factory]), $tables);
    $familyId = str_repeat('F', 43);

    $grant = new RefreshTokenGrant(
        authorizationId: 'authorization-1',
        subject: 'account-1',
        clientId: 'client-1',
        audiences: ['https://api.example.test'],
        scopes: ['profile.read'],
        expiresAt: 1000,
    );
    $current = new RefreshTokenRecord(
        tokenId: str_repeat('A', 32),
        familyId: $familyId,
        grant: $grant,
        issuedAt: 100,
        idleExpiresAt: 900,
    );
    $replacement = new RefreshTokenRecord(
        tokenId: str_repeat('B', 32),
        familyId: $familyId,
        grant: $grant,
        issuedAt: 200,
        idleExpiresAt: 900,
    );
    $replayReplacement = new RefreshTokenRecord(
        tokenId: str_repeat('C', 32),
        familyId: $familyId,
        grant: $grant,
        issuedAt: 201,
        idleExpiresAt: 900,
    );

    try {
        $runner->run();
        $factory->connection()->transaction(function () use ($store, $current): void {
            expect($store->create($current))->toBeTrue()
                ->and($store->create($current))->toBeFalse()
                ->and($store->inspect($current, 101))->toBe(RefreshTokenInspectionStatus::ACTIVE);
        });

        $foreignFamily = new RefreshTokenRecord($replacement->tokenId, str_repeat('G', 43), $grant, 200, 900);
        $expandedGrant = new RefreshTokenGrant(
            $grant->authorizationId,
            $grant->subject,
            $grant->clientId,
            $grant->audiences,
            ['profile.read', 'admin'],
            $grant->expiresAt,
        );
        $expanded = new RefreshTokenRecord($replacement->tokenId, $familyId, $expandedGrant, 200, 900);
        $wrongIssueTime = new RefreshTokenRecord($replacement->tokenId, $familyId, $grant, 199, 900);
        expect($store->rotate($current, $foreignFamily, 'client-1', null, 200))->toBe(RefreshTokenRotationStatus::INVALID)
            ->and($store->rotate($current, $expanded, 'client-1', null, 200))->toBe(RefreshTokenRotationStatus::SCOPE_MISMATCH)
            ->and($store->rotate($current, $wrongIssueTime, 'client-1', null, 200))->toBe(RefreshTokenRotationStatus::INVALID)
            ->and($store->inspect($current, 200))->toBe(RefreshTokenInspectionStatus::ACTIVE)
            ->and($store->inspect($replacement, 200))->toBe(RefreshTokenInspectionStatus::INVALID);

        expect($store->create($replacement))->toBeFalse()
            ->and($store->create($foreignFamily))->toBeTrue();
        $unusedFamily = new RefreshTokenRecord($replacement->tokenId, str_repeat('H', 43), $grant, 200, 900);
        $unusedFamilyNewToken = new RefreshTokenRecord(str_repeat('I', 32), $unusedFamily->familyId, $grant, 200, 900);
        expect($store->create($unusedFamily))->toBeFalse()
            ->and($store->create($unusedFamilyNewToken))->toBeTrue();
        expect($store->rotate($current, $replacement, 'client-1', null, 200))->toBe(RefreshTokenRotationStatus::CONFLICT)
            ->and($store->inspect($current, 200))->toBe(RefreshTokenInspectionStatus::ACTIVE);
        $connection->table($tables->oauthRefreshTokens())->where('id', '=', $replacement->tokenId)->delete();

        // Suppress the replacement claim; the predecessor must remain active.
        $connection->statement(sprintf(
            "CREATE TRIGGER foundation_test_skip_refresh BEFORE INSERT ON %s WHEN NEW.id = '%s' BEGIN SELECT RAISE(IGNORE); END",
            $tables->oauthRefreshTokens(),
            $replacement->tokenId,
        ));
        try {
            $suppressedInitial = new RefreshTokenRecord($replacement->tokenId, str_repeat('J', 43), $grant, 200, 900);
            expect(fn() => $store->create($suppressedInitial))
                ->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class)
                ->and($connection->table($tables->oauthRefreshFamilies())->where('id', '=', $suppressedInitial->familyId)->first())->toBeNull();
            expect(fn() => $store->rotate($current, $replacement, 'client-1', null, 200))
                ->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class)
                ->and($store->inspect($current, 200))->toBe(RefreshTokenInspectionStatus::ACTIVE)
                ->and($store->inspect($replacement, 200))->toBe(RefreshTokenInspectionStatus::INVALID);
        } finally {
            $connection->statement('DROP TRIGGER foundation_test_skip_refresh');
        }

        $first = $store->rotate($current, $replacement, 'client-1', null, 200);
        $second = $store->rotate($current, $replayReplacement, 'client-1', null, 201);

        expect($first)->toBe(RefreshTokenRotationStatus::ROTATED)
            ->and($second)->toBe(RefreshTokenRotationStatus::REUSED)
            ->and($store->inspect($replacement, 202))->toBe(RefreshTokenInspectionStatus::REVOKED)
            ->and($store->inspect($replayReplacement, 202))->toBe(RefreshTokenInspectionStatus::INVALID);
    } finally {
        DB::purge();
    }
});
