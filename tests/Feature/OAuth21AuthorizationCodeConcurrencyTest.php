<?php

declare(strict_types=1);

namespace Infocyph;

use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Migration\MigrationRunner;
use Infocyph\Epicrypt\Auth\OAuth\AuthorizationCodeRecord;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationRecord;
use Infocyph\Foundation\Auth\Account\Account;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerAccountStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptOAuthAuthorizationStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptAuthorizationCodeStore;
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

it('serializes authorization-code redemption and account invalidation across independent processes', function (bool $reset): void {
    DB::purge();
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir() . '/foundation-oauth-code-race-' . bin2hex(random_bytes(6));
    if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Unable to create OAuth concurrency fixture directory.');
    }

    $database = $directory . '/oauth.sqlite';
    $barrier = $directory . '/start';
    $script = $directory . '/consume.php';
    $resultA = $directory . '/a.result';
    $resultB = $directory . '/b.result';
    $redirectHash = hash('sha256', 'https://client.example.test/callback');
    $codeHash = str_repeat('A', 32);
    $now = time();

    $config = new ConfigRepository([
        'database' => [
            'default' => 'setup',
            'connections' => ['setup' => ['driver' => 'sqlite', 'database' => $database]],
        ],
    ]);
    $factory = new DBLayerFactory(new DatabaseConnectionResolver($config), RuntimeStateContainer::execution());
    $tables = new AuthTables();
    $connection = $factory->connection();
    $runner = new MigrationRunner($connection, [new AuthSchema($tables), new AuthOAuthRevisionSchema($tables)]);
    $services = new RuntimeStateContainer([DBLayerFactory::class => $factory]);

    $child = <<<'PHP'
<?php

declare(strict_types=1);

require $argv[1] . '/vendor/autoload.php';

use Infocyph\DBLayer\DB;
use Infocyph\Epicrypt\Auth\OAuth\AuthorizationCodeRecord;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerAccountStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptAuthorizationCodeStore;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
use Infocyph\Foundation\Database\DatabaseConnectionResolver;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\Foundation\Tests\Fixtures\AuthContentionFixture;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;

[$database, $barrier, $result, $name, $codeHash, $redirectHash, $now] = array_slice($argv, 2);
DB::purge();
$config = new ConfigRepository([
    'database' => [
        'default' => $name,
        'connections' => [$name => ['driver' => 'sqlite', 'database' => $database]],
    ],
]);
$factory = new DBLayerFactory(new DatabaseConnectionResolver($config), RuntimeStateContainer::execution());
$factory->connection()->setQueryTimeoutMs(5000);
$services = new RuntimeStateContainer([DBLayerFactory::class => $factory]);
$tables = new AuthTables();
try {
    if (!touch($result . '.ready')) {
        throw new RuntimeException('Unable to publish OAuth contention readiness.');
    }
    AuthContentionFixture::waitFor($barrier);
    if ($name === 'reset') {
        new DBLayerAccountStore($services, $tables)->updatePasswordHash('code-owner', 'reset');
        $status = 'reset';
    } else {
        $status = strtolower(new DBLayerEpicryptAuthorizationCodeStore($services, $tables)->consume(
            new AuthorizationCodeRecord($codeHash, 'authorization-1', (int) $now + 300, $redirectHash),
            (int) $now,
        )->name);
    }
    file_put_contents($result, $status);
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
        $accounts = new DBLayerAccountStore($services, $tables);
        $accounts->save(new Account('code-owner', 'code-owner@example.test'));
        $grants = new DBLayerEpicryptOAuthAuthorizationStore($services, $tables);
        $authorization = new OAuthAuthorizationRecord('authorization-1', 'code-owner', 'client', ['profile.read'], ['https://api.example.test'], $now, $now + 3600);
        expect($grants->create($authorization))->toBeTrue()
            ->and($grants->bindAccountEpoch($authorization, 1, $accounts))->toBeTrue();
        $store = new DBLayerEpicryptAuthorizationCodeStore($services, $tables);
        expect($store->create(new AuthorizationCodeRecord($codeHash, 'authorization-1', $now + 300, $redirectHash)))->toBeTrue();
        DB::purge();
        if (file_put_contents($script, $child) !== strlen($child)) {
            throw new RuntimeException('Unable to write OAuth contention fixture script.');
        }

        $processA = oauth21StartContentionProcess([
            PHP_BINARY, $script, $root, $database, $barrier, $resultA, 'contender-a',
            $codeHash, $redirectHash, (string) $now,
        ]);
        $processB = oauth21StartContentionProcess([
            PHP_BINARY, $script, $root, $database, $barrier, $resultB, $reset ? 'reset' : 'contender-b',
            $codeHash, $redirectHash, (string) $now,
        ]);

        AuthContentionFixture::waitFor($resultA . '.ready');
        AuthContentionFixture::waitFor($resultB . '.ready');
        if (!touch($barrier)) {
            throw new RuntimeException('Unable to release OAuth contention barrier.');
        }
        $exitA = $processA->wait();
        $exitB = $processB->wait();
        $statuses = [
            oauth21ReadContentionResult($resultA),
            oauth21ReadContentionResult($resultB),
        ];
        sort($statuses, SORT_STRING);

        $allowed = $reset ? [['consumed', 'reset'], ['invalid', 'reset']] : [['consumed', 'replayed']];
        expect([$exitA, $exitB])->toBe([0, 0])
            ->and(in_array($statuses, $allowed, true))->toBeTrue();

        $verify = new DBLayerFactory(new DatabaseConnectionResolver(new ConfigRepository([
            'database' => [
                'default' => 'verify',
                'connections' => ['verify' => ['driver' => 'sqlite', 'database' => $database]],
            ],
        ])), RuntimeStateContainer::execution());
        $rows = $verify->connection()->table($tables->oauthAuthorizationCodeStates())
            ->select('consumed_at')
            ->where('id', '=', $codeHash)
            ->get();
        expect($rows)->toHaveCount(1)
            ->and(($rows[0]['consumed_at'] ?? null) !== null)->toBe(in_array('consumed', $statuses, true));

        if ($reset) {
            $verificationServices = new RuntimeStateContainer([DBLayerFactory::class => $verify]);
            $owner = new DBLayerAccountStore($verificationServices, $tables);
            $codes = new DBLayerEpicryptAuthorizationCodeStore($verificationServices, $tables);
            expect($owner->findById('code-owner')?->securityEpoch())->toBe(2)
                ->and($codes->consume(new AuthorizationCodeRecord($codeHash, 'authorization-1', $now + 300, $redirectHash), $now)->name)->toBe('INVALID');
        }
    } finally {
        $processA?->stop();
        $processB?->stop();
        DB::purge();
        oauth21CleanupContentionFiles([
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
})->with([false, true]);

/**
 * @throws \RuntimeException
 */
function oauth21ReadContentionResult(string $path): string
{
    $contents = file_get_contents($path);
    if (!is_string($contents)) {
        throw new RuntimeException(sprintf('Unable to read OAuth contention result "%s".', $path));
    }

    return trim($contents);
}

/**
 * @param list<string> $files
 * @throws \RuntimeException
 */
function oauth21CleanupContentionFiles(array $files, string $directory): void
{
    foreach ($files as $file) {
        if (is_file($file) && !unlink($file)) {
            throw new RuntimeException(sprintf('Unable to remove OAuth contention fixture "%s".', $file));
        }
    }
    if (is_dir($directory) && !rmdir($directory)) {
        throw new RuntimeException(sprintf('Unable to remove OAuth contention directory "%s".', $directory));
    }
}

/**
 * @param list<string> $command
 * @throws \Symfony\Component\Process\Exception\RuntimeException
 * @throws \Symfony\Component\Process\Exception\LogicException
 */
function oauth21StartContentionProcess(array $command): Process
{
    $process = new Process($command, timeout: 30);
    $process->start();

    return $process;
}
