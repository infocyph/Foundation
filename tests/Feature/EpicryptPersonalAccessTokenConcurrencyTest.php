<?php

declare(strict_types=1);

namespace Infocyph;

use Infocyph\DBLayer\Migration\MigrationRunner;
use Infocyph\Foundation\Database\AuthSchema\AuthPersonalAccessTokenSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthSchema;
use Infocyph\Foundation\Auth\Account\Account;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerAccountStore;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerEpicryptPersonalAccessTokenStore;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
use Infocyph\Foundation\Tests\Fixtures\PatConcurrentWorker;
use RuntimeException;

it('serializes PAT issue against concurrent revoke-all for the same subject', function (): void {
    $root = sys_get_temp_dir() . '/foundation-pat-race-' . bin2hex(random_bytes(6));
    mkdir($root, 0700, true);
    $database = $root . '/pat.sqlite';
    $start = $root . '/start';

    try {
        $dbFactory = PatConcurrentWorker::factory($database);
        $tables = new AuthTables();
        $services = new RuntimeStateContainer([DBLayerFactory::class => $dbFactory]);
        $store = new DBLayerEpicryptPersonalAccessTokenStore($services, $tables);
        $accounts = new DBLayerAccountStore($services, $tables);
        new MigrationRunner(
            $dbFactory->connection(),
            [new AuthSchema($tables), new AuthPersonalAccessTokenSchema($tables)],
        )->run();

        expect($accounts->createIfAbsent(new Account('account-1', 'pat@example.test')))->toBeTrue();

        // Establish the subject serialization row before the concurrent operations.
        // The race under test is issue() versus revokeAll(), not first-use row creation.
        expect($store->revokeAll('account-1', 1_699_999_999))->toBe(0);

        foundationPatRaceWorkers($database, $start, ['issue', 'revoke']);

        $record = $store->listForSubject('account-1')[0] ?? null;
        if ($record === null) {
            throw new RuntimeException('Concurrent PAT record was not found.');
        }

        $row = $dbFactory->connection()->select(
            sprintf('SELECT revision FROM %s WHERE subject_hash = ?', $tables->personalAccessTokenSubjects()),
            [hash('sha3-256', "foundation.personal-access-token.subject\0account-1")],
        )[0] ?? null;
        if (!is_array($row) || !is_numeric($row['revision'] ?? null)) {
            throw new \UnexpectedValueException('Concurrent PAT subject revision must be numeric.');
        }
        expect((int) ($row['revision']))->toBe(3)
            ->and($record->revokedAt === null || $record->revokedAt === 1_700_000_100)->toBeTrue();

        $id = 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB';
        $exact = new \Infocyph\Epicrypt\Auth\Personal\PersonalAccessTokenRecord(
            tokenId: $id, subject: 'account-1', name: 'exact', abilities: ['orders.read'],
            createdAt: 1_700_000_101, expiresAt: 1_700_003_600,
        );
        expect($store->create($exact))->toBeTrue()
            ->and($store->bindAccountEpoch($exact, 1, $accounts))->toBeTrue()
            ->and($store->find(strtolower($id)))->toBeNull()
            ->and($store->touch(strtolower($id), 'account-1', 1_700_000_200, 0))->toBeNull()
            ->and($store->revoke(strtolower($id), 'account-1', 1_700_000_200))->toBeNull()
            ->and($store->lastUsedAt($id, 'account-1'))->toBeNull()
            ->and($store->touch($id, 'ACCOUNT-1', 1_700_000_200, 0))->toBeNull()
            ->and($store->touch($id, 'account-1', 1_700_000_200, 0))->toBe(1_700_000_200)
            ->and($store->touch($id, 'account-1', 1_700_000_199, 0))->toBe(1_700_000_200)
            ->and($store->find($id)?->revokedAt)->toBeNull()
            ->and($store->revoke($id, 'account-1', 1_700_000_201)?->revokedAt)->toBe(1_700_000_201);

        $epochRecord = PatConcurrentWorker::epochRecord();
        expect($store->create($epochRecord))->toBeTrue();
        $results = foundationPatRaceWorkers($database, $start . '-epoch', ['bind', 'reset']);
        $bound = $results['bind'] ?? '';
        expect($bound)->toBeIn(['0', '1'])
            ->and($accounts->findById('account-1')?->securityEpoch())->toBe(2)
            ->and($store->find($epochRecord->tokenId))->toBeNull()
            ->and($store->touch($epochRecord->tokenId, 'account-1', 1_700_000_300, 0))->toBeNull()
            ->and($store->bindAccountEpoch($epochRecord, 1, $accounts))->toBeFalse();
        $epochRow = $dbFactory->connection()->table($tables->personalAccessTokens())
            ->where('token_id', '=', $epochRecord->tokenId)->first();
        expect($epochRow['security_epoch'] ?? null)->toEqual($bound === '1' ? 1 : 0);
    } finally {
        $files = glob($root . '/*');
        if ($files === false) {
            throw new RuntimeException('Unable to list PAT concurrency fixture files.');
        }
        foreach ($files as $path) {
            is_file($path) && unlink($path);
        }
        is_dir($root) && rmdir($root);
    }
});

/**
 * @param list<string> $operations
 * @return array<string,string>
 * @throws RuntimeException
 */
function foundationPatRaceWorkers(string $database, string $start, array $operations): array
{
    $commands = [];
    foreach ($operations as $operation) {
        $pipes = [];
        $process = proc_open(
            [
                PHP_BINARY,
                '-r',
                'require "vendor/autoload.php"; exit(\\Infocyph\\Foundation\\Tests\\Fixtures\\PatConcurrentWorker::run($argv[1], $argv[2], $argv[3]));',
                $database,
                $start,
                $operation,
            ],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            dirname(__DIR__, 2),
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start PAT concurrency worker.');
        }
        $commands[$operation] = [$process, $pipes];
    }

    touch($start);
    $results = [];
    foreach ($commands as $operation => [$process, $pipes]) {
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        if ($stdout === false || $stderr === false) {
            throw new RuntimeException('Unable to read PAT concurrency worker output.');
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            throw new RuntimeException(trim($stdout . $stderr) ?: sprintf(
                'PAT concurrency worker exited with code %d without diagnostics.',
                $exitCode,
            ));
        }
        $results[$operation] = trim($stdout);
    }

    return $results;
}
