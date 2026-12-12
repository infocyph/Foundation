<?php

declare(strict_types=1);

namespace Infocyph;

use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Migration\MigrationRunner;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationRecord;
use Infocyph\Epicrypt\Auth\OAuth\RefreshTokenGrant;
use Infocyph\Epicrypt\Auth\OAuth\RefreshTokenRecord;
use Infocyph\Foundation\Auth\Account\Account;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerAccountStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptOAuthAuthorizationStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptRefreshTokenStore;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Database\AuthSchema\AuthOAuthRevisionSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
use Infocyph\Foundation\Database\DatabaseConnectionResolver;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\Foundation\Tests\Fixtures\AuthContentionFixture;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

it('serializes independent Epicrypt refresh family claims, rotation and revocation', function (string $scenario): void {
    DB::purge();
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir() . '/foundation-oauth-refresh-race-' . bin2hex(random_bytes(6));
    if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Unable to create OAuth refresh contention fixture directory.');
    }

    $database = $directory . '/oauth.sqlite';
    $barrier = $directory . '/start';
    $script = $directory . '/rotate.php';
    $resultA = $directory . '/a.result';
    $resultB = $directory . '/b.result';
    $currentId = str_repeat('A', 32);
    $familyId = str_repeat('F', 43);
    $now = time();
    $expiresAt = $now + 3600;

    $factory = oauth21RefreshConcurrencyFactory($database, 'setup');
    $tables = new AuthTables();
    $runner = new MigrationRunner($factory->connection(), [
        new AuthSchema($tables),
        new AuthOAuthRevisionSchema($tables),
    ]);
    $store = new DBLayerEpicryptRefreshTokenStore(new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([\Infocyph\Foundation\Database\DBLayerFactory::class => $factory]), $tables);

    $child = <<<'PHP'
<?php

declare(strict_types=1);

require $argv[1] . '/vendor/autoload.php';

use Infocyph\DBLayer\DB;
use Infocyph\Epicrypt\Auth\OAuth\RefreshTokenGrant;
use Infocyph\Epicrypt\Auth\OAuth\RefreshTokenRecord;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerAccountStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptRefreshTokenStore;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
use Infocyph\Foundation\Database\DatabaseConnectionResolver;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\Foundation\Tests\Fixtures\AuthContentionFixture;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;

[$database, $barrier, $result, $name, $currentId, $replacementId, $familyId, $now, $expiresAt, $operation] = array_slice($argv, 2);
DB::purge();
$config = new ConfigRepository([
    'database' => [
        'default' => $name,
        'connections' => [$name => ['driver' => 'sqlite', 'database' => $database]],
    ],
]);
$factory = new DBLayerFactory(new DatabaseConnectionResolver($config), RuntimeStateContainer::execution());
$factory->connection()->setQueryTimeoutMs(5000);
$store = new DBLayerEpicryptRefreshTokenStore(new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([\Infocyph\Foundation\Database\DBLayerFactory::class => $factory]), new AuthTables());
$grant = new RefreshTokenGrant(
    authorizationId: 'authorization-1',
    subject: 'account-1',
    clientId: 'oc_concurrent',
    audiences: ['https://api.example.test'],
    scopes: ['profile.read'],
    expiresAt: (int) $expiresAt,
);
$current = new RefreshTokenRecord(
    tokenId: $currentId,
    familyId: $familyId,
    grant: $grant,
    issuedAt: (int) $now - 10,
    idleExpiresAt: (int) $expiresAt - 1,
);
$replacement = new RefreshTokenRecord(
    tokenId: $replacementId,
    familyId: $familyId,
    grant: $grant,
    issuedAt: (int) $now,
    idleExpiresAt: (int) $expiresAt - 1,
);
try {
    if (!touch($result . '.ready')) {
        throw new RuntimeException('Unable to publish OAuth refresh contention readiness.');
    }
    AuthContentionFixture::waitFor($barrier);
    if ($operation === 'account-reset') {
        new DBLayerAccountStore(new RuntimeStateContainer([DBLayerFactory::class => $factory]), new AuthTables())->updatePasswordHash('account-1', 'reset');
        $outcome = 'reset';
    } else {
        $outcome = match ($operation) {
            'create' => $store->create($replacement) ? 'created' : 'conflict',
            'family-revoke' => $store->revokeFamily($currentId, (int) $now) ? 'family_revoked' : 'unknown',
            'authorization-revoke' => 'authorization_' . $store->revokeAuthorization('authorization-1', (int) $now),
            'rotate' => strtolower($store->rotate($current, $replacement, 'oc_concurrent', null, (int) $now)->name),
            default => throw new RuntimeException('Unknown refresh contention operation.'),
        };
    }
    file_put_contents($result, $outcome);
} catch (Throwable $exception) {
    file_put_contents($result, 'error:' . $exception::class . ':' . $exception->getMessage());
    exit(2);
} finally {
    DB::purge();
}
PHP;

    $processA = null;
    $processB = null;
    try {
        $runner->run();
        $services = new RuntimeStateContainer([DBLayerFactory::class => $factory]);
        $accounts = new DBLayerAccountStore($services, $tables);
        $accounts->save(new Account('account-1', 'account@example.test'));
        $authorizations = new DBLayerEpicryptOAuthAuthorizationStore($services, $tables);
        $authorization = new OAuthAuthorizationRecord('authorization-1', 'account-1', 'oc_concurrent', ['profile.read'], ['https://api.example.test'], $now - 20, $expiresAt);
        expect($authorizations->create($authorization))->toBeTrue()
            ->and($authorizations->bindAccountEpoch($authorization, 1, $accounts))->toBeTrue();
        $grant = new RefreshTokenGrant(
            authorizationId: 'authorization-1',
            subject: 'account-1',
            clientId: 'oc_concurrent',
            audiences: ['https://api.example.test'],
            scopes: ['profile.read'],
            expiresAt: $expiresAt,
        );
        if ($scenario !== 'create') {
            expect($store->create(new RefreshTokenRecord(
                tokenId: $currentId,
                familyId: $familyId,
                grant: $grant,
                issuedAt: $now - 10,
                idleExpiresAt: $expiresAt - 1,
            )))->toBeTrue();
        }
        [$operationA, $operationB] = match ($scenario) {
            'create' => ['create', 'create'],
            'family-revoke' => ['rotate', 'family-revoke'],
            'authorization-revoke' => ['rotate', 'authorization-revoke'],
            'account-reset' => ['rotate', 'account-reset'],
            default => ['rotate', 'rotate'],
        };
        DB::purge();
        if (file_put_contents($script, $child) !== strlen($child)) {
            throw new RuntimeException('Unable to write OAuth contention fixture script.');
        }

        $processA = oauth21StartRefreshContentionProcess([
            PHP_BINARY, $script, $root, $database, $barrier, $resultA, 'refresh-a',
            $currentId, str_repeat('B', 32), $familyId, (string) $now, (string) $expiresAt, $operationA,
        ]);
        $processB = oauth21StartRefreshContentionProcess([
            PHP_BINARY, $script, $root, $database, $barrier, $resultB, 'refresh-b',
            $currentId, str_repeat('C', 32), $familyId, (string) $now, (string) $expiresAt, $operationB,
        ]);

        AuthContentionFixture::waitFor($resultA . '.ready');
        AuthContentionFixture::waitFor($resultB . '.ready');
        if (!touch($barrier)) {
            throw new RuntimeException('Unable to release OAuth contention barrier.');
        }
        $exitA = $processA->wait();
        $exitB = $processB->wait();
        $statuses = [
            oauth21ReadRefreshContentionResult($resultA),
            oauth21ReadRefreshContentionResult($resultB),
        ];
        sort($statuses, SORT_STRING);

        $allowedStatuses = match ($scenario) {
            'create' => [['conflict', 'created']],
            'family-revoke' => [['family_revoked', 'revoked'], ['family_revoked', 'rotated']],
            'authorization-revoke' => [['authorization_1', 'revoked'], ['authorization_1', 'rotated']],
            'account-reset' => [['reset', 'revoked'], ['reset', 'rotated']],
            default => [['reused', 'rotated']],
        };
        expect([$exitA, $exitB])->toBe([0, 0])
            ->and(in_array($statuses, $allowedStatuses, true))->toBeTrue();

        $verify = oauth21RefreshConcurrencyFactory($database, 'verify');
        $rows = $verify->connection()->select(
            'SELECT id, rotated_at, revoked_at FROM ' . $tables->oauthRefreshTokens() . ' WHERE family_id = ? ORDER BY id ASC',
            [$familyId],
        );
        $rotated = in_array('rotated', $statuses, true);
        expect($rows)->toHaveCount($rotated ? 2 : 1);
        foreach ($rows as $row) {
            expect(($row['revoked_at'] ?? null) !== null)->toBe(!in_array($scenario, ['create', 'account-reset'], true));
        }

        if ($scenario === 'account-reset') {
            $verificationServices = new RuntimeStateContainer([DBLayerFactory::class => $verify]);
            $owner = new DBLayerAccountStore($verificationServices, $tables);
            $refresh = new DBLayerEpicryptRefreshTokenStore($verificationServices, $tables);
            $predecessor = new RefreshTokenRecord($currentId, $familyId, $grant, $now - 10, $expiresAt - 1);
            $successor = new RefreshTokenRecord(str_repeat('B', 32), $familyId, $grant, $now, $expiresAt - 1);
            expect($owner->findById('account-1')?->securityEpoch())->toBe(2)
                ->and($refresh->inspect($predecessor, $now)->name)->toBe($rotated ? 'CONSUMED' : 'REVOKED')
                ->and($refresh->inspect($successor, $now)->name)->toBe($rotated ? 'REVOKED' : 'INVALID');
        }

        if ($rotated) {
            $current = array_values(array_filter($rows, static fn(array $row): bool => ($row['id'] ?? null) === $currentId))[0] ?? null;
            $replacement = array_values(array_filter($rows, static fn(array $row): bool => ($row['id'] ?? null) !== $currentId))[0] ?? null;
            expect($current)->not->toBeNull()
                ->and($current['rotated_at'] ?? null)->not->toBeNull()
                ->and($replacement)->not->toBeNull()
                ->and($replacement['rotated_at'] ?? null)->toBeNull();
        }
    } finally {
        $processA?->stop();
        $processB?->stop();
        DB::purge();
        oauth21CleanupRefreshContentionFiles([
            $barrier,
            $resultA,
            $resultB,
            $resultA . '.ready',
            $resultB . '.ready',
            $script,
            $database,
            $database . '-shm',
            $database . '-wal',
        ], $directory);
    }
})->with(['replay', 'family-revoke', 'authorization-revoke', 'create', 'account-reset']);

