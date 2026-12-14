<?php

declare(strict_types=1);

namespace Infocyph;

use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Migration\MigrationRunner;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptOAuthAuthorizationStore;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationRecord;
use Infocyph\Foundation\Auth\Account\Account;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerAccountStore;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Database\AuthSchema\AuthOAuthRevisionSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
use Infocyph\Foundation\Database\DatabaseConnectionResolver;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;
use RuntimeException;
use Symfony\Component\Process\Process;

it('persists access and authorization revocation across fresh processes without cache state', function (): void {
    DB::purge();
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir() . '/foundation-oauth-durable-revocation-' . bin2hex(random_bytes(6));
    if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Unable to create OAuth durable-revocation fixture directory.');
    }

    $database = $directory . '/oauth.sqlite';
    $writer = $directory . '/writer.php';
    $reader = $directory . '/reader.php';
    $result = $directory . '/result.json';
    $now = time();
    $tokenId = 'access-token-id-durable';
    $authorizationId = 'authorization-durable';
    $tables = new AuthTables();
    $factory = oauth21DurableRevocationFactory($database, 'setup');
    $runner = new MigrationRunner($factory->connection(), [new AuthSchema($tables), new AuthOAuthRevisionSchema($tables)]);
    $authorizations = new DBLayerEpicryptOAuthAuthorizationStore(new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([\Infocyph\Foundation\Database\DBLayerFactory::class => $factory]), $tables);

    $writerScript = <<<'PHP'
<?php

declare(strict_types=1);

require $argv[1] . '/vendor/autoload.php';

use Infocyph\DBLayer\DB;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptAccessTokenStatusStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptOAuthAuthorizationStore;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAccessTokenStatusRecord;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
use Infocyph\Foundation\Database\DatabaseConnectionResolver;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;

[$database, $tokenId, $authorizationId, $now] = array_slice($argv, 2);
DB::purge();
$config = new ConfigRepository([
    'database' => [
        'default' => 'writer',
        'connections' => ['writer' => ['driver' => 'sqlite', 'database' => $database]],
    ],
]);
$factory = new DBLayerFactory(new DatabaseConnectionResolver($config), RuntimeStateContainer::execution());
$tables = new AuthTables();
$access = new DBLayerEpicryptAccessTokenStatusStore(new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([\Infocyph\Foundation\Database\DBLayerFactory::class => $factory]), $tables);
$authorizations = new DBLayerEpicryptOAuthAuthorizationStore(new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([\Infocyph\Foundation\Database\DBLayerFactory::class => $factory]), $tables);
if (!$access->create(new OAuthAccessTokenStatusRecord(
    issuer: 'https://issuer.example.test',
    tokenId: $tokenId,
    subject: 'account-1',
    clientId: 'oc_durable',
    expiresAt: (int) $now + 3600,
    authorizationId: $authorizationId,
))) {
    exit(4);
}
if ($access->revoke('https://issuer.example.test', $tokenId, (int) $now)?->revokedAt !== (int) $now) {
    exit(5);
}
if ($authorizations->revoke($authorizationId, (int) $now)?->revokedAt !== (int) $now) {
    exit(3);
}
DB::purge();
PHP;

    $readerScript = <<<'PHP'
<?php

declare(strict_types=1);

require $argv[1] . '/vendor/autoload.php';

use Infocyph\DBLayer\DB;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptAccessTokenStatusStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptOAuthAuthorizationStore;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
use Infocyph\Foundation\Database\DatabaseConnectionResolver;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;

[$database, $tokenId, $authorizationId, $now, $result] = array_slice($argv, 2);
DB::purge();
$config = new ConfigRepository([
    'database' => [
        'default' => 'reader',
        'connections' => ['reader' => ['driver' => 'sqlite', 'database' => $database]],
    ],
]);
$factory = new DBLayerFactory(new DatabaseConnectionResolver($config), RuntimeStateContainer::execution());
$tables = new AuthTables();
$access = new DBLayerEpicryptAccessTokenStatusStore(new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([\Infocyph\Foundation\Database\DBLayerFactory::class => $factory]), $tables);
$authorization = new DBLayerEpicryptOAuthAuthorizationStore(new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([\Infocyph\Foundation\Database\DBLayerFactory::class => $factory]), $tables)->find($authorizationId);
file_put_contents($result, json_encode([
    'access_revoked' => $access->find('https://issuer.example.test', $tokenId)?->revokedAt === (int) $now,
    'authorization_revoked_at' => $authorization?->revokedAt,
], JSON_THROW_ON_ERROR));
DB::purge();
PHP;

    try {
        $runner->run();
        $accounts = new DBLayerAccountStore(new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([DBLayerFactory::class => $factory]), $tables);
        $accounts->save(new Account('account-1', 'account@example.test'));
        $authorization = new OAuthAuthorizationRecord(
            authorizationId: $authorizationId,
            subject: 'account-1',
            clientId: 'oc_durable',
            scopes: ['profile.read'],
            audiences: ['https://api.example.test'],
            authorizedAt: $now - 10,
            expiresAt: $now + 3600,
        );
        expect($authorizations->create($authorization))->toBeTrue()
            ->and($authorizations->bindAccountEpoch($authorization, 1, $accounts))->toBeTrue();
        DB::purge();
        if (file_put_contents($writer, $writerScript) !== strlen($writerScript)
            || file_put_contents($reader, $readerScript) !== strlen($readerScript)) {
            throw new RuntimeException('Unable to write OAuth durable-revocation fixture scripts.');
        }

        $writerExit = oauth21RunDurableRevocationProcess([
            PHP_BINARY, $writer, $root, $database, $tokenId, $authorizationId, (string) $now,
        ]);
        expect($writerExit)->toBe(0);

        $readerExit = oauth21RunDurableRevocationProcess([
            PHP_BINARY, $reader, $root, $database, $tokenId, $authorizationId, (string) $now, $result,
        ]);
        expect($readerExit)->toBe(0);

        $payload = json_decode((string) file_get_contents($result), true, flags: JSON_THROW_ON_ERROR);
        expect($payload)->toBe([
            'access_revoked' => true,
            'authorization_revoked_at' => $now,
        ]);
    } finally {
        DB::purge();
        oauth21CleanupDurableRevocationFiles([
            $writer,
            $reader,
            $result,
            $database,
            $database . '-shm',
            $database . '-wal',
        ], $directory);
    }
});

function oauth21DurableRevocationFactory(string $database, string $name): DBLayerFactory
{
    return new DBLayerFactory(new DatabaseConnectionResolver(new ConfigRepository([
        'database' => [
            'default' => $name,
            'connections' => [$name => ['driver' => 'sqlite', 'database' => $database]],
        ],
    ])), RuntimeStateContainer::execution());
}

/**
 * @param list<string> $files
 * @throws \RuntimeException
 */
function oauth21CleanupDurableRevocationFiles(array $files, string $directory): void
{
    foreach ($files as $file) {
        if (is_file($file) && !unlink($file)) {
            throw new RuntimeException(sprintf('Unable to remove OAuth durable-revocation fixture "%s".', $file));
        }
    }
    if (is_dir($directory) && !rmdir($directory)) {
        throw new RuntimeException(sprintf('Unable to remove OAuth durable-revocation directory "%s".', $directory));
    }
}

/**
 * @param list<string> $command
 * @throws \Symfony\Component\Process\Exception\RuntimeException
 * @throws \Symfony\Component\Process\Exception\LogicException
 */
function oauth21RunDurableRevocationProcess(array $command): int
{
    $process = new Process($command, timeout: 30);

    return $process->run();
}