function oauth21RefreshConcurrencyFactory(string $database, string $name): DBLayerFactory
{
    return new DBLayerFactory(new DatabaseConnectionResolver(new ConfigRepository([
        'database' => [
            'default' => $name,
            'connections' => [$name => ['driver' => 'sqlite', 'database' => $database]],
        ],
    ])), RuntimeStateContainer::execution());
}

/**
 * @throws \RuntimeException
 */
function oauth21ReadRefreshContentionResult(string $path): string
{
    $contents = file_get_contents($path);
    if (!is_string($contents)) {
        throw new RuntimeException(sprintf('Unable to read OAuth refresh contention result "%s".', $path));
    }

    return trim($contents);
}

/**
 * @param list<string> $files
 * @throws \RuntimeException
 */
function oauth21CleanupRefreshContentionFiles(array $files, string $directory): void
{
    foreach ($files as $file) {
        if (is_file($file) && !unlink($file)) {
            throw new RuntimeException(sprintf('Unable to remove OAuth refresh contention fixture "%s".', $file));
        }
    }
    if (is_dir($directory) && !rmdir($directory)) {
        throw new RuntimeException(sprintf('Unable to remove OAuth refresh contention directory "%s".', $directory));
    }
}

/**
 * @param list<string> $command
 * @throws \Symfony\Component\Process\Exception\RuntimeException
 * @throws \Symfony\Component\Process\Exception\LogicException
 */
function oauth21StartRefreshContentionProcess(array $command): Process
{
    $process = new Process($command, timeout: 30);
    $process->start();

    return $process;
}
