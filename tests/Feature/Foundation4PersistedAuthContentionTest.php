<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Tests\Feature;

use FilesystemIterator;
use Infocyph\DBLayer\Migration\MigrationRunner;
use Infocyph\DBLayer\Schema\SchemaManager;
use Infocyph\Epicrypt\Auth\OAuth\AuthorizationCodeConsumeStatus;
use Infocyph\Epicrypt\Auth\OAuth\AuthorizationCodeRecord;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAccessTokenStatusRecord;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationRecord;
use Infocyph\Epicrypt\Auth\OAuth\RefreshTokenGrant;
use Infocyph\Epicrypt\Auth\OAuth\RefreshTokenInspectionStatus;
use Infocyph\Epicrypt\Auth\OAuth\RefreshTokenRecord;
use Infocyph\Epicrypt\Auth\OAuth\RefreshTokenRotationStatus;
use Infocyph\Epicrypt\Auth\Personal\PersonalAccessTokenRecord;
use Infocyph\Foundation\Auth\Account\Account;

use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerAccountStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerEpicryptPersonalAccessTokenStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerGrantStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerMfaFactorStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerPasskeyCredentialStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerPermissionStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerRoleStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptAccessTokenStatusStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptAuthorizationCodeStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptJwtReplayStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptOAuthAuthorizationStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptRefreshTokenStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerOAuthClientStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerOAuthConsentStore;
use Infocyph\Foundation\Auth\Authentication\EmailVerification\EmailDestinationChanged;
use Infocyph\Foundation\Auth\Authentication\EmailVerification\EmailVerificationRequest;
use Infocyph\Foundation\Auth\Authentication\PasswordReset\PasswordResetRequest;
use Infocyph\Foundation\Auth\Authentication\Session\AuthSession;
use Infocyph\Foundation\Auth\Authorization\Gate\PermissionAuthorizer;
use Infocyph\Foundation\Auth\Authorization\Grant\GrantResolver;
use Infocyph\Foundation\Auth\Authorization\Permission\Permission;
use Infocyph\Foundation\Auth\Authorization\Role\Role;
use Infocyph\Foundation\Auth\Mfa\MfaFactor;
use Infocyph\Foundation\Auth\OAuth\Authorization\AuthorizationRequest;
use Infocyph\Foundation\Auth\OAuth\Client\OAuthClient;
use Infocyph\Foundation\Auth\OAuth\Consent\ConsentManager;
use Infocyph\Foundation\Auth\OAuth\Scope\OAuthScopeResolver;
use Infocyph\Foundation\Auth\OAuth\Value\OAuthClientAuthenticationMethod;
use Infocyph\Foundation\Auth\OAuth\Value\OAuthClientType;
use Infocyph\Foundation\Auth\OAuth\Value\OAuthGrantType;
use Infocyph\Foundation\Auth\Passkey\PasskeyCredential;
use Infocyph\Foundation\Auth\Principal\Principal;
use Infocyph\Foundation\Auth\Support\SystemClock;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Database\AuthSchema\AuthOAuthRevisionSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthPersonalAccessTokenSchema;
use Infocyph\Foundation\Database\AuthSchema\AuthSchema;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\Foundation\Tests\Fixtures\AuthContentionFixture;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * @return array<string, mixed>
 * @throws \RuntimeException
 */
function persistedAuthConnection(string $driver, string $directory): array
{
    if ($driver === 'sqlite') {
        return ['driver' => 'sqlite', 'database' => $directory . '/auth.sqlite', 'options' => [PDO::ATTR_TIMEOUT => 10], 'security' => ['max_param_bytes' => 16_384]];
    }
    $key = match ($driver) {
        'mysql' => 'MYSQL',
        'mariadb' => 'MARIADB',
        'pgsql' => 'POSTGRES',
        'mssql' => 'MSSQL',
        default => throw new RuntimeException('Unsupported contention database driver.'),
    };
    $scheme = match ($driver) {
        'mariadb' => 'mysql',
        'mssql' => 'sqlsrv',
        default => $driver,
    };
    $dsn = getenv('IC_' . $key . ($driver === 'mssql' ? '_PRIMARY_DSN' : '_DSN'));
    if (!is_string($dsn) || !str_starts_with($dsn, $scheme . ':')) {
        throw new RuntimeException('Persisted auth contention requires IC_' . $key . '_DSN.');
    }
    $parts = [];
    foreach (explode(';', substr($dsn, strlen($scheme) + 1)) as $piece) {
        $separator = strpos($piece, '=');
        if ($separator !== false) {
            $parts[strtolower(substr($piece, 0, $separator))] = substr($piece, $separator + 1);
        }
    }

    if ($driver === 'mssql') {
        return persistedAuthSqlServerConnection($parts);
    }

    return [
        'driver' => $driver,
        'security' => ['max_param_bytes' => 16_384],
        'host' => $parts['host'] ?? '127.0.0.1',
        'port' => (int) ($parts['port'] ?? ($driver === 'pgsql' ? 5432 : 3306)),
        'database' => $parts['dbname'] ?? throw new RuntimeException('Missing contention database.'),
        'username' => getenv('IC_' . $key . '_USER'),
        'password' => getenv('IC_' . $key . '_PASSWORD'),
    ];
}

/**
 * @param array<string, string> $parts
 * @return array<string, mixed>
 * @throws \RuntimeException
 * @throws \PDOException
 */
function persistedAuthSqlServerConnection(array $parts): array
{
    $server = explode(',', $parts['server'] ?? '127.0.0.1,1433', 2);
    $database = $parts['database'] ?? '';
    $username = getenv('IC_MSSQL_USER');
    $password = getenv('IC_MSSQL_PASSWORD');
    if (preg_match('/\A[A-Za-z][A-Za-z0-9_]{0,63}\z/D', $database) !== 1 || !is_string($username) || !is_string($password)) {
        throw new RuntimeException('Missing or invalid SQL Server contention service configuration.');
    }

    // PHPForge's standalone service starts with system databases only.
    // Provision the configured test database before running schema migrations.
    $pdo = new PDO(
        'sqlsrv:Server=' . implode(',', $server) . ';Database=master;TrustServerCertificate=1',
        $username,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $pdo->exec("IF DB_ID(N'{$database}') IS NULL CREATE DATABASE [{$database}]");

    return [
        'driver' => 'mssql',
        'host' => $server[0],
        'port' => (int) ($server[1] ?? 1433),
        'database' => $database,
        'username' => $username,
        'password' => $password,
        'encrypt' => true,
        'trust_server_certificate' => true,
        'security' => ['max_param_bytes' => 16_384],
    ];
}

/**
 * @return array{resource, resource, resource}
 * @throws \RuntimeException
 */
function startPersistedAuthWorker(string $directory, string $kind, string $worker, int $now): array
{
    $process = proc_open([
        PHP_BINARY, dirname(__DIR__) . '/Fixtures/auth_contention_worker.php', $directory, $kind, $worker, (string) $now,
    ], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start independent auth process.');
    }
    fclose($pipes[0]);

    return [$process, $pipes[1], $pipes[2]];
}

/**
 * @param array<int,array{resource,resource,resource}> $processes
 * @throws \RuntimeException
 */
function finishPersistedAuthEpochWorkers(array &$processes): void
{
    foreach ($processes as $index => [$process, $stdout, $stderr]) {
        $output = stream_get_contents($stdout);
        $error = stream_get_contents($stderr);
        fclose($stdout);
        fclose($stderr);
        $exit = proc_close($process);
        unset($processes[$index]);
        if ($output === false || $error === false || $exit !== 0) {
            throw new RuntimeException('Auth epoch worker failed: ' . ($error === false ? '' : $error) . ($output === false ? '' : $output));
        }
    }
}

/** @throws \UnexpectedValueException|\JsonException */
function persistedAuthEpochResult(string $directory, string $worker): bool
{
    $outcome = json_decode((string) file_get_contents($directory . '/result-' . $worker), true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($outcome) || !is_bool($outcome['changed'] ?? null)) {
        throw new \UnexpectedValueException('Auth epoch worker result is malformed.');
    }

    return $outcome['changed'];
}

/**
 * @throws \RuntimeException
 * @throws \UnexpectedValueException
 * @throws \JsonException
 */
function runPersistedAuthEpochRace(string $directory, string $kind): bool
{
    $processes = [];
    try {
        foreach (['first', 'second'] as $worker) {
            $processes[] = startPersistedAuthWorker($directory, $kind, $worker, time());
        }
        AuthContentionFixture::waitFor($directory . '/ready-first');
        AuthContentionFixture::waitFor($directory . '/ready-second');
        touch($directory . '/start');
        finishPersistedAuthEpochWorkers($processes);
        $first = persistedAuthEpochResult($directory, 'first');
        $second = persistedAuthEpochResult($directory, 'second');
        if (in_array($kind, ['reset-epoch', 'email-epoch', 'verification-reset-epoch', 'mfa-enroll-claim'], true) ? $first === $second : !$second) {
            throw new \UnexpectedValueException('Auth epoch worker outcome violates the transition contract.');
        }

        return $first;
    } finally {
        foreach ($processes as [$process, $stdout, $stderr]) {
            proc_terminate($process);
            fclose($stdout);
            fclose($stderr);
            proc_close($process);
        }
        foreach (['ready-first', 'ready-second', 'result-first', 'result-second', 'start', 'done-first', 'done-second'] as $name) {
            $path = $directory . '/' . $name;
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}

it('commits one persisted auth transition across independent competing processes', function (string $driver): void {
    $directory = sys_get_temp_dir() . '/foundation-auth-process-' . bin2hex(random_bytes(6));
    mkdir($directory, 0700);
    $configuration = persistedAuthConnection($driver, $directory);
    file_put_contents($directory . '/connection.json', json_encode($configuration, JSON_THROW_ON_ERROR));
    $fixture = new AuthContentionFixture($configuration);
    $db = $fixture->factory->connection();
    $schema = new SchemaManager($db);
    $runner = new MigrationRunner($db, [new AuthSchema($fixture->tables), new \Infocyph\Foundation\Database\AuthSchema\AuthLockoutBudgetSchema($fixture->tables)], table: 'foundation_auth_contention_migrations');
    $created = false;
    $processes = [];
    $now = time();

    try {
        // Never repurpose or remove an application's pre-existing auth schema.
        expect($schema->hasTable($fixture->tables->accounts()))->toBeFalse();
        $created = true;
        $runner->run();
        $db->table($fixture->tables->accounts())->insert([
            'id' => 'owner', 'identifier' => 'owner@example.test', 'status' => 'active', 'password_hash' => 'before',
        ]);
        foreach (['reset', 'email', 'refresh', 'remember', 'session', 'passkey'] as $kind) {
            $record = match ($kind) {
                'reset' => new PasswordResetRequest('source', 'owner', $now, $now + 300),
                'email' => new EmailVerificationRequest('source', 'owner', 'owner@example.test', $now, $now + 300),
                'refresh' => AuthContentionFixture::token('refresh', 'source', $now),
                'remember' => AuthContentionFixture::token('remember', 'source', $now),
                'session' => new AuthSession('source', 'owner', null, $now, $now, $now + 300, securityEpoch: 1),
                'passkey' => new PasskeyCredential('source', 'owner', 'credential', null, 'key', 0, [], $now),
            };
            match (true) {
                $record instanceof AuthSession => $fixture->store('session')->create($record),
                $record instanceof PasswordResetRequest => $fixture->store('reset')->save($record),
                $record instanceof EmailVerificationRequest => $fixture->store('email')->save($record),
                $record instanceof \Infocyph\Foundation\Auth\Authentication\TokenAuth\RefreshTokenRecord => $fixture->store('refresh')->save($record),
                $record instanceof \Infocyph\Foundation\Auth\Authentication\RememberMe\RememberTokenRecord => $fixture->store('remember')->save($record),
                $record instanceof PasskeyCredential => $fixture->store('passkey')->save($record),
            };
            if ($record instanceof \Infocyph\Foundation\Auth\Authentication\TokenAuth\RefreshTokenRecord) {
                $refresh = $fixture->store('refresh');
                $wrongCase = new \Infocyph\Foundation\Auth\Authentication\TokenAuth\RefreshTokenRecord(
                    $record->tokenHash, null, null, 'SOURCE', 'owner', 'family', $now, $now + 300,
                );
                expect($refresh->find('SOURCE'))->toBeNull()
                    ->and($refresh->rotateIfActive($wrongCase, AuthContentionFixture::token('refresh', 'wrong-case', $now)))->toBeFalse()
                    ->and($refresh->find('source')?->rotatedAt)->toBeNull();
                $refresh->revokeFamily('FAMILY');
                expect($refresh->wasFamilyRevoked('FAMILY'))->toBeFalse()
                    ->and($refresh->find('source')?->isRevoked())->toBeFalse();
            }
            if ($record instanceof \Infocyph\Foundation\Auth\Authentication\RememberMe\RememberTokenRecord) {
                $remember = $fixture->store('remember');
                $rememberAccounts = new DBLayerAccountStore(new RuntimeStateContainer([DBLayerFactory::class => $fixture->factory]), $fixture->tables);
                $wrongCaseRemember = new \Infocyph\Foundation\Auth\Authentication\RememberMe\RememberTokenRecord(
                    'device', 'source', $record->verifierHash, 'SOURCE', 'owner', 'family', $now, $now + 300, securityEpoch: 1,
                );
                expect($remember->find('SOURCE'))->toBeNull()
                    ->and($remember->findBySelector('SOURCE'))->toBeNull()
                    ->and($remember->rotateIfActive($wrongCaseRemember, AuthContentionFixture::token('remember', 'wrong-case', $now)))->toBeFalse()
                    ->and($remember->find('source')?->rotatedAt)->toBeNull();
                $remember->revokeFamily('FAMILY');
                expect($remember->markUsed($wrongCaseRemember, $now + 10, $rememberAccounts))->toBeNull();
                expect($remember->wasFamilyRevoked('FAMILY'))->toBeFalse()
                    ->and($remember->find('source')?->isRevoked())->toBeFalse()
                    ->and($remember->find('source')?->lastUsedAt)->toBeNull();
                expect($remember->markUsed($record, $now, $rememberAccounts)?->lastUsedAt)->toBe($now)
                    ->and($remember->markUsed($record, $now - 1, $rememberAccounts)?->lastUsedAt)->toBe($now);
                expect($remember->find('source')?->lastUsedAt)->toBe($now);
            }
            foreach (['first', 'second'] as $worker) {
                $processes[] = startPersistedAuthWorker($directory, $kind, $worker, $now);
            }
            AuthContentionFixture::waitFor($directory . '/ready-first');
            AuthContentionFixture::waitFor($directory . '/ready-second');
            touch($directory . '/start');
            $results = [];
            foreach ($processes as $index => [$process, $stdout, $stderr]) {
                $output = stream_get_contents($stdout);
                $error = stream_get_contents($stderr);
                fclose($stdout);
                fclose($stderr);
                $exit = proc_close($process);
                unset($processes[$index]);
                $resultPath = $directory . '/result-' . ($index === 0 ? 'first' : 'second');
                $diagnostic = is_file($resultPath) ? file_get_contents($resultPath) : '';
                if ($output === false || $error === false || $diagnostic === false) {
                    throw new RuntimeException('Unable to read persisted-auth worker diagnostics.');
                }
                if ($exit !== 0) {
                    throw new RuntimeException($kind . ': ' . $error . $output . $diagnostic);
                }
                expect($exit)->toBe(0);
            }
            $processes = [];
            foreach (['first', 'second'] as $worker) {
                $outcome = json_decode((string) file_get_contents($directory . '/result-' . $worker), true, flags: JSON_THROW_ON_ERROR);
                if (!is_array($outcome) || !is_bool($outcome['changed'] ?? null)) {
                    throw new \UnexpectedValueException('Persisted authentication worker result is malformed.');
                }
                $results[$worker] = $outcome['changed'];
            }
            expect(array_sum($results))->toBe(1, $driver . ':' . $kind);
            $winner = array_search(true, $results, true);
            if ($kind === 'reset' || $kind === 'email') {
                expect($db->table($fixture->tables->accounts())->where('id', '=', 'owner')->value('password_hash'))->toBe($winner);
            } elseif ($kind === 'passkey') {
                expect($fixture->store('passkey')->findByCredentialId('credential'))->toBeNull();
            } else {
                expect($fixture->store($kind)->find((string) $winner))->not->toBeNull();
            }
            foreach (new FilesystemIterator($directory) as $file) {
                if (!$file instanceof \SplFileInfo) {
                    throw new \UnexpectedValueException('Unexpected authentication contention fixture entry.');
                }
                if (str_starts_with($file->getFilename(), 'ready-') || str_starts_with($file->getFilename(), 'result-') || $file->getFilename() === 'start') {
                    unlink($file->getPathname());
                }
            }
        }

        // Race a successor rotation against revocation of the entire family.
        // Both orders must end with every family member revoked.
        foreach (['refresh', 'remember'] as $kind) {
            $store = $kind === 'refresh' ? $fixture->store('refresh') : $fixture->store('remember');
            $tokenTable = $kind === 'refresh' ? $fixture->tables->refreshTokens() : $fixture->tables->rememberTokens();
            if ($kind === 'refresh') {
                $fixture->store('refresh')->save(AuthContentionFixture::token('refresh', 'family-source', $now, 'revocation-race'));
            } else {
                $fixture->store('remember')->save(AuthContentionFixture::token('remember', 'family-source', $now, 'revocation-race'));
            }

            foreach (['first', 'second'] as $worker) {
                $processes[] = startPersistedAuthWorker($directory, $kind . '-family', $worker, $now);
            }
            AuthContentionFixture::waitFor($directory . '/ready-first');
            AuthContentionFixture::waitFor($directory . '/ready-second');
            touch($directory . '/start');
            foreach ($processes as $index => [$process, $stdout, $stderr]) {
                $output = stream_get_contents($stdout);
                $error = stream_get_contents($stderr);
                fclose($stdout);
                fclose($stderr);
                $exit = proc_close($process);
                unset($processes[$index]);
                if ($output === false || $error === false) {
                    throw new RuntimeException('Unable to read family contention worker diagnostics.');
                }
                if ($exit !== 0) {
                    throw new RuntimeException('Family contention worker failed: ' . $kind . ' ' . $error . $output);
                }
            }
            $processes = [];
            $rotation = json_decode((string) file_get_contents($directory . '/result-first'), true, flags: JSON_THROW_ON_ERROR);
            $revocation = json_decode((string) file_get_contents($directory . '/result-second'), true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($rotation) || !is_bool($rotation['changed'] ?? null)) {
                throw new RuntimeException('Malformed family rotation result.');
            }
            expect($revocation)->toBe(['changed' => true])
                ->and($store->wasFamilyRevoked('revocation-race'))->toBeTrue()
                ->and($store->find('family-source')?->isRevoked())->toBeTrue()
                ->and($db->table($tokenTable)->where('family_id', '=', 'revocation-race')->whereNull('revoked_at')->count())->toBe(0)
                ->and($db->table($tokenTable)->where('family_id', '=', 'revocation-race')->count())->toBe($rotation['changed'] ? 2 : 1);
            if ($rotation['changed']) {
                expect($store->find('family-first')?->isRevoked())->toBeTrue();
            }
            foreach (['ready-first', 'ready-second', 'result-first', 'result-second', 'start'] as $signal) {
                unlink($directory . '/' . $signal);
            }
        }

        // The child has already read the source when another connection revokes it.
        $sessions = $fixture->store('session');
        $sessionAccounts = new DBLayerAccountStore(new RuntimeStateContainer([DBLayerFactory::class => $fixture->factory]), $fixture->tables);
        $sessions->create(new AuthSession('source', 'owner', null, $now, $now, $now + 300, securityEpoch: 1));
        expect($sessions->find('SOURCE'))->toBeNull()
            ->and($sessions->rotate(
                new AuthSession('SOURCE', 'owner', null, $now, $now, $now + 300, securityEpoch: 1),
                new AuthSession('wrong-case-session', 'owner', null, $now, $now, $now + 300, securityEpoch: 1),
                $now,
                $sessionAccounts,
            ))->toBeFalse()
            ->and($sessions->rotate(
                new AuthSession('source', 'OWNER', null, $now, $now, $now + 300, securityEpoch: 1),
                new AuthSession('wrong-case-owner', 'OWNER', null, $now, $now, $now + 300, securityEpoch: 1),
                $now,
                $sessionAccounts,
            ))->toBeFalse()
            ->and($sessions->find('source'))->not->toBeNull();
        expect($sessions->touch('SOURCE', $now + 10))->toBeNull()
            ->and($sessions->touch('source', $now - 1)?->lastSeenAt)->toBe($now)
            ->and($sessions->touch('source', $now + 300))->toBeNull();
        $sessions->revoke('SOURCE');
        $sessions->revokeAllForAccount('OWNER');
        expect($sessions->find('source')?->lastSeenAt)->toBe($now);
        $sessions->create(new AuthSession('second-session', 'owner', null, $now, $now, $now + 300, securityEpoch: 1));
        $sessions->revokeAllForAccount('owner', 'source');
        expect($sessions->find('source'))->not->toBeNull()
            ->and($sessions->find('second-session'))->toBeNull();
        $processes[] = startPersistedAuthWorker($directory, 'session', 'first', $now);
        AuthContentionFixture::waitFor($directory . '/ready-first');
        $sessions->revokeAllForAccount('owner');
        touch($directory . '/start');
        [$process, $stdout, $stderr] = array_shift($processes);
        $standardOutput = stream_get_contents($stdout);
        $standardError = stream_get_contents($stderr);
        if ($standardOutput === false || $standardError === false) {
            throw new RuntimeException('Unable to read persisted-auth worker output.');
        }
        $output = $standardOutput . $standardError;
        fclose($stdout);
        fclose($stderr);
        expect(proc_close($process))->toBe(0)
            ->and($output)->toBe('')
            ->and(json_decode((string) file_get_contents($directory . '/result-first'), true, flags: JSON_THROW_ON_ERROR))
            ->toBe(['changed' => false])
            ->and($db->table($fixture->tables->sessions())->count())->toBe(0);

        $reset = $fixture->store('reset');
        $reset->save(new PasswordResetRequest('rollback', 'owner', $now, $now + 300));
        $reset->consume('ROLLBACK');
        expect($reset->find('ROLLBACK'))->toBeNull()
            ->and($reset->wasConsumed('ROLLBACK'))->toBeFalse()
            ->and($reset->consumeAndApply('ROLLBACK', static function (): void {
                throw new RuntimeException('Wrong-case reset must not apply.');
            }))->toBeFalse()
            ->and($reset->wasConsumed('rollback'))->toBeFalse();
        $before = $db->table($fixture->tables->accounts())->where('id', '=', 'owner')->value('password_hash');
        expect(fn(): mixed => $reset->consumeAndApply('rollback', static function () use ($db, $fixture): void {
            $db->table($fixture->tables->accounts())->where('id', '=', 'owner')->update(['password_hash' => 'uncommitted']);

            throw new RuntimeException('injected account mutation failure');
        }))->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class)
            ->and($reset->wasConsumed('rollback'))->toBeFalse()
            ->and($db->table($fixture->tables->accounts())->where('id', '=', 'owner')->value('password_hash'))->toBe($before);
        $reset->consume('rollback');
        expect($reset->wasConsumed('rollback'))->toBeTrue()
            ->and(fn() => $reset->save(new PasswordResetRequest('rollback', 'owner', $now, $now + 300)))->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($reset->wasConsumed('rollback'))->toBeTrue();

        $credentials = $fixture->store('passkey');
        // Explicit native parameter budget covers opaque credentials plus audit JSON.
        $opaque = str_repeat('A', 2048);
        $credentials->save(new PasskeyCredential('long-upper', 'owner', $opaque, null, 'key', 0, [], $now));
        $credentials->save(new PasskeyCredential('long-lower', 'owner', strtolower($opaque), null, 'key', 0, [], $now));
        expect($credentials->findByCredentialId($opaque)?->id)->toBe('long-upper')
            ->and($credentials->findByCredentialId(strtolower($opaque))?->id)->toBe('long-lower');
        $app = \Infocyph\Foundation\Foundation::cli([
            'auth' => ['drivers' => ['storage' => 'database']],
            'database' => ['default' => 'auth', 'connections' => ['auth' => $configuration]],
        ])->boot();
        $app->execution()->run(static function () use ($app, $opaque, $credentials): void {
            $manager = $app->make(\Infocyph\Foundation\Auth\AuthServices::class)->passkeys();
            expect(fn() => $manager->revokeCredential('other-account', $opaque))->toThrow(InvalidArgumentException::class)
                ->and($credentials->findByCredentialId($opaque)?->accountId)->toBe('owner');
            $manager->revokeCredential('owner', $opaque);
            expect($credentials->findByCredentialId($opaque))->toBeNull()
                ->and($credentials->findByCredentialId(strtolower($opaque)))->not->toBeNull();
        });

        // Run the destination-conditional account mutation against the same
        // selected real SQLite/MySQL/PostgreSQL backend and installed schema.
        // This must not be a SQLite-only SQL grammar claim.
        $accounts = new DBLayerAccountStore(
            new RuntimeStateContainer([DBLayerFactory::class => $fixture->factory]),
            $fixture->tables,
        );
        expect($accounts->createIfAbsent(new Account('account-claim', 'claim@example.test', passwordHash: 'original')))->toBeTrue()
            ->and($accounts->createIfAbsent(new Account('account-claim', 'other@example.test', passwordHash: 'overwrite')))->toBeFalse()
            ->and($accounts->createIfAbsent(new Account('different-claim', 'claim@example.test')))->toBeFalse()
            ->and($accounts->findById('account-claim')?->passwordHash())->toBe('original')
            ->and($accounts->findById('different-claim'))->toBeNull();

        $locks = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerLockoutStore(
            new RuntimeStateContainer([DBLayerFactory::class => $fixture->factory]),
            $fixture->tables,
            new \Infocyph\Foundation\Auth\Support\SystemClock(),
        );
        $expectedLogin = new Account('login-cas', 'login-cas@example.test', passwordHash: 'verified');
        $accounts->save($expectedLogin);
        $loginSession = new AuthSession('login-cas-session', 'login-cas', null, $now, $now, $now + 300, securityEpoch: 1);
        $accounts->updateStatus('login-cas', AccountStatus::DISABLED);
        expect($accounts->commitLogin($expectedLogin, $loginSession, $sessions, $locks, 'rehash'))->toBeFalse()
            ->and($sessions->find($loginSession->id))->toBeNull();
        $accounts->updateStatus('login-cas', AccountStatus::ACTIVE);
        $accounts->updatePasswordHash('login-cas', 'reset');
        expect($accounts->commitLogin($expectedLogin, $loginSession, $sessions, $locks, 'rehash'))->toBeFalse()
            ->and($sessions->find($loginSession->id))->toBeNull();
        $accounts->updatePasswordHash('login-cas', 'verified');
        expect($accounts->commitLogin($expectedLogin, $loginSession, $sessions, $locks))->toBeFalse();
        $expectedLogin = $accounts->findById('login-cas');
        \PHPUnit\Framework\Assert::assertNotNull($expectedLogin);
        expect($expectedLogin->securityEpoch())->toBe(5);
        $loginSession = new AuthSession('login-cas-session', 'login-cas', null, $now, $now, $now + 300, securityEpoch: $expectedLogin->securityEpoch());
        $sessions->create(new AuthSession($loginSession->id, 'owner', null, $now, $now, $now + 300, securityEpoch: 1));
        expect(fn() => $accounts->commitLogin($expectedLogin, $loginSession, $sessions, $locks, 'rehash'))
            ->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class)
            ->and($accounts->findById('login-cas')?->passwordHash())->toBe('verified')
            ->and($sessions->find($loginSession->id)?->accountId)->toBe('owner');
        $sessions->revoke($loginSession->id);
        expect(fn() => $accounts->commitLogin($expectedLogin, $loginSession, new \Infocyph\Foundation\Auth\Support\InMemorySessionStore(), $locks, 'rehash'))
            ->toThrow(\LogicException::class)
            ->and($accounts->findById('login-cas')?->passwordHash())->toBe('verified');
        $locks->lock('login-cas', \Infocyph\Foundation\Auth\Contract\Storage\LockoutReason::TOO_MANY_LOGIN_ATTEMPTS);
        expect($accounts->commitLogin($expectedLogin, $loginSession, $sessions, $locks, 'rehash'))->toBeFalse()
            ->and($sessions->find($loginSession->id))->toBeNull()
            ->and($accounts->findById('login-cas')?->passwordHash())->toBe('verified');
        $locks->unlock('login-cas');
        expect(fn() => $accounts->commitLogin($expectedLogin, $loginSession, $sessions, new \Infocyph\Foundation\Auth\Support\InMemoryLockoutStore(), 'rehash'))->toThrow(\LogicException::class);
        $db->transaction(function () use ($accounts, $expectedLogin, $loginSession, $sessions, $locks): void {
            expect(fn() => $accounts->commitLogin($expectedLogin, $loginSession, $sessions, $locks, 'rehash'))->toThrow(\LogicException::class);
        });
        expect($accounts->commitLogin($expectedLogin, $loginSession, $sessions, $locks, 'rehash'))->toBeTrue()
            ->and($sessions->find($loginSession->id)?->accountId)->toBe('login-cas')
            ->and($accounts->findById('login-cas')?->passwordHash())->toBe('rehash')
            ->and($accounts->findById('login-cas')?->securityEpoch())->toBe(5);

        $accounts->save(new Account('password-cas', 'password-cas@example.test', passwordHash: 'before'));
        expect($accounts->compareAndSwapPasswordHash('PASSWORD-CAS', 'before', 'wrong', 1))->toBeFalse()
            ->and($accounts->compareAndSwapPasswordHash('password-cas', 'before', 'before', 1))->toBeTrue()
            ->and($accounts->compareAndSwapPasswordHash('password-cas', 'before', 'changed', 2))->toBeTrue()
            ->and($accounts->compareAndSwapPasswordHash('password-cas', 'before', 'stale', 1))->toBeFalse()
            ->and($accounts->findById('password-cas')?->passwordHash())->toBe('changed');
        $accounts->updatePasswordHash('password-cas', 'reset');
        expect($accounts->compareAndSwapPasswordHash('password-cas', 'changed', 'rehash', 3))->toBeFalse()
            ->and($accounts->findById('password-cas')?->passwordHash())->toBe('reset');

        $accounts->save(new Account('email-cas-direct', 'direct-cas@example.test', AccountStatus::PENDING_VERIFICATION));
        expect($accounts->findById('EMAIL-CAS-DIRECT'))->toBeNull()
            ->and($accounts->findByIdentifier('DIRECT-CAS@example.test'))->toBeNull();
        $accounts->updateStatus('EMAIL-CAS-DIRECT', AccountStatus::ACTIVE);
        $accounts->updatePasswordHash('EMAIL-CAS-DIRECT', 'wrong-case-hash');
        $accounts->updateMetadata('EMAIL-CAS-DIRECT', ['wrong' => true]);
        expect($accounts->findById('email-cas-direct')?->status())->toBe(AccountStatus::PENDING_VERIFICATION)
            ->and($accounts->findById('email-cas-direct')?->passwordHash())->toBeNull()
            ->and($accounts->findById('email-cas-direct')?->metadata())->toBe([]);
        expect(fn() => $accounts->save(new Account('different-account', 'direct-cas@example.test')))->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($accounts->findById('different-account'))->toBeNull()
            ->and($accounts->findById('email-cas-direct')?->status())->toBe(AccountStatus::PENDING_VERIFICATION);
        $accounts->save(new Account('email-cas-direct', 'direct-cas@example.test', AccountStatus::PENDING_VERIFICATION));
        expect(fn() => $accounts->save(new Account('EMAIL-CAS-DIRECT', 'direct-cas@example.test', AccountStatus::ACTIVE)))->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($accounts->findById('email-cas-direct')?->status())->toBe(AccountStatus::PENDING_VERIFICATION);
        $accounts->save(new Account(
            'email-cas-username',
            'username-cas',
            AccountStatus::PENDING_VERIFICATION,
            metadata: ['email' => 'previous-cas@example.test', 'label' => 'preserved'],
        ));

        $accounts->markVerified('EMAIL-CAS-DIRECT', $now);
        expect($accounts->findById('email-cas-direct')?->status())->toBe(AccountStatus::PENDING_VERIFICATION)
            ->and($accounts->markVerifiedForEmail('EMAIL-CAS-DIRECT', 'direct-cas@example.test', $now))->toBeFalse()
            ->and($accounts->markVerifiedForEmail('email-cas-direct', 'attacker@example.test', $now))->toBeFalse()
            ->and($accounts->markVerifiedForEmail('email-cas-direct', 'DIRECT-CAS@example.test', $now))->toBeTrue()
            ->and($accounts->findById('email-cas-direct')?->status())->toBe(AccountStatus::ACTIVE)
            ->and($accounts->markVerifiedForEmail('email-cas-direct', 'direct-cas@example.test', $now))->toBeTrue()
            ->and($accounts->markVerifiedForEmail('email-cas-username', 'attacker@example.test', $now))->toBeFalse();

        $accounts->updateMetadata('email-cas-username', [
            'email' => 'current-cas@example.test',
            'label' => 'preserved',
        ]);
        expect($accounts->markVerifiedForEmail('email-cas-username', 'previous-cas@example.test', $now))->toBeFalse()
            ->and($accounts->markVerifiedForEmail('email-cas-username', 'CURRENT-CAS@example.test', $now))->toBeTrue()
            ->and($accounts->findById('email-cas-username')?->status())->toBe(AccountStatus::ACTIVE)
            ->and($accounts->findById('email-cas-username')?->metadata()['label'] ?? null)->toBe('preserved')
            ->and($accounts->findById('email-cas-username')?->metadata()['verified_at'] ?? null)->toBe($now);

        // A real request-store transaction must commit successful verification
        // together with consumption and roll back a destination denial.
        $emailRequests = $fixture->store('email');
        $accounts->save(new Account(
            'email-cas-pending',
            'pending-cas',
            AccountStatus::PENDING_VERIFICATION,
            metadata: ['email' => 'pending-cas@example.test'],
        ));
        $emailRequests->save(new EmailVerificationRequest(
            'cas-success',
            'email-cas-pending',
            'pending-cas@example.test',
            $now,
            $now + 300,
        ));
        $emailRequests->consume('CAS-SUCCESS');
        expect($emailRequests->find('CAS-SUCCESS'))->toBeNull()
            ->and($emailRequests->consumeAndApply('CAS-SUCCESS', static function (): void {
                throw new RuntimeException('Wrong-case verification must not apply.');
            }))->toBeFalse()
            ->and($emailRequests->find('cas-success')?->isConsumed())->toBeFalse();
        expect($emailRequests->consumeAndApply('cas-success', static function () use ($accounts, $now): void {
            if (!$accounts->markVerifiedForEmail('email-cas-pending', 'pending-cas@example.test', $now)) {
                throw new EmailDestinationChanged('Unexpected trusted destination rejection.');
            }
        }))->toBeTrue()
            ->and($emailRequests->find('cas-success')?->isConsumed())->toBeTrue()
            ->and($accounts->findById('email-cas-pending')?->status())->toBe(AccountStatus::ACTIVE);
        expect(fn() => $emailRequests->save(new EmailVerificationRequest('cas-success', 'email-cas-pending', 'pending-cas@example.test', $now, $now + 300)))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($emailRequests->find('cas-success')?->isConsumed())->toBeTrue();

        $accounts->save(new Account(
            'email-cas-stale',
            'stale-cas',
            AccountStatus::PENDING_VERIFICATION,
            metadata: ['email' => 'outdated-cas@example.test'],
        ));
        $emailRequests->save(new EmailVerificationRequest(
            'cas-stale',
            'email-cas-stale',
            'outdated-cas@example.test',
            $now,
            $now + 300,
        ));
        $accounts->updateMetadata('email-cas-stale', ['email' => 'changed-cas@example.test']);
        expect(fn(): mixed => $emailRequests->consumeAndApply('cas-stale', static function () use ($accounts, $now): void {
            if (!$accounts->markVerifiedForEmail('email-cas-stale', 'outdated-cas@example.test', $now)) {
                throw new EmailDestinationChanged('Verification destination changed before account mutation.');
            }
        }))->toThrow(EmailDestinationChanged::class)
            ->and($emailRequests->find('cas-stale')?->isConsumed())->toBeFalse()
            ->and($accounts->findById('email-cas-stale')?->status())->toBe(AccountStatus::PENDING_VERIFICATION)
            ->and($accounts->findById('email-cas-stale')?->metadata()['verified_at'] ?? null)->toBeNull();
    } finally {
        foreach ($processes as [$process, $stdout, $stderr]) {
            proc_terminate($process);
            fclose($stdout);
            fclose($stderr);
            proc_close($process);
        }
        if ($created) {
            $schema->dropIfExists($fixture->tables->lockoutBudgets());
            foreach (array_reverse($fixture->tables->all()) as $table) {
                $schema->dropIfExists($table);
            }
            $schema->dropIfExists('foundation_auth_contention_migrations');
        }
        $db->disconnect();
        foreach (new FilesystemIterator($directory) as $file) {
            if (!$file instanceof \SplFileInfo) {
                throw new \UnexpectedValueException('Unexpected authentication contention fixture entry.');
            }
            unlink($file->getPathname());
        }
        rmdir($directory);
    }
})->with(['sqlite', 'mysql', 'pgsql']);

it('restores retained auth records through independent SQLite/MySQL/PostgreSQL connections', function (string $driver): void {
    $directory = sys_get_temp_dir() . '/foundation-auth-restore-' . bin2hex(random_bytes(6));
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Unable to allocate the retained-data restore fixture.');
    }

    $configuration = persistedAuthConnection($driver, $directory);
    $fixture = new AuthContentionFixture($configuration);
    $database = $fixture->factory->connection();
    $schema = new SchemaManager($database);
    $tables = $fixture->tables;
    $created = false;
    $changed = null;
    $restorer = null;
    $verifier = null;

    try {
        expect($schema->hasTable($tables->accounts()))->toBeFalse();
        $created = true;
        new MigrationRunner($database, [new AuthSchema($tables)], table: 'foundation_auth_restore_migrations')->run();

        $now = time();
        $database->table($tables->accounts())->insert([
            'id' => 'retained-owner',
            'identifier' => 'original@example.test',
            'status' => 'active',
            'password_hash' => password_hash('retained-secret', PASSWORD_BCRYPT),
            'metadata' => '{"role":"owner"}',
        ]);
        $fixture->store('session')->create(
            new AuthSession('retained-session', 'retained-owner', null, $now, $now, $now + 3600),
        );
        $fixture->store('refresh')->save(
            new \Infocyph\Foundation\Auth\Authentication\TokenAuth\RefreshTokenRecord(
                hash('sha256', 'retained-refresh-token'),
                null,
                null,
                'retained-refresh',
                'retained-owner',
                'retained-family',
                $now,
                $now + 3600,
            ),
        );
        $fixture->store('passkey')->save(
            new PasskeyCredential('retained-passkey', 'retained-owner', 'opaque-credential-id', null, 'opaque-key', 7, [], $now),
        );

        // Capture a logical state snapshot before an independently committed
        // mutation, then restore that exact state through a new native DBLayer
        // connection. This does not claim an engine-level binary backup format.
        $identities = [
            $tables->accounts() => 'retained-owner',
            $tables->sessions() => 'retained-session',
            $tables->refreshTokens() => 'retained-refresh',
            $tables->passkeyCredentials() => 'retained-passkey',
        ];
        $snapshot = [];
        foreach ($identities as $table => $id) {
            $rows = $database->select("SELECT * FROM {$table} WHERE id = ?", [$id]);
            expect($rows)->toHaveCount(1);
            $snapshot[$table] = $rows[0];
        }
        $snapshotDigest = hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));

        $changed = new \Infocyph\DBLayer\Connection\Connection(
            \Infocyph\DBLayer\Connection\ConnectionConfig::fromArray($configuration),
        );
        $changed->transaction(static function (\Infocyph\DBLayer\Connection\Connection $connection) use ($tables): void {
            $connection->statement(
                'UPDATE ' . $tables->accounts() . ' SET identifier = ?, password_hash = ? WHERE id = ?',
                ['modified@example.test', 'discarded', 'retained-owner'],
            );
            foreach ([$tables->passkeyCredentials(), $tables->refreshTokens(), $tables->sessions()] as $table) {
                $connection->statement("DELETE FROM {$table} WHERE id = ?", [
                    match ($table) {
                        $tables->passkeyCredentials() => 'retained-passkey',
                        $tables->refreshTokens() => 'retained-refresh',
                        default => 'retained-session',
                    },
                ]);
            }
        });
        $changed->disconnect();

        $restorer = new \Infocyph\DBLayer\Connection\Connection(
            \Infocyph\DBLayer\Connection\ConnectionConfig::fromArray($configuration),
        );
        $restorer->transaction(static function (\Infocyph\DBLayer\Connection\Connection $connection) use ($snapshot, $tables): void {
            $account = $snapshot[$tables->accounts()];
            $connection->statement(
                'UPDATE ' . $tables->accounts() . ' SET identifier = ?, password_hash = ?, metadata = ? WHERE id = ?',
                [$account['identifier'], $account['password_hash'], $account['metadata'], $account['id']],
            );
            foreach ([$tables->sessions(), $tables->refreshTokens(), $tables->passkeyCredentials()] as $table) {
                $row = $snapshot[$table];
                $columns = array_keys($row);
                $connection->statement(
                    sprintf(
                        'INSERT INTO %s (%s) VALUES (%s)',
                        $table,
                        implode(', ', $columns),
                        implode(', ', array_fill(0, count($columns), '?')),
                    ),
                    array_values($row),
                );
            }
        });
        $restorer->disconnect();

        $verifier = new \Infocyph\DBLayer\Connection\Connection(
            \Infocyph\DBLayer\Connection\ConnectionConfig::fromArray($configuration),
        );
        $restored = [];
        foreach ($identities as $table => $id) {
            $rows = $verifier->select("SELECT * FROM {$table} WHERE id = ?", [$id]);
            expect($rows)->toHaveCount(1);
            $restored[$table] = $rows[0];
        }

        expect(hash('sha256', json_encode($restored, JSON_THROW_ON_ERROR)))->toBe($snapshotDigest)
            ->and(password_verify('retained-secret', foundationFixtureString($restored[$tables->accounts()]['password_hash'])))->toBeTrue()
            ->and($fixture->store('session')->find('retained-session'))->not->toBeNull()
            ->and($fixture->store('refresh')->find('retained-refresh'))->not->toBeNull()
            ->and($fixture->store('passkey')->findByCredentialId('opaque-credential-id'))->not->toBeNull();
    } finally {
        $changed?->disconnect();
        $restorer?->disconnect();
        $verifier?->disconnect();
        if ($created) {
            foreach (array_reverse($tables->all()) as $table) {
                $schema->dropIfExists($table);
            }
            $schema->dropIfExists('foundation_auth_restore_migrations');
        }
        $database->disconnect();
        foreach (new FilesystemIterator($directory) as $file) {
            if (!$file instanceof \SplFileInfo) {
                throw new \UnexpectedValueException('Unexpected authentication contention fixture entry.');
            }
            unlink($file->getPathname());
        }
        rmdir($directory);
    }
})->with(['sqlite', 'mysql', 'pgsql']);

it('persists exact hashed passkey identities using the current schema on selected SQL engines', function (string $driver): void {
    $directory = sys_get_temp_dir() . '/foundation-legacy-passkey-' . bin2hex(random_bytes(6));
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Unable to allocate the isolated legacy passkey fixture.');
    }

    $config = persistedAuthConnection($driver, $directory);
    $fixture = new AuthContentionFixture($config);
    $database = $fixture->factory->connection();
    $schema = new SchemaManager($database);
    $tables = $fixture->tables;
    $created = false;

    try {
        expect($schema->hasTable($tables->accounts()))->toBeFalse();
        $created = true;
        new MigrationRunner($database, [new AuthSchema($tables)])->run();

        $now = time();
        $rawIds = ['legacy-one-' . bin2hex(random_bytes(12)), 'legacy-two-' . bin2hex(random_bytes(12))];
        foreach ($rawIds as $offset => $raw) {
            $database->table($tables->passkeyCredentials())->insert([
                'id' => 'legacy-passkey-' . $offset,
                'account_id' => 'legacy-owner',
                'credential_id' => $raw,
                'credential_id_hash' => hash('sha3-256', $raw),
                'credential_record' => null,
                'public_key' => 'opaque-legacy-public-key',
                'sign_count' => $offset,
                'transports' => '["internal"]',
                'created_at' => $now,
                'last_used_at' => null,
                'revoked_at' => null,
                'metadata' => null,
                'revision' => 0,
            ]);
        }
        expect($schema->hasColumn($tables->passkeyCredentials(), 'credential_id_hash'))->toBeTrue();

        $installer = new \Infocyph\Foundation\Database\AuthSchema\AuthSchemaInstaller(
            $fixture->factory,
            new AuthSchema($tables),
            $tables,
        );
        $installer->install();
        expect($installer->installed())->toBeTrue()
            ->and($schema->hasColumn($tables->passkeyCredentials(), 'credential_id_hash'))->toBeTrue();

        foreach ($rawIds as $offset => $raw) {
            $record = $fixture->store('passkey')->findByCredentialId($raw);
            expect($record?->id)->toBe('legacy-passkey-' . $offset)
                ->and($record?->credentialId)->toBe($raw)
                ->and($database->table($tables->passkeyCredentials())->where('id', '=', 'legacy-passkey-' . $offset)->value('credential_id_hash'))
                ->toBe(hash('sha3-256', $raw));
        }

        // Re-running the current installer cannot rewrite persisted keys.
        $installer->install();
        expect($fixture->store('passkey')->findByCredentialId($rawIds[0])?->id)->toBe('legacy-passkey-0')
            ->and($fixture->store('passkey')->findByCredentialId($rawIds[1])?->id)->toBe('legacy-passkey-1');
    } finally {
        if ($created) {
            $schema->dropIfExists($tables->lockoutBudgets());
            foreach (array_reverse($tables->all()) as $table) {
                $schema->dropIfExists($table);
            }
            $schema->dropIfExists('migrations');
        }
        $database->disconnect();
        foreach (new FilesystemIterator($directory) as $file) {
            if (!$file instanceof \SplFileInfo) {
                throw new \UnexpectedValueException('Unexpected authentication contention fixture entry.');
            }
            unlink($file->getPathname());
        }
        rmdir($directory);
    }
})->with(['sqlite', 'mysql', 'pgsql']);


it('resolves native JSON permissions once across overlapping roles and honors revocation', function (string $driver): void {
    $directory = sys_get_temp_dir() . '/foundation-role-permissions-' . bin2hex(random_bytes(6));
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Unable to allocate the role-permission fixture.');
    }

    $fixture = new AuthContentionFixture(persistedAuthConnection($driver, $directory));
    $database = $fixture->factory->connection();
    $schema = new SchemaManager($database);
    $tables = $fixture->tables;
    $created = false;
    $processes = [];

    try {
        expect($schema->hasTable($tables->accounts()))->toBeFalse();
        foreach ($tables->oauth() as $table) {
            expect($schema->hasTable($table))->toBeFalse();
        }
        $created = true;
        new MigrationRunner($database, [new AuthSchema($tables), new AuthOAuthRevisionSchema($tables)], table: 'foundation_role_permission_migrations')->run();

        $services = new RuntimeStateContainer([DBLayerFactory::class => $fixture->factory]);
        $clock = new SystemClock();
        $devices = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerDeviceStore($services, $tables, $clock);
        $device = new \Infocyph\Foundation\Auth\Device\DeviceRecord('device-exact', 'device-owner', null, null, false, 100, 100);
        $devices->create($device);
        $devices->markTrusted('DEVICE-EXACT', true);
        $devices->touch('DEVICE-EXACT', 200);
        $devices->revoke('DEVICE-EXACT');
        expect($devices->find('DEVICE-EXACT'))->toBeNull()
            ->and($devices->findForAccount('DEVICE-OWNER'))->toBe([])
            ->and($devices->find('device-exact'))->toEqual($device);
        $devices->touch('device-exact', 99);
        $devices->markTrusted('device-exact', true);
        expect($devices->find('device-exact')?->lastSeenAt)->toBe(100)
            ->and($devices->find('device-exact')?->trusted)->toBeTrue();
        $devices->revoke('device-exact');
        $revoked = $devices->find('device-exact');
        $devices->markTrusted('device-exact', true);
        $devices->touch('device-exact', 300);
        $devices->revoke('device-exact');
        expect($revoked?->isRevoked())->toBeTrue()
            ->and($devices->find('device-exact'))->toEqual($revoked)
            ->and(fn() => $devices->create($device))->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($devices->find('device-exact'))->toEqual($revoked);

        $grantStore = new DBLayerGrantStore($services, $tables, $clock);
        $grant = new \Infocyph\Foundation\Auth\Authorization\Grant\AccessGrant('grant-exact', 'grant-owner', 'reports:read');
        $grantStore->create($grant);
        expect($grantStore->grantsForPrincipal('GRANT-OWNER'))->toBe([])
            ->and($grantStore->grantsForPrincipal('grant-owner'))->toEqual([$grant]);
        $scopedGrant = new \Infocyph\Foundation\Auth\Authorization\Grant\AccessGrant('grant-scoped', 'scoped-owner', 'reports:read', '', '');
        $grantStore->create($scopedGrant);
        expect($grantStore->grantsForPrincipal('scoped-owner'))->toEqual([$scopedGrant])
            ->and(new GrantResolver($grantStore, $clock)->forPrincipal('scoped-owner', new \Infocyph\Foundation\Auth\Authorization\Gate\Ability('reports:read')))->toBe([]);

        $grantStore->revoke('GRANT-EXACT');
        expect($grantStore->grantsForPrincipal('grant-owner'))->toEqual([$grant]);
        $grantStore->revoke('grant-exact');
        $revokedGrants = $grantStore->grantsForPrincipal('grant-owner');
        expect($revokedGrants[0]->isRevoked())->toBeTrue();
        $grantStore->revoke('grant-exact');
        expect($grantStore->grantsForPrincipal('grant-owner'))->toEqual($revokedGrants)
            ->and(fn() => $grantStore->create($grant))->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($grantStore->grantsForPrincipal('grant-owner'))->toEqual($revokedGrants);

        $roles = new DBLayerRoleStore($services, $tables, $clock);
        $permissions = new DBLayerPermissionStore($services, $tables, $clock);
        foreach (['reader', 'editor', 'unrelated'] as $role) {
            $roles->save(new Role($role, $role));
        }

        $metadata = ['policy' => ['region' => 'local', 'enabled' => true]];
        $permissions->save(new Permission('read', 'reports:read', $metadata));
        $permissions->save(new Permission('admin', 'reports:admin'));
        // A conflicting secondary name must not update another identity.
        expect(fn() => $roles->save(new Role('different-role', 'reader', ['altered' => true])))->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $permissions->save(new Permission('different-permission', 'reports:read', ['altered' => true])))->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->roles())->where('id', '=', 'different-role')->exists())->toBeFalse()
            ->and($database->table($tables->permissions())->where('id', '=', 'different-permission')->exists())->toBeFalse();
        // Re-saving an unchanged row must not be mistaken for absence.
        $permissions->save(new Permission('read', 'reports:read', $metadata));
        expect(fn() => $roles->save(new Role('READER', 'reader', ['altered' => true])))->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $permissions->save(new Permission('READ', 'reports:read', ['altered' => true])))->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        $permissions->assignPermissionToRole('reader', 'read');
        $permissions->assignPermissionToRole('editor', 'read');
        $permissions->assignPermissionToRole('unrelated', 'admin');

        // Repeated assignments from a second real connection preserve the original row.
        $roles->assignRole('owner', 'reader');
        $permissions->assignPermissionToAccount('owner', 'read');
        // A collation-equivalent assignment may be distinct or conflict depending
        // on the database. It must never resolve to a different exact target.
        foreach ([
            function () use ($roles): void {
                $roles->assignRole('owner', 'READER');
            },
            function () use ($permissions): void {
                $permissions->assignPermissionToAccount('owner', 'READ');
            },
            function () use ($permissions): void {
                $permissions->assignPermissionToRole('reader', 'READ');
            },
        ] as $assign) {
            try {
                $assign();
            } catch (\Infocyph\DBLayer\Exceptions\TransactionException $exception) {
                expect($exception->getMessage())->toContain('different exact identity');
            }
        }
        expect($roles->rolesForAccount('owner'))->toHaveCount(1)
            ->and($permissions->permissionsForAccount('owner'))->toHaveCount(1)
            ->and($permissions->permissionsForRoles(['reader']))->toHaveCount(1);
        $roles->revokeRole('owner', 'READER');
        $permissions->revokePermissionFromAccount('owner', 'READ');
        $permissions->revokePermissionFromRole('reader', 'READ');
        $roles->revokeRole('OWNER', 'reader');
        $roles->revokeRole('owner', 'READER');
        $permissions->revokePermissionFromAccount('OWNER', 'read');
        $permissions->revokePermissionFromAccount('owner', 'READ');
        $permissions->revokePermissionFromRole('READER', 'read');
        $permissions->revokePermissionFromRole('reader', 'READ');
        expect($database->table($tables->accountRoles())->count())->toBe(1)
            ->and($database->table($tables->accountPermissions())->count())->toBe(1)
            ->and($database->table($tables->rolePermissions())->count())->toBe(3)
            ->and($roles->rolesForAccount('OWNER'))->toBe([])
            ->and($permissions->permissionsForAccount('OWNER'))->toBe([])
            ->and($permissions->permissionsForRoles(['READER', 'EDITOR']))->toBe([]);
        foreach ([$tables->accountRoles(), $tables->accountPermissions(), $tables->rolePermissions()] as $assignmentTable) {
            $database->table($assignmentTable)->where('created_at', '>', 0)->update(['created_at' => 123]);
        }
        $other = new AuthContentionFixture(persistedAuthConnection($driver, $directory));
        try {
            $otherServices = new RuntimeStateContainer([DBLayerFactory::class => $other->factory]);
            $otherRoles = new DBLayerRoleStore($otherServices, $tables, $clock);
            $otherPermissions = new DBLayerPermissionStore($otherServices, $tables, $clock);
            $otherRoles->assignRole('owner', 'reader');
            $otherPermissions->assignPermissionToAccount('owner', 'read');
            $otherPermissions->assignPermissionToRole('reader', 'read');

            expect($database->table($tables->accountRoles())->count())->toBe(1)
                ->and($database->table($tables->accountPermissions())->count())->toBe(1)
                ->and($database->table($tables->rolePermissions())->count())->toBe(3);
            foreach ([$tables->accountRoles(), $tables->accountPermissions(), $tables->rolePermissions()] as $assignmentTable) {
                expect($database->table($assignmentTable)->where('created_at', '!=', 123)->count())->toBe(0);
            }
        } finally {
            $other->factory->connection()->disconnect();
        }

        expect($permissions->permissionsForRoles([]))->toBe([]);
        $resolved = $permissions->permissionsForRoles(['reader', 'editor', 'reader']);
        expect($resolved)->toHaveCount(1)
            ->and($resolved[0]->id)->toBe('read')
            ->and($resolved[0]->name)->toBe('reports:read')
            ->and($resolved[0]->metadata)->toEqual($metadata);

        $roles->assignRole('consent-owner', 'reader');
        $roles->assignRole('consent-owner', 'editor');
        $roles->assignRole('other-consent-owner', 'reader');
        $consents = new ConsentManager(
            new DBLayerOAuthConsentStore($services, $tables),
            new PermissionAuthorizer($permissions, $roles, new GrantResolver(new DBLayerGrantStore($services, $tables, $clock), $clock)),
            $clock,
        );
        $clients = new DBLayerOAuthClientStore($services, $tables);
        $scopes = new OAuthScopeResolver($clients, new ConfigRepository([
            'auth' => ['oauth' => ['scope_permissions' => ['reports.read' => 'reports:read', 'reports.admin' => 'reports:admin']]],
        ]));
        $now = $clock->now();
        $client = new OAuthClient('client-1', 'client-1', OAuthClientType::Public, OAuthClientAuthenticationMethod::None, null, [OAuthGrantType::AuthorizationCode], ['reports'], true, $now, $now);
        $otherClient = new OAuthClient('client-2', 'client-2', OAuthClientType::Public, OAuthClientAuthenticationMethod::None, null, [OAuthGrantType::AuthorizationCode], ['reports'], true, $now, $now);
        foreach ([$client, $otherClient] as $registered) {
            $clients->register($registered, [], []);
            $clients->replaceScopes($registered->clientId, ['reports.read', 'reports.admin'], $now);
        }
        $request = static function (OAuthClient $selectedClient, string $scope) use ($scopes): AuthorizationRequest {
            $selection = $scopes->resolve($selectedClient, [$scope], ['reports']);

            return new AuthorizationRequest($selectedClient, 'https://client.example.test/callback', str_repeat('a', 43), $selection->scopes, $selection->audiences, $selection->permissions);
        };
        $principal = new Principal('consent-principal', accountId: 'consent-owner');
        $otherPrincipal = new Principal('other-consent-principal', accountId: 'other-consent-owner');
        $allowed = $request($client, 'reports.read');
        $denied = $request($client, 'reports.admin');
        expect($consents->hasConsent($principal, $allowed))->toBeFalse();
        $granted = $consents->grant($principal, $allowed);
        $consentStore = new DBLayerOAuthConsentStore($services, $tables);
        expect($consentStore->find('CONSENT-OWNER', 'client-1', $granted->scopeFingerprint))->toBeNull()
            ->and($consentStore->find('consent-owner', 'CLIENT-1', $granted->scopeFingerprint))->toBeNull()
            ->and($consentStore->revoke('CONSENT-OWNER', 'client-1', $now))->toBe(0)
            ->and($consentStore->revoke('consent-owner', 'CLIENT-1', $now))->toBe(0);
        expect($consents->hasConsent($principal, $allowed))->toBeTrue()
            ->and($consents->grant($principal, $allowed)->id)->toBe($granted->id)
            ->and($consentStore->revoke('consent-owner', 'client-1', $now))->toBe(1)
            ->and($consents->grant($principal, $allowed)->id)->toBe($granted->id)
            ->and($consents->hasConsent($principal, $allowed))->toBeTrue()
            ->and($consents->hasConsent($otherPrincipal, $allowed))->toBeFalse()
            ->and($consents->hasConsent($principal, $request($otherClient, 'reports.read')))->toBeFalse()
            ->and($consents->hasConsent($principal, $denied))->toBeFalse()
            ->and(fn() => $consents->grant($principal, $denied))->toThrow(\LogicException::class, 'permission policy denied');

        $permissions->revokePermissionFromRole('reader', 'read');
        expect($consents->hasConsent($principal, $allowed))->toBeTrue()
            ->and($permissions->permissionsForRoles(['reader']))->toBe([])
            ->and($permissions->permissionsForRoles(['reader', 'editor']))->toHaveCount(1);
        $permissions->revokePermissionFromRole('editor', 'read');
        expect($permissions->permissionsForRoles(['reader', 'editor']))->toBe([])
            ->and($permissions->permissionsForRoles(['unrelated']))->toHaveCount(1)
            ->and($consents->hasConsent($principal, $allowed))->toBeFalse()
            ->and(fn() => $consents->grant($principal, $allowed))->toThrow(\LogicException::class, 'permission policy denied')
            ->and($database->table($tables->oauthConsents())->count())->toBe(1);
        file_put_contents($directory . '/connection.json', json_encode(persistedAuthConnection($driver, $directory), JSON_THROW_ON_ERROR));
        foreach (['first', 'second'] as $worker) {
            $processes[] = startPersistedAuthWorker($directory, 'assignments', $worker, time());
        }
        AuthContentionFixture::waitFor($directory . '/ready-first');
        AuthContentionFixture::waitFor($directory . '/ready-second');
        touch($directory . '/start');

        foreach ($processes as $index => [$process, $stdout, $stderr]) {
            $output = stream_get_contents($stdout);
            $error = stream_get_contents($stderr);
            fclose($stdout);
            fclose($stderr);
            $exit = proc_close($process);
            unset($processes[$index]);
            if ($output === false || $error === false) {
                throw new RuntimeException('Unable to read assignment contention worker diagnostics.');
            }
            if ($exit !== 0) {
                throw new RuntimeException('Assignment contention worker failed: ' . $error . $output);
            }
        }

        expect($database->table($tables->accountRoles())->where('account_id', '=', 'race-owner')->count())->toBe(1)
            ->and($database->table($tables->accountPermissions())->where('account_id', '=', 'race-owner')->count())->toBe(1)
            ->and($database->table($tables->rolePermissions())->where('role_id', '=', 'reader')->where('permission_id', '=', 'admin')->count())->toBe(1)
            ->and($roles->rolesForAccount('race-owner'))->toHaveCount(1)
            ->and($permissions->permissionsForAccount('race-owner'))->toHaveCount(1);
    } finally {
        foreach ($processes as [$process, $stdout, $stderr]) {
            proc_terminate($process);
            fclose($stdout);
            fclose($stderr);
            proc_close($process);
        }
        if ($created) {
            foreach (array_reverse($tables->oauth()) as $table) {
                $schema->dropIfExists($table);
            }
            foreach (array_reverse($tables->all()) as $table) {
                $schema->dropIfExists($table);
            }
            $schema->dropIfExists('foundation_role_permission_migrations');
        }
        $database->disconnect();
        foreach (new FilesystemIterator($directory) as $file) {
            if (!$file instanceof \SplFileInfo) {
                throw new \UnexpectedValueException('Unexpected authentication fixture entry.');
            }
            unlink($file->getPathname());
        }
        rmdir($directory);
    }
})->with(['sqlite', 'mysql', 'mariadb', 'pgsql']);

it('preserves PAT subject revision and transaction usability on repeated issuance and revocation', function (string $driver): void {
    $directory = sys_get_temp_dir() . '/foundation-pat-subject-' . bin2hex(random_bytes(6));
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Unable to allocate the PAT fixture.');
    }
    $configuration = persistedAuthConnection($driver, $directory);
    file_put_contents($directory . '/connection.json', json_encode($configuration, JSON_THROW_ON_ERROR));
    $fixture = new AuthContentionFixture($configuration);
    $database = $fixture->factory->connection();
    $schema = new SchemaManager($database);
    $tables = $fixture->tables;
    $created = false;

    try {
        expect($schema->hasTable($tables->personalAccessTokens()))->toBeFalse()
            ->and($schema->hasTable($tables->personalAccessTokenSubjects()))->toBeFalse();
        $created = true;
        new MigrationRunner($database, [new AuthSchema($tables), new AuthPersonalAccessTokenSchema($tables), new \Infocyph\Foundation\Database\AuthSchema\AuthLockoutBudgetSchema($tables)], table: 'foundation_pat_subject_migrations')->run();

        $services = new RuntimeStateContainer([DBLayerFactory::class => $fixture->factory]);
        $store = new DBLayerEpicryptPersonalAccessTokenStore($services, $tables);
        $accounts = new DBLayerAccountStore($services, $tables);
        expect($accounts->createIfAbsent(new Account('owner', 'pat-owner@example.test')))->toBeTrue()
            ->and($accounts->createIfAbsent(new Account('other', 'pat-other@example.test')))->toBeTrue();
        $first = new PersonalAccessTokenRecord(str_repeat('A', 32), 'owner', 'first', ['reports.read'], 100);
        $second = new PersonalAccessTokenRecord(str_repeat('B', 32), 'owner', 'second', ['reports.read'], 101);
        $other = new PersonalAccessTokenRecord(str_repeat('C', 32), 'other', 'other', ['reports.read'], 102);
        $conflictingSubject = new PersonalAccessTokenRecord($first->tokenId, 'other', 'duplicate', ['reports.read'], 103);

        expect($store->create($first))->toBeTrue()
            ->and($store->create($first))->toBeFalse()
            ->and($store->create($second))->toBeTrue()
            ->and($store->create($other))->toBeTrue()
            ->and($store->create($conflictingSubject))->toBeFalse()
            ->and($store->find($first->tokenId))->toBeNull()
            ->and($store->bindAccountEpoch($first, 1, $accounts))->toBeTrue()
            ->and($store->bindAccountEpoch($second, 1, $accounts))->toBeTrue()
            ->and($store->bindAccountEpoch($other, 1, $accounts))->toBeTrue()
            ->and($store->find($first->tokenId)?->subject)->toBe('owner')
            ->and($store->revokeAll('owner', 200))->toBe(2)
            ->and($store->revokeAll('owner', 201))->toBe(0)
            ->and($store->find($first->tokenId)?->revokedAt)->toBe(200)
            ->and($store->find($second->tokenId)?->revokedAt)->toBe(200)
            ->and($store->find($other->tokenId)?->revokedAt)->toBeNull()
            ->and(array_map(static fn(PersonalAccessTokenRecord $record): string => $record->tokenId, $store->listForSubject('owner', 1)))->toBe([$second->tokenId]);

        $hash = hash('sha3-256', "foundation.personal-access-token.subject\0owner");
        $revision = \foundationFixtureInteger($database->table($tables->personalAccessTokenSubjects())->where('subject_hash', '=', $hash)->value('revision'));
        expect($revision)->toBe(5);
        $accounts->updatePasswordHash('other', 'reset');
        expect($store->find($other->tokenId))->toBeNull()
            ->and($store->touch($other->tokenId, 'other', 202, 0))->toBeNull()
            ->and($store->listForSubject('other'))->toHaveCount(1)
            ->and($store->bindAccountEpoch($other, 2, $accounts))->toBeFalse();

        expect($accounts->createIfAbsent(new Account('pat-race-owner', 'pat-race@example.test')))->toBeTrue();
        $race = AuthContentionFixture::patEpochRecord();
        expect($store->create($race))->toBeTrue();
        $bound = runPersistedAuthEpochRace($directory, 'pat-epoch');
        expect($accounts->findById('pat-race-owner')?->securityEpoch())->toBe(2)
            ->and($store->find($race->tokenId))->toBeNull()
            ->and($store->touch($race->tokenId, 'pat-race-owner', 205, 0))->toBeNull()
            ->and($store->bindAccountEpoch($race, 1, $accounts))->toBeFalse()
            ->and(\foundationFixtureInteger($database->table($tables->personalAccessTokens())->where('token_id', '=', $race->tokenId)->value('security_epoch')))->toBe($bound ? 1 : 0);

        // Two distinct reset requests issued at the same epoch can never both
        // replace the password, even across independent connections.
        expect($accounts->createIfAbsent(new Account('reset-epoch-owner', 'reset-epoch@example.test', passwordHash: 'before')))->toBeTrue();
        $resets = $fixture->store('reset');
        $now = time();
        $resetFirst = new PasswordResetRequest('reset-epoch-first', 'reset-epoch-owner', $now, $now + 300, context: ['security_epoch' => 1]);
        $resetSecond = new PasswordResetRequest('reset-epoch-second', 'reset-epoch-owner', $now, $now + 300, context: ['security_epoch' => 1]);
        $resets->save($resetFirst);
        $resets->save($resetSecond);
        $firstWon = runPersistedAuthEpochRace($directory, 'reset-epoch');
        expect($accounts->findById('reset-epoch-owner')?->securityEpoch())->toBe(2)
            ->and($accounts->findById('reset-epoch-owner')?->passwordHash())->toBe($firstWon ? 'reset-first' : 'reset-second')
            ->and($resets->wasConsumed($resetFirst->id))->toBe($firstWon)
            ->and($resets->wasConsumed($resetSecond->id))->toBe(!$firstWon)
            ->and($resets->consumeAtEpoch($firstWon ? $resetSecond : $resetFirst, 1, 'stale', $accounts))->toBeFalse();
        $fresh = new PasswordResetRequest('reset-epoch-fresh', 'reset-epoch-owner', $now, $now + 300, context: ['security_epoch' => 2]);
        $resets->save($fresh);
        expect($resets->consumeAtEpoch($fresh, 2, 'fresh', $accounts))->toBeTrue()
            ->and($accounts->findById('reset-epoch-owner')?->securityEpoch())->toBe(3)
            ->and($accounts->findById('reset-epoch-owner')?->passwordHash())->toBe('fresh');

        // Distinct verification links cannot both activate a pending account.
        expect($accounts->createIfAbsent(new Account('email-epoch-owner', 'email-epoch@example.test', AccountStatus::PENDING_VERIFICATION)))->toBeTrue();
        $verification = $fixture->store('email');
        $emailFirst = new EmailVerificationRequest('email-epoch-first', 'email-epoch-owner', 'email-epoch@example.test', $now, $now + 300, context: ['security_epoch' => 1]);
        $emailSecond = new EmailVerificationRequest('email-epoch-second', 'email-epoch-owner', 'email-epoch@example.test', $now, $now + 300, context: ['security_epoch' => 1]);
        $verification->save($emailFirst);
        $verification->save($emailSecond);
        $firstVerified = runPersistedAuthEpochRace($directory, 'email-epoch');
        expect($accounts->findById('email-epoch-owner')?->securityEpoch())->toBe(2)
            ->and($accounts->findById('email-epoch-owner')?->status())->toBe(AccountStatus::ACTIVE)
            ->and($verification->find($emailFirst->id)?->isConsumed())->toBe($firstVerified)
            ->and($verification->find($emailSecond->id)?->isConsumed())->toBe(!$firstVerified)
            ->and($verification->consumeAtEpoch($firstVerified ? $emailSecond : $emailFirst, 1, $now, $accounts))->toBeFalse();
        $freshVerification = new EmailVerificationRequest('email-epoch-fresh', 'email-epoch-owner', 'email-epoch@example.test', $now, $now + 300, context: ['security_epoch' => 2]);
        $verification->save($freshVerification);
        expect($verification->consumeAtEpoch($freshVerification, 2, $now, $accounts))->toBeTrue()
            ->and($verification->find($freshVerification->id)?->isConsumed())->toBeTrue()
            ->and($accounts->findById('email-epoch-owner')?->securityEpoch())->toBe(2);

        // Verification and password reset contend on the same account epoch,
        // even though their one-time requests live in different tables.
        expect($accounts->createIfAbsent(new Account('mixed-epoch-owner', 'mixed-epoch@example.test', AccountStatus::PENDING_VERIFICATION, passwordHash: 'before')))->toBeTrue();
        $mixedEmail = new EmailVerificationRequest('verification-reset-epoch-first', 'mixed-epoch-owner', 'mixed-epoch@example.test', $now, $now + 300, context: ['security_epoch' => 1]);
        $mixedReset = new PasswordResetRequest('verification-reset-epoch-second', 'mixed-epoch-owner', $now, $now + 300, context: ['security_epoch' => 1]);
        $verification->save($mixedEmail);
        $resets->save($mixedReset);
        $emailWon = runPersistedAuthEpochRace($directory, 'verification-reset-epoch');
        expect($accounts->findById('mixed-epoch-owner')?->securityEpoch())->toBe(2)
            ->and($accounts->findById('mixed-epoch-owner')?->status())->toBe($emailWon ? AccountStatus::ACTIVE : AccountStatus::PENDING_VERIFICATION)
            ->and($accounts->findById('mixed-epoch-owner')?->passwordHash())->toBe($emailWon ? 'before' : 'reset-second')
            ->and($verification->find($mixedEmail->id)?->isConsumed())->toBe($emailWon)
            ->and($resets->wasConsumed($mixedReset->id))->toBe(!$emailWon)
            ->and($verification->consumeAtEpoch($mixedEmail, 1, $now, $accounts))->toBeFalse()
            ->and($resets->consumeAtEpoch($mixedReset, 1, 'stale', $accounts))->toBeFalse();

        // Exercise both ordered outcomes and an unconstrained competing pair.
        $loginLocks = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerLockoutStore($services, $tables, new \Infocyph\Foundation\Auth\Support\SystemClock());
        $loginSessions = $fixture->store('session');
        foreach (['login-lock-first', 'login-first-lock', 'login-lock-race'] as $kind) {
            expect($accounts->createIfAbsent(new Account($kind, $kind . '@example.test', passwordHash: 'verified')))->toBeTrue();
            $admitted = runPersistedAuthEpochRace($directory, $kind);
            if ($kind !== 'login-lock-race') {
                expect($admitted)->toBe($kind === 'login-first-lock');
            }
            expect($loginLocks->isLocked($kind))->toBeTrue()
                ->and($accounts->findById($kind)?->securityEpoch())->toBe(1)
                ->and($accounts->findById($kind)?->passwordHash())->toBe($admitted ? 'rehash' : 'verified')
                ->and($loginSessions->find($kind)?->accountId)->toBe($admitted ? $kind : null);
            $expected = $accounts->findById($kind);
            \PHPUnit\Framework\Assert::assertNotNull($expected);
            $later = new AuthSession($kind . '-later', $kind, null, $now, $now, $now + 300, securityEpoch: 1);
            expect($accounts->commitLogin($expected, $later, $loginSessions, $loginLocks))->toBeFalse()
                ->and($loginSessions->find($later->id))->toBeNull();
            $loginLocks->unlock($kind);
            expect($accounts->commitLogin($expected, $later, $loginSessions, $loginLocks))->toBeTrue()
                ->and($loginSessions->find($later->id)?->accountId)->toBe($kind);
        }

        foreach (['login-reset-race', 'rotation-reset-race'] as $kind) {
            expect($accounts->createIfAbsent(new Account($kind, $kind . '@example.test', passwordHash: 'verified')))->toBeTrue();
            $source = new AuthSession($kind . '-source', $kind, null, $now, $now, $now + 300, securityEpoch: 1);
            $loginSessions->create($source);
            $accepted = runPersistedAuthEpochRace($directory, $kind);
            expect($accounts->findById($kind)?->securityEpoch())->toBe(2)
                ->and($accounts->findById($kind)?->passwordHash())->toBe('reset')
                ->and($loginSessions->find($kind . '-replacement')?->securityEpoch)->toBe($accepted ? 1 : null)
                ->and($loginSessions->find($source->id)?->securityEpoch)->toBe($kind === 'rotation-reset-race' && $accepted ? null : 1)
                ->and($loginSessions->accept($source->id, $now, $accounts))->toBeNull()
                ->and($loginSessions->accept($kind . '-replacement', $now, $accounts))->toBeNull();
            $fresh = $accounts->findById($kind);
            \PHPUnit\Framework\Assert::assertNotNull($fresh);
            $freshSession = new AuthSession($kind . '-fresh', $kind, null, $now, $now, $now + 300, securityEpoch: 2);
            expect($accounts->commitLogin($fresh, $freshSession, $loginSessions, $loginLocks))->toBeTrue()
                ->and($loginSessions->accept($freshSession->id, $now, $accounts)?->securityEpoch)->toBe(2);
        }

        foreach (['lockout-duration-race', 'lockout-indefinite-race'] as $kind) {
            expect($accounts->createIfAbsent(new Account($kind, $kind . '@example.test')))->toBeTrue()
                ->and(runPersistedAuthEpochRace($directory, $kind))->toBeTrue();
            $row = $database->table($tables->lockouts())->where('account_id', '=', $kind)->first();
            \PHPUnit\Framework\Assert::assertNotNull($row);
            expect($row['reason'] ?? null)->toBe('administrative')
                ->and($loginLocks->isLocked($kind))->toBeTrue();
            if ($kind === 'lockout-indefinite-race') {
                expect($row['until_at'] ?? null)->toBeNull();
            } else {
                expect(\foundationFixtureInteger($row['until_at'] ?? null))->toBe(AuthContentionFixture::LOCKOUT_RACE_DEADLINE);
            }
            $loginLocks->unlock($kind);
            expect($loginLocks->isLocked($kind))->toBeFalse();
        }

        foreach (['lockout-budget-race', 'lockout-unlock-race'] as $kind) {
            expect($accounts->createIfAbsent(new Account($kind, $kind . '@example.test')))->toBeTrue()
                ->and(runPersistedAuthEpochRace($directory, $kind))->toBeTrue();
            $budget = $database->table($tables->lockoutBudgets())->where('account_id', '=', $kind)->first();
            if ($kind === 'lockout-budget-race') {
                expect(\foundationFixtureInteger($budget['login_count'] ?? null))->toBe(2)
                    ->and($loginLocks->isLocked($kind))->toBeTrue();
            } elseif ($budget === null) {
                expect($loginLocks->isLocked($kind))->toBeFalse();
            } else {
                expect(\foundationFixtureInteger($budget['login_count'] ?? null))->toBe(1)
                    ->and($loginLocks->isLocked($kind))->toBeTrue();
            }
            $loginLocks->unlock($kind);
            expect($database->table($tables->lockoutBudgets())->where('account_id', '=', $kind)->first())->toBeNull()
                ->and($loginLocks->isLocked($kind))->toBeFalse();
        }

        $verifiedMetadata = ['email' => 'old@example.test', 'verified_at' => $now, 'email_verified' => true];
        expect($accounts->createIfAbsent(new Account('recovery-epoch-owner', 'username', metadata: $verifiedMetadata)))->toBeTrue();
        $accounts->updateMetadata('recovery-epoch-owner', $verifiedMetadata + ['profile' => 'changed']);
        expect($accounts->findById('recovery-epoch-owner')?->securityEpoch())->toBe(1)
            ->and($accounts->findById('recovery-epoch-owner')?->metadata()['verified_at'] ?? null)->toBe($now);
        $accounts->updateMetadata('recovery-epoch-owner', ['email' => 'new@example.test'] + $verifiedMetadata);
        expect($accounts->findById('recovery-epoch-owner')?->securityEpoch())->toBe(2)
            ->and($accounts->findById('recovery-epoch-owner')?->metadata())->toBe(['email' => 'new@example.test']);
        $accounts->save(new Account('recovery-epoch-owner', 'username', metadata: $verifiedMetadata));
        expect($accounts->findById('recovery-epoch-owner')?->securityEpoch())->toBe(3)
            ->and($accounts->findById('recovery-epoch-owner')?->metadata())->toBe(['email' => 'old@example.test']);

        // An unrelated SQL failure must not be treated as a duplicate subject.
        $schema->dropIfExists($tables->personalAccessTokens());
        expect(fn() => $store->create($first))->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class);
        $revision = \foundationFixtureInteger($database->table($tables->personalAccessTokenSubjects())->where('subject_hash', '=', $hash)->value('revision'));
        expect($revision)->toBe(5)
            ->and($database->transactionLevel())->toBe(0);
    } finally {
        if ($created) {
            $schema->dropIfExists($tables->personalAccessTokens());
            $schema->dropIfExists($tables->personalAccessTokenSubjects());
            $schema->dropIfExists($tables->lockoutBudgets());
            foreach (array_reverse($tables->all()) as $table) {
                $schema->dropIfExists($table);
            }
            $schema->dropIfExists('foundation_pat_subject_migrations');
        }
        $database->disconnect();
        foreach (new FilesystemIterator($directory) as $file) {
            if (!$file instanceof \SplFileInfo) {
                throw new \UnexpectedValueException('Unexpected PAT fixture entry.');
            }
            unlink($file->getPathname());
        }
        rmdir($directory);
    }
})->with(['sqlite', 'mysql', 'mariadb', 'pgsql', 'mssql']);

it('persists full-width MFA recovery identities and retains records across repeated installation', function (string $driver): void {
    $directory = sys_get_temp_dir() . '/foundation-mfa-width-' . bin2hex(random_bytes(6));
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Unable to allocate the MFA width fixture.');
    }
    $fixture = new AuthContentionFixture(persistedAuthConnection($driver, $directory));
    $database = $fixture->factory->connection();
    $schema = new SchemaManager($database);
    $tables = $fixture->tables;
    $created = false;
    try {
        expect($schema->hasTable($tables->mfaFactors()))->toBeFalse();
        expect($schema->hasTable($tables->accounts()))->toBeFalse();
        $created = true;
        $migration = new AuthSchema($tables);
        $runner = new MigrationRunner($database, [$migration], table: 'foundation_mfa_width_migrations');
        expect($runner->run())->toBe([$migration->id()]);
        $database->table($tables->mfaFactors())->insert([
            'id' => 'legacy-factor', 'account_id' => 'owner', 'type' => 'totp',
            'label' => 'Existing factor', 'enabled' => 1, 'created_at' => 100, 'revision' => 9,
        ]);
        $factors = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerMfaFactorStore(
            new RuntimeStateContainer([DBLayerFactory::class => $fixture->factory]),
            $tables,
        );
        $codes = new \Infocyph\Foundation\Auth\Adapter\Otp\OtpRecoveryCodeStore($factors);
        $issuedAt = new \DateTimeImmutable('@1700000000');
        $digest = hash('sha256', 'recovery-test-code');
        expect($codes->replace('account:owner', [$digest], $issuedAt))->toMatchArray(['total' => 1, 'remaining' => 1])
            ->and($runner->run())->toBe([]);
        $id = 'otp-recovery-' . hash('sha256', 'owner');
        $legacyRevision = \foundationFixtureInteger($database->table($tables->mfaFactors())->where('id', '=', 'legacy-factor')->value('revision'));
        expect($database->table($tables->mfaFactors())->where('id', '=', $id)->value('id'))->toBe($id)
            ->and($legacyRevision)->toBe(9)
            ->and($codes->consume('account:owner', $digest, $issuedAt)['consumed'])->toBeTrue()
            ->and($codes->consume('account:owner', $digest, $issuedAt)['consumed'])->toBeFalse()
            ->and($codes->metadata('account:owner')['remaining'])->toBe(0);
    } finally {
        if ($created) {
            foreach (array_reverse($tables->all()) as $table) {
                $schema->dropIfExists($table);
            }
            $schema->dropIfExists('foundation_mfa_width_migrations');
        }
        $database->disconnect();
        foreach (new FilesystemIterator($directory) as $file) {
            if (!$file instanceof \SplFileInfo) {
                throw new \UnexpectedValueException('Unexpected MFA fixture entry.');
            }
            unlink($file->getPathname());
        }
        rmdir($directory);
    }
})->with(['sqlite', 'mysql', 'pgsql']);


it('keeps native OAuth replay, status and multi-key refresh claims inside the owning transaction', function (string $driver): void {
    $directory = sys_get_temp_dir() . '/foundation-oauth-claims-' . bin2hex(random_bytes(6));
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Unable to allocate the OAuth claims fixture.');
    }
    $configuration = persistedAuthConnection($driver, $directory);
    file_put_contents($directory . '/connection.json', json_encode($configuration, JSON_THROW_ON_ERROR));
    $fixture = new AuthContentionFixture($configuration);
    $database = $fixture->factory->connection();
    $schema = new SchemaManager($database);
    $tables = $fixture->tables;
    $created = false;

    try {
        foreach ($tables->oauth() as $table) {
            expect($schema->hasTable($table))->toBeFalse();
        }
        $created = true;
        new MigrationRunner($database, [new AuthSchema($tables), new AuthOAuthRevisionSchema($tables)], table: 'foundation_oauth_claim_migrations')->run();
        $services = new RuntimeStateContainer([DBLayerFactory::class => $fixture->factory]);
        $replay = new DBLayerEpicryptJwtReplayStore($services, $tables);
        $status = new DBLayerEpicryptAccessTokenStatusStore($services, $tables);
        $record = new OAuthAccessTokenStatusRecord('issuer', 'first', 'subject', 'client', 1_700_000_100);
        $refresh = new DBLayerEpicryptRefreshTokenStore($services, $tables);
        $codes = new DBLayerEpicryptAuthorizationCodeStore($services, $tables);
        $authorizations = new DBLayerEpicryptOAuthAuthorizationStore($services, $tables);
        $accounts = new DBLayerAccountStore($services, $tables);
        $accounts->save(new Account('subject', 'oauth-claim@example.test'));
        $code = new AuthorizationCodeRecord(str_repeat('D', 32), 'authorization-1', 1_700_000_100, hash('sha256', 'claim-code-state'));
        $authorization = new OAuthAuthorizationRecord(
            authorizationId: 'authorization-1',
            subject: 'subject',
            clientId: 'client',
            scopes: ['profile.read'],
            audiences: ['https://api.example.test'],
            authorizedAt: 1_700_000_000,
            expiresAt: 1_700_000_100,
        );
        $grant = new RefreshTokenGrant('authorization-1', 'subject', 'client', ['https://api.example.test'], ['profile.read'], 1_700_000_100);
        $first = new RefreshTokenRecord(str_repeat('A', 32), str_repeat('F', 43), $grant, 1_700_000_000, 1_700_000_099);
        $sameFamily = new RefreshTokenRecord(str_repeat('B', 32), $first->familyId, $grant, 1_700_000_001, 1_700_000_099);
        $second = new RefreshTokenRecord(str_repeat('B', 32), str_repeat('G', 43), $grant, 1_700_000_001, 1_700_000_099);

        $database->transaction(function () use ($replay, $status, $record, $refresh, $first, $sameFamily, $second, $codes, $code, $authorizations, $authorization, $accounts): void {
            expect($replay->consume('issuer', 'first', $record->expiresAt))->toBeTrue()
                ->and($replay->consume('issuer', 'first', $record->expiresAt))->toBeFalse()
                ->and($status->create($record))->toBeTrue()
                ->and($status->create($record))->toBeFalse()
                ->and($replay->consume('issuer', 'second', $record->expiresAt))->toBeTrue()
                ->and($status->find('issuer', 'first')?->subject)->toBe('subject')
                ->and($codes->create($code))->toBeTrue()
                ->and($codes->create($code))->toBeFalse()
                ->and($authorizations->create($authorization))->toBeTrue()
                ->and($authorizations->create($authorization))->toBeFalse()
                ->and($authorizations->bindAccountEpoch($authorization, 1, $accounts))->toBeTrue()
                ->and($authorizations->find('authorization-1')?->subject)->toBe('subject')
                ->and($refresh->create($first))->toBeTrue()
                ->and($refresh->create($first))->toBeFalse()
                ->and($refresh->create($sameFamily))->toBeFalse()
                ->and($refresh->create($second))->toBeTrue()
                ->and($refresh->inspect($second, 1_700_000_002))->toBe(RefreshTokenInspectionStatus::ACTIVE);
        });

        expect($replay->isRevoked('issuer', 'second', $record->expiresAt))->toBeTrue()
            ->and($replay->isRevoked('issuer', 'second', $record->expiresAt + 1))->toBeFalse()
            ->and($replay->isRevoked('issuer', 'SECOND', $record->expiresAt))->toBeFalse()
            ->and($replay->isRevoked('other-issuer', 'second', $record->expiresAt))->toBeFalse()
            ->and($replay->consume('issuer', 'second', $record->expiresAt + 1))->toBeFalse()
            ->and($replay->consume('other-issuer', 'second', $record->expiresAt))->toBeTrue()
            ->and($replay->isRevoked('other-issuer', 'second', $record->expiresAt))->toBeTrue()
            ->and($status->find('issuer', 'first')?->revokedAt)->toBeNull()
            ->and($database->transactionLevel())->toBe(0);

        expect(fn() => $status->revoke('issuer', 'first', 0))->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class)
            ->and($status->find('issuer', 'first')?->revokedAt)->toBeNull();
        $statusId = hash('sha256', "foundation.oauth.access-status\0issuer\0first");
        $database->table($tables->oauthAccessStatuses())->where('id', '=', $statusId)->update(['issuer' => 'different-issuer']);
        expect(fn() => $status->revoke('issuer', 'first', 1_700_000_003))->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class);
        $database->table($tables->oauthAccessStatuses())->where('id', '=', $statusId)->update(['issuer' => 'issuer']);
        expect($status->find('issuer', 'first')?->revokedAt)->toBeNull()
            ->and($status->revoke('issuer', 'missing', 1_700_000_003))->toBeNull();

        expect(fn() => $authorizations->revoke('authorization-1', 1_699_999_999))->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class)
            ->and($authorizations->find('authorization-1')?->revokedAt)->toBeNull()
            ->and($authorizations->find('AUTHORIZATION-1'))->toBeNull()
            ->and($authorizations->revokeWithResult('AUTHORIZATION-1', 1_700_000_003))->toBe(['record' => null, 'changed' => false])
            ->and($authorizations->find('authorization-1')?->revokedAt)->toBeNull();
        foreach (['account_id', 'expires_at'] as $requiredColumn) {
            expect(fn() => $database->table($tables->oauthAuthorizations())->where('id', '=', 'authorization-1')->update([$requiredColumn => null]))
                ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        }
        $database->table($tables->oauthAuthorizations())->where('id', '=', 'authorization-1')->update(['account_id' => '']);
        expect(fn() => $authorizations->revoke('authorization-1', 1_700_000_003))->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class);
        $database->table($tables->oauthAuthorizations())->where('id', '=', 'authorization-1')->update(['account_id' => 'subject']);
        expect($authorizations->find('authorization-1')?->revokedAt)->toBeNull()
            ->and($authorizations->revoke('unknown-authorization', 1_700_000_003))->toBeNull();

        $caseCode = new AuthorizationCodeRecord(strtolower($code->codeId), $code->authorizationId, $code->expiresAt, $code->stateDigest);
        $caseAuthorization = new AuthorizationCodeRecord($code->codeId, strtoupper($code->authorizationId), $code->expiresAt, $code->stateDigest);
        expect($codes->consume($caseCode, 1_700_000_003))->toBe(AuthorizationCodeConsumeStatus::INVALID)
            ->and($codes->consume($caseAuthorization, 1_700_000_003))->toBe(AuthorizationCodeConsumeStatus::INVALID)
            ->and($codes->consume($code, $code->expiresAt))->toBe(AuthorizationCodeConsumeStatus::EXPIRED)
            ->and($codes->consume($code, 1_700_000_003))->toBe(AuthorizationCodeConsumeStatus::CONSUMED)
            ->and($codes->consume($code, 1_700_000_004))->toBe(AuthorizationCodeConsumeStatus::REPLAYED);

        $clientStore = new DBLayerOAuthClientStore($services, $tables);
        $client = new OAuthClient('client-row', 'client', OAuthClientType::Public, OAuthClientAuthenticationMethod::None, null, [], [], true, 1_700_000_000, 1_700_000_000);
        $uris = ['https://client.example.test/a', 'https://client.example.test/b'];
        $clientStore->register($client, $uris, ['profile.read', 'profile.write']);
        expect($clientStore->redirectUris('client'))->toEqualCanonicalizing($uris)
            ->and($clientStore->scopes('client'))->toBe(['profile.read', 'profile.write'])
            ->and($clientStore->find('CLIENT'))->toBeNull()
            ->and($clientStore->redirectUris('CLIENT'))->toBe([])
            ->and($clientStore->scopes('CLIENT'))->toBe([]);
        $wrongIdentity = new OAuthClient('other-row', 'client', OAuthClientType::Public, OAuthClientAuthenticationMethod::None, null, [], [], false, 1_700_000_000, 1_700_000_001);
        $wrongCase = new OAuthClient('client-row', 'CLIENT', OAuthClientType::Public, OAuthClientAuthenticationMethod::None, null, [], [], false, 1_700_000_000, 1_700_000_001);
        $wrongCreatedAt = new OAuthClient('client-row', 'client', OAuthClientType::Public, OAuthClientAuthenticationMethod::None, null, [], [], false, 1_700_000_001, 1_700_000_001);
        foreach ([$client, $wrongIdentity, $wrongCase, $wrongCreatedAt] as $wrongRecord) {
            expect(fn() => $clientStore->register($wrongRecord, [], []))->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class);
        }
        expect($clientStore->find('client')?->id)->toBe('client-row')
            ->and($clientStore->find('client')?->enabled)->toBeTrue()
            ->and($clientStore->find('client')?->createdAt)->toBe(1_700_000_000);
        expect(fn() => $clientStore->replaceRedirectUris('client', [$uris[0], $uris[0]], 1_700_000_001))->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class)
            ->and($clientStore->redirectUris('client'))->toEqualCanonicalizing($uris);
        expect(fn() => $clientStore->replaceRedirectUris('client', ["https://client.example.test/\0"], 1_700_000_001))->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class)
            ->and($clientStore->redirectUris('client'))->toEqualCanonicalizing($uris);
        foreach (['CLIENT', 'missing-client'] as $wrongClient) {
            expect(fn() => $clientStore->replaceRedirectUris($wrongClient, [], 1_700_000_001))
                ->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class)
                ->and(fn() => $clientStore->replaceScopes($wrongClient, [], 1_700_000_001))
                ->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class);
        }
        expect($clientStore->redirectUris('client'))->toEqualCanonicalizing($uris)
            ->and($clientStore->scopes('client'))->toBe(['profile.read', 'profile.write']);
        $clientStore->replaceScopes('client', ['0', 'profile.read'], 1_700_000_001);
        expect($clientStore->scopes('client'))->toBe(['0', 'profile.read']);
        $clientStore->replaceScopes('client', [], 1_700_000_001);
        expect($clientStore->scopes('client'))->toBe([]);
        expect($authorizations->create(new OAuthAuthorizationRecord(
            authorizationId: 'authorization-case',
            subject: 'subject',
            clientId: 'CLIENT',
            scopes: ['profile.read'],
            audiences: ['https://api.example.test'],
            authorizedAt: 1_700_000_001,
            expiresAt: 1_700_000_100,
        )))->toBeTrue();
        expect($clientStore->list(1)[0]->clientId)->toBe('client')
            ->and($authorizations->recent(1, 'CLIENT')[0]->authorizationId)->toBe('authorization-case')
            ->and($authorizations->recent(1, 'client')[0]->authorizationId)->toBe('authorization-1')
            ->and($authorizations->recent(1, 'unrelated'))->toBe([]);

        $secretClient = new OAuthClient('secret-row', 'secret-client', OAuthClientType::Confidential, OAuthClientAuthenticationMethod::ClientSecretBasic, 'old-hash', [OAuthGrantType::ClientCredentials], ['api'], true, 1_700_000_000, 1_700_000_000);
        $clientStore->register($secretClient, [], []);
        expect($clientStore->replaceSecretHash($secretClient, 'rotated-hash', 1_700_000_001))->toBeTrue()
            ->and($clientStore->replaceSecretHash($secretClient, 'stale-rehash', 1_700_000_001))->toBeFalse()
            ->and($clientStore->setEnabled('SECRET-CLIENT', false, 1_700_000_002))->toBeFalse()
            ->and($clientStore->setEnabled('secret-client', false, 1_700_000_002))->toBeTrue();
        $disabledClient = $clientStore->find('secret-client');
        \PHPUnit\Framework\Assert::assertInstanceOf(OAuthClient::class, $disabledClient);
        expect($disabledClient->secretHash)->toBe('rotated-hash')
            ->and($clientStore->replaceSecretHash($disabledClient, 'disabled-rehash', 1_700_000_003))->toBeFalse()
            ->and($clientStore->setEnabled('secret-client', true, 1_700_000_003))->toBeTrue()
            ->and($clientStore->find('secret-client')?->secretHash)->toBe('rotated-hash');

        // Force an unrelated secondary unique-key conflict without changing
        // the new record's ID. It must propagate, not return a duplicate ID.
        $third = new RefreshTokenRecord(str_repeat('C', 32), str_repeat('H', 43), $grant, 1_700_000_002, 1_700_000_099);
        $database->table($tables->oauthRefreshTokens())
            ->where('id', '=', $second->tokenId)
            ->update(['token_hash' => hash('sha256', "epicrypt-refresh\0" . $third->tokenId)]);
        expect(fn() => $refresh->create($third))->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($refresh->inspect($third, 1_700_000_003))->toBe(RefreshTokenInspectionStatus::INVALID)
            ->and($refresh->inspect($first, 1_700_000_003))->toBe(RefreshTokenInspectionStatus::ACTIVE);

        foreach ([0, -1] as $invalidTimestamp) {
            expect($refresh->revokeFamily($first->tokenId, $invalidTimestamp))->toBeFalse()
                ->and($refresh->revokeAuthorization('authorization-1', $invalidTimestamp))->toBe(0)
                ->and($refresh->inspect($first, 1_700_000_003))->toBe(RefreshTokenInspectionStatus::ACTIVE)
                ->and($refresh->inspect($second, 1_700_000_003))->toBe(RefreshTokenInspectionStatus::ACTIVE);
        }

        if ($driver === 'sqlite') {
            $replayQuery = $database->table($tables->oauthReplayStates())->where('id', '=', hash('sha256', "foundation.oauth.replay\0issuer\0first"));
            $replayQuery->update(['expires_at' => 'malformed']);
            expect($replay->isRevoked('issuer', 'first', $record->expiresAt))->toBeTrue();
            $replayQuery->update(['expires_at' => $record->expiresAt]);
            $statusQuery = $database->table($tables->oauthAccessStatuses())->where('id', '=', hash('sha256', "foundation.oauth.access-status\0issuer\0first"));
            $statusQuery->update(['revoked_at' => 'malformed']);
            expect(fn() => $status->find('issuer', 'first'))->toThrow(RuntimeException::class);
            $statusQuery->update(['revoked_at' => null]);
            expect($status->find('issuer', 'first')?->revokedAt)->toBeNull();

            $familyQuery = $database->table($tables->oauthRefreshFamilies())->where('id', '=', $first->familyId);
            $familyQuery->update(['expires_at' => $first->grant->expiresAt + 1]);
            expect($refresh->inspect($first, 1_700_000_003))->toBe(RefreshTokenInspectionStatus::INVALID);
            $familyQuery->update(['expires_at' => $first->grant->expiresAt]);

            $authorizationQuery = $database->table($tables->oauthAuthorizations())->where('id', '=', 'authorization-1');
            $authorizationQuery->update(['security_epoch' => 1.5]);
            expect($authorizations->findBound('authorization-1'))->toBeNull()
                ->and($codes->consume($code, 1_700_000_003))->toBe(AuthorizationCodeConsumeStatus::INVALID)
                ->and($refresh->inspect($first, 1_700_000_003))->toBe(RefreshTokenInspectionStatus::REVOKED);
            $authorizationQuery->update(['security_epoch' => 1, 'scopes' => '{}']);
            expect($authorizations->findBound('authorization-1'))->toBeNull()
                ->and($codes->consume($code, 1_700_000_003))->toBe(AuthorizationCodeConsumeStatus::INVALID)
                ->and($refresh->inspect($first, 1_700_000_003))->toBe(RefreshTokenInspectionStatus::REVOKED);
            $authorizationQuery->update(['scopes' => json_encode($authorization->scopes, JSON_THROW_ON_ERROR)]);

            $codeQuery = $database->table($tables->oauthAuthorizationCodeStates())->where('id', '=', $code->codeId);
            $codeQuery->update(['consumed_at' => 'malformed']);
            expect($codes->consume($code, 1_700_000_003))->toBe(AuthorizationCodeConsumeStatus::INVALID);
            $codeQuery->update(['consumed_at' => null]);

            $refreshQuery = $database->table($tables->oauthRefreshTokens())->where('id', '=', $first->tokenId);
            $refreshQuery->update(['idle_expires_at' => 'malformed']);
            expect($refresh->inspect($first, 1_700_000_003))->toBe(RefreshTokenInspectionStatus::INVALID);
            $refreshQuery->update(['idle_expires_at' => $first->idleExpiresAt, 'audiences' => '{}']);
            expect($refresh->inspect($first, 1_700_000_003))->toBe(RefreshTokenInspectionStatus::INVALID);
            $refreshQuery->update(['audiences' => json_encode($first->grant->audiences, JSON_THROW_ON_ERROR)]);
            expect($refresh->inspect($first, 1_700_000_003))->toBe(RefreshTokenInspectionStatus::ACTIVE);
        }

        $successor = new RefreshTokenRecord(str_repeat('E', 32), $first->familyId, $grant, 1_700_000_003, 1_700_000_099);
        expect($refresh->rotate($first, $successor, 'client', null, 1_700_000_003))->toBe(RefreshTokenRotationStatus::ROTATED)
            ->and($refresh->inspect($first, 1_700_000_004))->toBe(RefreshTokenInspectionStatus::CONSUMED)
            ->and($refresh->revokeFamily($first->tokenId, 1_700_000_004))->toBeTrue()
            ->and($refresh->inspect($successor, 1_700_000_005))->toBe(RefreshTokenInspectionStatus::REVOKED)
            ->and($refresh->revokeAuthorization('authorization-1', 1_700_000_005))->toBe(1)
            ->and($refresh->inspect($second, 1_700_000_006))->toBe(RefreshTokenInspectionStatus::REVOKED)
            ->and($refresh->revokeAuthorization('authorization-1', 1_700_000_006))->toBe(0)
            ->and($status->revoke('issuer', 'first', 1_700_000_005)?->revokedAt)->toBe(1_700_000_005)
            ->and($status->revoke('issuer', 'first', 1_700_000_006)?->revokedAt)->toBe(1_700_000_005)
            ->and($authorizations->revoke('authorization-1', 1_700_000_005)?->revokedAt)->toBe(1_700_000_005)
            ->and($authorizations->revoke('authorization-1', 1_700_000_006)?->revokedAt)->toBe(1_700_000_005);

        // Independent connections race code consumption and refresh rotation
        // against the owning account's password reset in separate ceremonies.
        foreach (['oauth-code-epoch', 'oauth-refresh-epoch'] as $kind) {
            expect($accounts->createIfAbsent(new Account($kind, $kind . '@example.test')))->toBeTrue();
            $epochAuthorization = new OAuthAuthorizationRecord(
                authorizationId: $kind,
                subject: $kind,
                clientId: 'client',
                scopes: ['profile.read'],
                audiences: ['https://api.example.test'],
                authorizedAt: 1_700_000_000,
                expiresAt: 1_700_000_100,
            );
            expect($authorizations->create($epochAuthorization))->toBeTrue()
                ->and($authorizations->bindAccountEpoch($epochAuthorization, 1, $accounts))->toBeTrue();
            if ($kind === 'oauth-code-epoch') {
                $epochCode = AuthContentionFixture::oauthEpochCode();
                expect($codes->create($epochCode))->toBeTrue();
                $changed = runPersistedAuthEpochRace($directory, $kind);
                $consumedAt = $database->table($tables->oauthAuthorizationCodeStates())->where('id', '=', $epochCode->codeId)->value('consumed_at');
                expect($changed ? \foundationFixtureInteger($consumedAt) : $consumedAt)->toBe($changed ? 1_700_000_003 : null)
                    ->and($codes->consume($epochCode, 1_700_000_004))->toBe(AuthorizationCodeConsumeStatus::INVALID);
            } else {
                $epochRefresh = AuthContentionFixture::oauthEpochRefresh();
                $replacement = AuthContentionFixture::oauthEpochRefresh(true);
                expect($refresh->create($epochRefresh))->toBeTrue();
                $changed = runPersistedAuthEpochRace($directory, $kind);
                expect($refresh->inspect($epochRefresh, 1_700_000_004))->toBe($changed ? RefreshTokenInspectionStatus::CONSUMED : RefreshTokenInspectionStatus::REVOKED)
                    ->and($refresh->inspect($replacement, 1_700_000_004))->toBe($changed ? RefreshTokenInspectionStatus::REVOKED : RefreshTokenInspectionStatus::INVALID)
                    ->and($refresh->rotate($epochRefresh, $replacement, 'client', null, 1_700_000_004))->toBe(RefreshTokenRotationStatus::REVOKED);
            }
            expect($accounts->findById($kind)?->securityEpoch())->toBe(2)
                ->and($authorizations->bindAccountEpoch($epochAuthorization, 2, $accounts))->toBeFalse();
        }
    } finally {
        if ($created) {
            foreach (array_reverse($tables->oauth()) as $table) {
                $schema->dropIfExists($table);
            }
            foreach (array_reverse($tables->all()) as $table) {
                $schema->dropIfExists($table);
            }
            $schema->dropIfExists('foundation_oauth_claim_migrations');
        }
        $database->disconnect();
        foreach (new FilesystemIterator($directory) as $file) {
            if (!$file instanceof \SplFileInfo) {
                throw new \UnexpectedValueException('Unexpected OAuth claim fixture entry.');
            }
            unlink($file->getPathname());
        }
        rmdir($directory);
    }
})->with(['sqlite', 'mysql', 'mariadb', 'pgsql', 'mssql']);


it('claims absent MFA and passkey revisions without poisoning the owning transaction', function (string $driver): void {
    $directory = sys_get_temp_dir() . '/foundation-factor-claims-' . bin2hex(random_bytes(6));
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Unable to allocate the factor claim fixture.');
    }
    $configuration = persistedAuthConnection($driver, $directory);
    file_put_contents($directory . '/connection.json', json_encode($configuration, JSON_THROW_ON_ERROR));
    $fixture = new AuthContentionFixture($configuration);
    $database = $fixture->factory->connection();
    $schema = new SchemaManager($database);
    $tables = $fixture->tables;
    $created = false;

    try {
        foreach ($tables->all() as $table) {
            expect($schema->hasTable($table))->toBeFalse();
        }
        $created = true;
        new MigrationRunner($database, [new AuthSchema($tables)], table: 'foundation_factor_claim_migrations')->run();
        $services = new RuntimeStateContainer([DBLayerFactory::class => $fixture->factory]);
        $factors = new DBLayerMfaFactorStore($services, $tables);
        $passkeys = new DBLayerPasskeyCredentialStore($services, $tables, new SystemClock());
        $factor = new MfaFactor('factor-1', 'owner', 'totp', 'first', false, 100);
        $credential = new PasskeyCredential('passkey-1', 'owner', 'credential-1', null, 'public-key', 0, [], 100);
        $updatedFactor = $factor->activated();
        $updatedCredential = $credential->used(1, 101);

        $accounts = new DBLayerAccountStore($services, $tables);
        $accounts->createIfAbsent(new Account('mfa-enroll-owner', 'mfa-enroll-owner@example.test'));
        $owner = new \Infocyph\Foundation\Auth\Adapter\Otp\OtpRecoveryCodeStore($factors);
        $recovery = new \Infocyph\Foundation\Auth\Adapter\Otp\OtpRecoveryCodeService($owner, str_repeat('k', 32));
        $enrolled = new MfaFactor('enrollment-primary', 'mfa-enroll-owner', 'totp', 'Primary', false, 100);
        expect($factors->enrollForAccount($enrolled, 2, $accounts, $recovery, 2)->successful())->toBeFalse()
            ->and($factors->findForAccount('mfa-enroll-owner'))->toBe([]);
        $result = $factors->enrollForAccount($enrolled, 1, $accounts, $recovery, 2);
        expect($result->successful())->toBeTrue()
            ->and($result->recoveryCodes)->toHaveCount(2)
            ->and($factors->findForAccount('mfa-enroll-owner'))->toHaveCount(2);

        $failed = new MfaFactor('enrollment-failed', 'mfa-enroll-owner', 'totp', 'Failed', false, 101);
        $invalid = new \Infocyph\Foundation\Auth\Adapter\Otp\OtpRecoveryCodeService($owner, str_repeat('k', 32), codeLength: 5);
        expect(fn() => $factors->enrollForAccount($failed, 1, $accounts, $invalid, 2))
            ->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class);
        expect($factors->findFactor('mfa-enroll-owner', $failed->id))->toBeNull()
            ->and($factors->findForAccount('mfa-enroll-owner'))->toHaveCount(2)
            ->and($recovery->verify('mfa-enroll-owner', $result->recoveryCodes[0], 1)->verified)->toBeTrue();
        $accounts->updatePasswordHash('mfa-enroll-owner', 'reset');
        expect($factors->activateForAccount($enrolled, 1, $accounts))->toBeFalse()
            ->and($factors->findFactor('mfa-enroll-owner', $enrolled->id)?->enabled)->toBeFalse()
            ->and($factors->activateForAccount($enrolled, 2, $accounts))->toBeTrue()
            ->and($factors->findFactor('mfa-enroll-owner', $enrolled->id)?->enabled)->toBeTrue();
        $active = $factors->findFactor('mfa-enroll-owner', $enrolled->id);
        \PHPUnit\Framework\Assert::assertNotNull($active);
        expect($factors->regenerateForAccount($enrolled, 2, $accounts, $recovery, 1)->successful())->toBeFalse()
            ->and($factors->regenerateForAccount($active, 1, $accounts, $recovery, 1)->successful())->toBeFalse();
        $regenerated = $factors->regenerateForAccount($active, 2, $accounts, $recovery, 1);
        expect($regenerated->successful())->toBeTrue()
            ->and($recovery->verify('mfa-enroll-owner', $result->recoveryCodes[1], 1)->verified)->toBeFalse()
            ->and($recovery->verify('mfa-enroll-owner', $regenerated->recoveryCodes[0], 2)->verified)->toBeTrue();


        expect($accounts->createIfAbsent(new Account('mfa-required-owner', 'mfa-required@example.test', AccountStatus::MFA_ENROLLMENT_REQUIRED)))->toBeTrue();
        $requiredFactor = new MfaFactor('mfa-required-primary', 'mfa-required-owner', 'totp', 'Primary', true, 100);
        $required = $factors->enrollForAccount($requiredFactor, 1, $accounts, $recovery, 1);
        expect($required->successful())->toBeTrue()
            ->and($factors->regenerateForAccount($requiredFactor, 1, $accounts, $recovery, 1)->successful())->toBeFalse()
            ->and(fn() => $factors->regenerateForAccount($requiredFactor, 1, $accounts, $invalid, 1, true))->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class)
            ->and($accounts->findById('mfa-required-owner')?->status())->toBe(AccountStatus::MFA_ENROLLMENT_REQUIRED);
        $completed = $factors->regenerateForAccount($requiredFactor, 1, $accounts, $recovery, 1, true);
        expect($completed->successful())->toBeTrue()
            ->and($accounts->findById('mfa-required-owner')?->securityEpoch())->toBe(2)
            ->and($accounts->findById('mfa-required-owner')?->status())->toBe(AccountStatus::ACTIVE)
            ->and($recovery->verify('mfa-required-owner', $required->recoveryCodes[0], 1)->verified)->toBeFalse()
            ->and($recovery->verify('mfa-required-owner', $completed->recoveryCodes[0], 2)->verified)->toBeTrue();

        expect($accounts->createIfAbsent(new Account('mfa-enroll-claim', 'mfa-enroll-claim@example.test')))->toBeTrue();
        $firstWon = runPersistedAuthEpochRace($directory, 'mfa-enroll-claim');
        expect($factors->findFactor('mfa-enroll-claim', 'mfa-enroll-claim-primary')?->label)->toBe($firstWon ? 'first' : 'second')
            ->and($factors->findForAccount('mfa-enroll-claim'))->toHaveCount(2)
            ->and($owner->metadata('account-epoch:1:mfa-enroll-claim')['remaining'])->toBe(1);

        expect($accounts->createIfAbsent(new Account('mfa-enroll-epoch', 'mfa-enroll-epoch@example.test')))->toBeTrue();
        $enrollmentWon = runPersistedAuthEpochRace($directory, 'mfa-enroll-epoch');
        expect($accounts->findById('mfa-enroll-epoch')?->securityEpoch())->toBe(2)
            ->and($factors->findForAccount('mfa-enroll-epoch'))->toHaveCount($enrollmentWon ? 2 : 0)
            ->and($owner->metadata('account-epoch:2:mfa-enroll-epoch')['remaining'])->toBe(0);

        $database->transaction(function () use ($factors, $passkeys, $factor, $credential, $updatedFactor, $updatedCredential): void {
            expect($factors->compareAndSwap(null, $updatedFactor))->toBeFalse()
                ->and($factors->compareAndSwap(null, $factor))->toBeTrue()
                ->and($factors->compareAndSwap(null, $factor))->toBeFalse()
                ->and($factors->compareAndSwap($factor, $updatedFactor))->toBeTrue()
                ->and($factors->compareAndSwap($factor, $updatedFactor))->toBeFalse()
                ->and($passkeys->compareAndSwap(null, $updatedCredential))->toBeFalse()
                ->and($passkeys->compareAndSwap(null, $credential))->toBeTrue()
                ->and($passkeys->compareAndSwap(null, $credential))->toBeFalse()
                ->and($passkeys->compareAndSwap($credential, $updatedCredential))->toBeTrue()
                ->and($passkeys->compareAndSwap($credential, $updatedCredential))->toBeFalse();
        });

        $foreignFactor = new MfaFactor($factor->id, 'other', $factor->type, $factor->label, true, 100, revision: 2);
        $forgedFactor = new MfaFactor($factor->id, 'OWNER', $factor->type, $factor->label, true, 100, revision: 1);
        $changedType = new MfaFactor($factor->id, 'owner', 'hotp', $factor->label, true, 100, revision: 2);
        $changedCreatedAt = new MfaFactor($factor->id, 'owner', $factor->type, $factor->label, true, 101, revision: 2);
        expect($factors->compareAndSwap($updatedFactor, $foreignFactor))->toBeFalse()
            ->and($factors->compareAndSwap($forgedFactor, $forgedFactor->activated()))->toBeFalse()
            ->and($factors->compareAndSwap($updatedFactor, $changedType))->toBeFalse()
            ->and($factors->compareAndSwap($updatedFactor, $changedCreatedAt))->toBeFalse()
            ->and($factors->findFactor('owner', $factor->id)?->revision)->toBe(1)
            ->and($factors->findForAccount('other'))->toBe([]);

        $wrongCaseFactor = new MfaFactor('FACTOR-1', 'owner', 'totp', 'first', true, 100, revision: 1);
        expect($factors->remove($wrongCaseFactor))->toBeFalse()
            ->and($factors->remove($forgedFactor))->toBeFalse()
            ->and($factors->remove($factor))->toBeFalse();
        expect(fn() => $factors->save($factor))->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($factors->findFactor('owner', $factor->id)?->revision)->toBe(1);

        $foreignCredential = new PasskeyCredential($credential->id, 'other', $credential->credentialId, null, $credential->publicKey, 1, [], 100, revision: 1);
        $wrongCaseCredential = new PasskeyCredential('PASSKEY-1', 'owner', $credential->credentialId, null, $credential->publicKey, 1, [], 100, revision: 1);
        $changedKey = new PasskeyCredential($credential->id, 'owner', $credential->credentialId, null, 'replacement-key', 2, [], 100, revision: 2);
        expect($passkeys->compareAndSwap($foreignCredential, $foreignCredential->used(2, 102)))->toBeFalse()
            ->and($passkeys->compareAndSwap($wrongCaseCredential, $wrongCaseCredential->used(2, 102)))->toBeFalse()
            ->and($passkeys->compareAndSwap($updatedCredential, $changedKey))->toBeFalse()
            ->and($passkeys->findByCredentialId($credential->credentialId)?->revision)->toBe(1);

        $collision = new PasskeyCredential('passkey-2', 'other', $credential->credentialId, null, 'other-key', 0, [], 100);
        expect($passkeys->compareAndSwap(null, $collision))->toBeFalse()
            ->and($passkeys->findForAccount('other'))->toBe([])
            ->and($passkeys->findByCredentialId($credential->credentialId)?->revision)->toBe(1)
            ->and($factors->findForAccount('owner')[0]->revision)->toBe(1)
            ->and($factors->findFactor('owner', 'factor-1')?->revision)->toBe(1)
            ->and($factors->findFactor('OWNER', 'factor-1'))->toBeNull()
            ->and($factors->findFactor('owner', 'FACTOR-1'))->toBeNull()
            ->and($factors->findForAccount('OWNER'))->toBe([])
            ->and($database->transactionLevel())->toBe(0);

        expect($factors->remove($updatedFactor))->toBeTrue()
            ->and($factors->findFactor('owner', $factor->id))->toBeNull()
            ->and($factors->findForAccount('owner'))->toBe([])
            ->and($factors->compareAndSwap(null, $factor))->toBeFalse()
            ->and($factors->compareAndSwap($updatedFactor, $updatedFactor->activated()))->toBeFalse()
            ->and(fn() => $factors->save($factor))->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->mfaFactors())->where('id', '=', $factor->id)->value('metadata'))->toBeNull();

        $passkeys->save(new PasskeyCredential('passkey-alias', 'owner', $credential->id, null, 'other-key', 0, [], 100));
        $passkeys->revoke('passkey-alias');
        expect($passkeys->findByCredentialId($credential->id))->not->toBeNull();
        $passkeys->revoke($credential->id);
        expect($passkeys->findByCredentialId($credential->id))->toBeNull()
            ->and($passkeys->findByCredentialId($credential->credentialId)?->revision)->toBe(1);
        $passkeys->revoke('PASSKEY-1');
        $passkeys->revoke('CREDENTIAL-1');
        expect($passkeys->findForAccount('OWNER'))->toBe([])
            ->and($passkeys->findByCredentialId('CREDENTIAL-1'))->toBeNull()
            ->and($passkeys->findByCredentialId($credential->credentialId)?->revision)->toBe(1);
        $passkeys->revoke($credential->credentialId);
        $passkeys->revoke($credential->credentialId);
        expect(fn() => $passkeys->save($credential))->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        expect($passkeys->compareAndSwap(null, $credential))->toBeFalse()
            ->and($passkeys->compareAndSwap(null, $collision))->toBeFalse()
            ->and($passkeys->compareAndSwap($updatedCredential, $updatedCredential->used(2, 102)))->toBeFalse()
            ->and($passkeys->findByCredentialId($credential->credentialId))->toBeNull()
            ->and(\foundationFixtureInteger($database->table($tables->passkeyCredentials())->where('id', '=', $credential->id)->value('revision')))->toBe(2);
    } finally {
        if ($created) {
            foreach (array_reverse($tables->all()) as $table) {
                $schema->dropIfExists($table);
            }
            $schema->dropIfExists('foundation_factor_claim_migrations');
        }
        $database->disconnect();
        foreach (new FilesystemIterator($directory) as $file) {
            if (!$file instanceof \SplFileInfo) {
                throw new \UnexpectedValueException('Unexpected factor claim fixture entry.');
            }
            unlink($file->getPathname());
        }
        rmdir($directory);
    }
})->with(['sqlite', 'mysql', 'pgsql']);

/** @throws \Throwable */
function insertTargetAuthIdentifier(\Infocyph\DBLayer\Connection\Connection $database, string $table, string $id, string $value, int $length): bool
{
    $stream = fopen('php://memory', 'w+b');
    if ($stream === false) {
        throw new RuntimeException('Unable to allocate identifier bytes.');
    }
    try {
        if (fwrite($stream, $value) !== strlen($value) || !rewind($stream)) {
            throw new RuntimeException('Unable to prepare identifier bytes.');
        }

        return $database->table($table)->insert([
            'id' => $id,
            'account_id' => 'account-a',
            'realm_id' => 'realm-a',
            'type' => 'username',
            'identifier' => $value,
            'normalized_identifier' => $stream,
            'normalized_length' => $length,
            'created_at' => 100,
            'updated_at' => 100,
        ]);
    } finally {
        fclose($stream);
    }
}

it('qualifies the target identity DDL with native constraints in an isolated namespace', function (string $driver): void {
    $directory = sys_get_temp_dir() . '/foundation-identity-ddl-' . bin2hex(random_bytes(8));
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Unable to allocate identity schema fixture.');
    }
    $configuration = persistedAuthConnection($driver, $directory);
    $configuration['prefix'] = 'fiam_' . bin2hex(random_bytes(4)) . '_';
    $fixture = new AuthContentionFixture($configuration);
    $database = $fixture->factory->connection();
    $schema = new SchemaManager($database);
    $tables = $fixture->tables;
    $target = new \Infocyph\Foundation\Database\AuthSchema\AuthTargetSchema($tables, personalAccessTokensEnabled: true, oauthEnabled: true);
    $runner = new MigrationRunner(
        $database,
        $target->migrations(),
        table: 'foundation_identity_migrations',
    );

    try {
        $core = new \Infocyph\Foundation\Database\AuthSchema\AuthTargetSchema($tables);
        $patOnly = new \Infocyph\Foundation\Database\AuthSchema\AuthTargetSchema($tables, personalAccessTokensEnabled: true);
        $oauthOnly = new \Infocyph\Foundation\Database\AuthSchema\AuthTargetSchema($tables, oauthEnabled: true);
        expect($core->blueprints($schema))->toHaveCount(35)
            ->and($patOnly->blueprints($schema))->toHaveCount(37)
            ->and($oauthOnly->blueprints($schema))->toHaveCount(45)
            ->and($target->blueprints($schema))->toHaveCount(47)
            ->and(array_keys($target->blueprints($schema)))->toBe([
                ...$tables->identity(),
                ...$tables->scopedAuthorization(),
                ...$tables->permissionAuthorization(),
                ...$tables->sessionSecurity(),
                ...$tables->recoverySecurity(),
                ...$tables->tokenSecurity(),
                ...$tables->factorSecurity(),
                ...$tables->operationalSecurity(),
                ...$tables->personalAccess(),
                ...$tables->oauthGrantV2(),
                ...$tables->oauthTokenV2(),
            ]);
        expect($target->columnAndPrimaryKeyDifferences($schema))->toHaveCount(47)
            ->and($target->sessionIntegrityDifferences($schema))->toBe([]);
        $state = new \Infocyph\Foundation\Database\AuthSchema\AuthTargetMigrationState($tables);
        $ledger = 'foundation_identity_migrations';
        $repository = new \Infocyph\DBLayer\Migration\MigrationRepository($database, $ledger);
        $initial = $state->inspect($schema, $core, $ledger);
        expect($initial['pending'])->toHaveCount(8)
            ->and($initial['blockers'])->toBe([])
            ->and($schema->hasTable($ledger))->toBeFalse()
            ->and($state->readiness($schema, $core, $ledger))->toBe([
                'ready' => false,
                'pending' => $initial['pending'],
                'differences' => [],
                'blockers' => [],
            ]);

        $schema->create($tables->accounts(), static function (\Infocyph\DBLayer\Schema\Blueprint $table): void {
            $table->string('id', 64)->primary();
        });
        expect($database->table($tables->accounts())->insert(['id' => 'legacy-account']))->toBeTrue()
            ->and($state->inspect($schema, $core, $ledger)['blockers'])->toBe(['unowned_table:' . $tables->accounts()])
            ->and($database->table($tables->accounts())->where('id', '=', 'legacy-account')->value('id'))->toBe('legacy-account');
        $schema->dropIfExists($tables->accounts());

        $repository->ensureExists();
        $first = $core->migrations()[0]->id();
        $repository->beginApply($first, 1);
        expect($state->inspect($schema, $core, $ledger))->toBe(['pending' => [], 'blockers' => ['interrupted:' . $first]])
            ->and($repository->interrupted())->toHaveCount(1)
            ->and($schema->hasTable($tables->users()))->toBeFalse();
        $repository->clearInterruptedApply($first, 1);
        $repository->log('unexpected_migration', 1);
        expect($state->inspect($schema, $core, $ledger)['blockers'])->toBe(['unknown_migration:unexpected_migration']);
        $repository->delete('unexpected_migration');

        $interruptedMigration = new class($core->migrations()[0], $tables->users()) implements \Infocyph\DBLayer\Migration\Migration {
            public function __construct(
                private readonly \Infocyph\Foundation\Database\AuthSchema\AuthTargetMigration $original,
                private readonly string $table,
            ) {}

            /**
             * @throws \Throwable
             */
            #[\Override]
            public function down(SchemaManager $schema, \Infocyph\DBLayer\Migration\MigrationContext $context): void
            {
                $schema->dropIfExists($this->table);
                $context->checkpoint();
            }

            #[\Override]
            public function id(): string
            {
                return $this->original->id();
            }

            /**
             * @throws \Throwable
             */
            #[\Override]
            public function up(SchemaManager $schema, \Infocyph\DBLayer\Migration\MigrationContext $context): void
            {
                $schema->create($this->table, $this->original->definitions($schema)[$this->table]);
                $context->checkpoint();

                throw new RuntimeException('Injected staged DDL failure.');
            }
        };
        $interruptedRunner = new MigrationRunner($database, [$interruptedMigration], table: $ledger);
        expect(fn() => $interruptedRunner->run())->toThrow(\Infocyph\DBLayer\Exceptions\MigrationException::class, 'Injected staged DDL failure.');
        if ($schema->supportsTransactionalDdl()) {
            expect($schema->hasTable($tables->users()))->toBeFalse()
                ->and($interruptedRunner->interrupted())->toBe([])
                ->and($state->inspect($schema, $core, $ledger))->toBe($initial);
        } else {
            expect($schema->hasTable($tables->users()))->toBeTrue()
                ->and($interruptedRunner->interrupted()[0])->toMatchArray(['migration' => $first, 'operation' => 'apply', 'intendedBatch' => 1])
                ->and($state->inspect($schema, $core, $ledger))->toBe(['pending' => [], 'blockers' => ['interrupted:' . $first]])
                ->and(fn() => $interruptedRunner->run())->toThrow(\Infocyph\DBLayer\Exceptions\MigrationException::class, 'explicit recovery')
                ->and(fn() => $interruptedRunner->resolveInterruptedApply($first, false))->toThrow(\Infocyph\DBLayer\Exceptions\MigrationException::class);
            $schema->dropIfExists($tables->users());
            $interruptedRunner->resolveInterruptedApply($first, false, true, static fn(SchemaManager $ownedSchema): bool => !$ownedSchema->hasTable($tables->users()));
            expect($interruptedRunner->interrupted())->toBe([])
                ->and($state->inspect($schema, $core, $ledger))->toBe($initial);
        }

        $coreRunner = new MigrationRunner($database, $core->migrations(), table: $ledger);
        expect($coreRunner->run())->toHaveCount(8)
            ->and($coreRunner->run())->toBe([])
            ->and($core->columnAndPrimaryKeyDifferences($schema))->toBe([])
            ->and($state->inspect($schema, $core, $ledger))->toBe(['pending' => [], 'blockers' => []])
            ->and($state->inspect($schema, $target, $ledger)['pending'])->toHaveCount(3);
        foreach ([...$tables->personalAccess(), ...$tables->oauthGrantV2(), ...$tables->oauthTokenV2()] as $optionalTable) {
            expect($schema->hasTable($optionalTable))->toBeFalse();
        }
        expect($database->table($tables->users())->insert([
            'id' => 'feature-retention-user',
            'status' => 'active',
            'created_at' => 100,
            'updated_at' => 100,
        ]))->toBeTrue();

        $oauthMigrations = $oauthOnly->migrations();
        $oauthGrantId = $oauthMigrations[8]->id();
        $oauthTokenId = $oauthMigrations[9]->id();
        $repository->log($oauthTokenId, 2);
        expect($state->inspect($schema, $target, $ledger)['blockers'])
            ->toContain('missing_migration_dependency:' . $oauthTokenId . ':' . $oauthGrantId);
        $repository->delete($oauthTokenId);

        $patRunner = new MigrationRunner($database, $patOnly->migrations(), table: 'foundation_identity_migrations');
        expect($patRunner->run())->toHaveCount(1)
            ->and($patRunner->run())->toBe([])
            ->and($patOnly->columnAndPrimaryKeyDifferences($schema))->toBe([]);
        foreach ([...$tables->oauthGrantV2(), ...$tables->oauthTokenV2()] as $optionalTable) {
            expect($schema->hasTable($optionalTable))->toBeFalse();
        }

        expect($runner->run())->toHaveCount(2)
            ->and($runner->run())->toBe([])
            ->and($coreRunner->run())->toBe([])
            ->and($state->inspect($schema, $core, $ledger))->toBe(['pending' => [], 'blockers' => []])
            ->and($state->inspect($schema, $target, $ledger))->toBe(['pending' => [], 'blockers' => []])
            ->and($database->table($tables->users())->where('id', '=', 'feature-retention-user')->value('status'))->toBe('active')
            ->and($state->readiness($schema, $target, $ledger))->toBe([
                'ready' => false,
                'differences' => [],
                'blockers' => [
                    'index_semantic_equivalence:unverified:' . $driver,
                    ...($driver === 'sqlite' ? [] : ['check_expression_equivalence:unsupported:' . $driver]),
                ],
                'pending' => [],
            ])
            ->and($schema->inspectPrimaryKeyColumns($tables->userAccounts()))->toBe(['user_id', 'realm_id'])
            ->and($schema->inspectPrimaryKeyColumns($tables->accountPrimaryIdentifiers()))->toBe(['account_id', 'purpose'])
            ->and($schema->inspectChecks($tables->accounts()))->not->toBeEmpty()
            ->and($schema->inspectForeignKeyColumns($tables->accountIdentifiers()))->not->toBeEmpty();

        $applied = $repository->applied();
        $grantBatch = $applied[$oauthGrantId] ?? throw new \LogicException('Missing OAuth grant migration.');
        $tokenBatch = $applied[$oauthTokenId] ?? throw new \LogicException('Missing OAuth token migration.');
        $repository->delete($oauthGrantId);
        $repository->log($oauthGrantId, $tokenBatch + 1);
        expect($state->inspect($schema, $target, $ledger)['blockers'])->toBe(['out_of_order_migration_batch:' . $oauthTokenId]);
        $repository->delete($oauthGrantId);
        $repository->log($oauthGrantId, $grantBatch);
        expect($state->inspect($schema, $target, $ledger)['blockers'])->toBe([]);

        $timestamps = ['created_at' => 100, 'updated_at' => 100];
        expect($database->table($tables->users())->insert(['id' => 'user-a', 'status' => 'active'] + $timestamps))->toBeTrue()
            ->and($database->table($tables->realms())->insert([
                ['id' => 'realm-a', 'name' => 'Customer', 'status' => 'active'] + $timestamps,
                ['id' => 'realm-b', 'name' => 'Admin', 'status' => 'active'] + $timestamps,
            ]))->toBeTrue();

        expect(fn() => $database->table($tables->users())->insert(['id' => 'invalid-deleted-user', 'status' => 'deleted'] + $timestamps))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->users())->insert(['id' => 'invalid-active-user', 'status' => 'active', 'deleted_at' => 100] + $timestamps))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->users())->insert(['id' => 'deleted-user', 'status' => 'deleted', 'deleted_at' => 100] + $timestamps))->toBeTrue();
        $account = ['id' => 'account-a', 'realm_id' => 'realm-a', 'kind' => 'human', 'status' => 'active'] + $timestamps;
        expect(fn() => $database->table($tables->accounts())->insert(['security_epoch' => 0] + $account))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->accounts())->insert(['status' => 'deleted'] + $account))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->accounts())->insert(['deleted_at' => 99] + $account))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->accounts())->insert($account))->toBeTrue();
        expect(fn() => $database->table($tables->userAccounts())->insert([
            'user_id' => 'user-a', 'realm_id' => 'realm-b', 'account_id' => 'account-a', 'created_at' => 100,
        ]))->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->userAccounts())->insert([
                'user_id' => 'user-a', 'realm_id' => 'realm-a', 'account_id' => 'account-a', 'created_at' => 100,
            ]))->toBeTrue();

        expect(insertTargetAuthIdentifier($database, $tables->accountIdentifiers(), 'identifier-a', 'Alice', 5))->toBeTrue()
            ->and(insertTargetAuthIdentifier($database, $tables->accountIdentifiers(), 'identifier-b', 'alice', 5))->toBeTrue()
            ->and(fn() => insertTargetAuthIdentifier($database, $tables->accountIdentifiers(), 'identifier-c', 'Alice', 5))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => insertTargetAuthIdentifier($database, $tables->accountIdentifiers(), 'identifier-d', 'other', 4))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);

        $selector = ['account_id' => 'account-a', 'identifier_id' => 'identifier-a', 'identifier_type' => 'username'];
        expect(fn() => $database->table($tables->accountPrimaryIdentifiers())->insert(['purpose' => 'recovery_email'] + $selector))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->accountPrimaryIdentifiers())->insert(['purpose' => 'login'] + $selector))->toBeTrue()
            ->and(fn() => $database->table($tables->users())->where('id', '=', 'user-a')->delete())
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        $root = ['id' => 'root-a', 'realm_id' => 'realm-a', 'type' => 'global', 'name' => 'Root', 'status' => 'active'] + $timestamps;
        expect($schema->inspectPrimaryKeyColumns($tables->scopes()))->toBe(['id', 'realm_id'])
            ->and($database->table($tables->scopes())->insert($root))->toBeTrue()
            ->and(fn() => $database->table($tables->scopes())->insert(['realm_id' => 'realm-b'] + $root))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->realmRoots())->insert(['realm_id' => 'realm-a', 'scope_id' => 'root-a']))->toBeTrue()
            ->and(fn() => $database->table($tables->realmRoots())->insert(['realm_id' => 'realm-b', 'scope_id' => 'root-a']))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        $scope = ['id' => 'team-a', 'realm_id' => 'realm-a', 'parent_id' => 'root-a', 'type' => 'team', 'name' => 'Team', 'status' => 'active'] + $timestamps;
        expect($database->table($tables->scopes())->insert($scope))->toBeTrue()
            ->and(fn() => $database->table($tables->scopes())->insert(['id' => 'foreign-team', 'realm_id' => 'realm-b'] + $scope))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        $membership = ['scope_id' => 'team-a', 'account_id' => 'account-a', 'realm_id' => 'realm-a', 'status' => 'active', 'created_at' => 100];
        expect(fn() => $database->table($tables->scopeMemberships())->insert(['expires_at' => 100] + $membership))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->scopeMemberships())->insert($membership))->toBeTrue();
        $group = ['id' => 'group-a', 'scope_id' => 'team-a', 'name' => 'Operators', 'status' => 'active'] + $timestamps;
        expect($database->table($tables->groups())->insert($group))->toBeTrue()
            ->and(fn() => $database->table($tables->groups())->insert(['id' => 'group-b'] + $group))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        $groupMember = ['group_id' => 'group-a', 'scope_id' => 'team-a', 'account_id' => 'account-a', 'created_at' => 100];
        expect(fn() => $database->table($tables->groupMemberships())->insert(['scope_id' => 'root-a'] + $groupMember))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->groupMemberships())->insert(['account_id' => 'missing'] + $groupMember))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->groupMemberships())->insert($groupMember))->toBeTrue();
        $role = ['id' => 'role-a', 'scope_id' => 'team-a', 'realm_id' => 'realm-a', 'name' => 'operator'] + $timestamps;
        $permission = ['id' => 'permission-a', 'name' => 'reports.read'] + $timestamps;
        expect($database->table($tables->roles())->insert($role))->toBeTrue()
            ->and(fn() => $database->table($tables->roles())->insert(['id' => 'foreign-role', 'realm_id' => 'realm-b'] + $role))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->roles())->insert(['id' => 'duplicate-role'] + $role))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->permissions())->insert($permission))->toBeTrue()
            ->and(fn() => $database->table($tables->permissions())->insert(['id' => 'duplicate-permission'] + $permission))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        $assignment = ['account_id' => 'account-a', 'scope_id' => 'team-a', 'realm_id' => 'realm-a', 'role_id' => 'role-a', 'created_at' => 100];
        expect($database->table($tables->accountRoles())->insert($assignment))->toBeTrue()
            ->and(fn() => $database->table($tables->accountRoles())->insert(['scope_id' => 'root-a'] + $assignment))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        $direct = ['account_id' => 'account-a', 'scope_id' => 'team-a', 'permission_id' => 'permission-a', 'created_at' => 100];
        $rolePermission = ['role_id' => 'role-a', 'permission_id' => 'permission-a', 'created_at' => 100];
        expect($database->table($tables->accountPermissions())->insert(['effect' => 'allow'] + $direct))->toBeTrue()
            ->and($database->table($tables->accountPermissions())->insert(['effect' => 'deny'] + $direct))->toBeTrue()
            ->and(fn() => $database->table($tables->accountPermissions())->insert(['effect' => 'invalid'] + $direct))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->rolePermissions())->insert(['effect' => 'allow'] + $rolePermission))->toBeTrue()
            ->and(fn() => $database->table($tables->rolePermissions())->insert(['effect' => 'deny', 'expires_at' => 100] + $rolePermission))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        $groupRole = ['group_id' => 'group-a', 'scope_id' => 'team-a', 'realm_id' => 'realm-a', 'role_id' => 'role-a', 'created_at' => 100];
        $groupPermission = ['group_id' => 'group-a', 'permission_id' => 'permission-a', 'created_at' => 100];
        expect($database->table($tables->groupRoles())->insert($groupRole))->toBeTrue()
            ->and(fn() => $database->table($tables->groupRoles())->insert(['scope_id' => 'root-a'] + $groupRole))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->groupRoles())->insert(['realm_id' => 'realm-b'] + $groupRole))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->groupPermissions())->insert(['effect' => 'allow'] + $groupPermission))->toBeTrue()
            ->and($database->table($tables->groupPermissions())->insert(['effect' => 'deny'] + $groupPermission))->toBeTrue()
            ->and(fn() => $database->table($tables->groupPermissions())->insert(['effect' => 'invalid'] + $groupPermission))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        expect($database->table($tables->roles())->insert(['id' => 'role-parent', 'name' => 'reader'] + $role))->toBeTrue();
        $inheritance = ['role_id' => 'role-a', 'parent_role_id' => 'role-parent', 'realm_id' => 'realm-a', 'created_at' => 100];
        expect($database->table($tables->roleInheritance())->insert($inheritance))->toBeTrue()
            ->and(fn() => $database->table($tables->roleInheritance())->insert(['parent_role_id' => 'role-a'] + $inheritance))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->roleInheritance())->insert(['realm_id' => 'realm-b'] + $inheritance))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        $grant = ['id' => 'grant-a', 'account_id' => 'account-a', 'scope_id' => 'team-a', 'permission_id' => 'permission-a', 'effect' => 'allow', 'created_at' => 100];
        expect(fn() => $database->table($tables->grants())->insert(['resource_type' => 'report'] + $grant))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->grants())->insert(['resource_type' => 'report', 'resource_id' => 'report-a'] + $grant))->toBeTrue()
            ->and(fn() => $database->table($tables->grants())->insert(['id' => 'grant-b', 'scope_id' => 'root-a'] + $grant))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        expect($database->table($tables->accounts())->insert(['id' => 'account-b'] + $account))->toBeTrue()
            ->and($database->table($tables->devices())->insert(['id' => 'device-a', 'account_id' => 'account-a', 'created_at' => 100]))->toBeTrue();
        $session = [
            'id' => 'session-a',
            'account_id' => 'account-a',
            'device_id' => 'device-a',
            'created_at' => 100,
            'last_seen_at' => 100,
            'expires_at' => 200,
            'assurance' => 'partial',
            'methods' => '["password"]',
        ];
        expect(fn() => $database->table($tables->sessions())->insert(['account_id' => 'account-b'] + $session))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->sessions())->insert(['expires_at' => 100] + $session))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->sessions())->insert(['security_epoch' => 0] + $session))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->sessions())->insert(['last_seen_at' => 99] + $session))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->sessions())->insert(['revoked_at' => 99] + $session))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->sessions())->insert($session))->toBeTrue();
        $challenge = [
            'id' => 'challenge-a',
            'account_id' => 'account-a',
            'session_id' => 'session-a',
            'purpose' => 'mfa',
            'proof_digest' => str_repeat('a', 64),
            'required_assurance' => 'full',
            'created_at' => 100,
            'expires_at' => 150,
        ];
        expect(fn() => $database->table($tables->challenges())->insert(['account_id' => 'account-b'] + $challenge))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->challenges())->insert(['consumed_at' => 99] + $challenge))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->challenges())->insert(['consumed_at' => 150] + $challenge))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->challenges())->insert($challenge))->toBeTrue()
            ->and(fn() => $database->table($tables->sessions())->where('id', '=', 'session-a')->delete())
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        $recovery = ['id' => 'recovery-a', 'account_id' => 'account-a', 'identifier_id' => 'identifier-a', 'requested_at' => 100, 'expires_at' => 200];
        expect(fn() => $database->table($tables->passwordResets())->insert(['account_id' => 'account-b'] + $recovery))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->passwordResets())->insert(['expires_at' => 100] + $recovery))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->passwordResets())->insert(['consumed_at' => 99] + $recovery))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->passwordResets())->insert(['consumed_at' => 200] + $recovery))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->passwordResets())->insert($recovery))->toBeTrue();
        $verification = ['id' => 'verification-a', 'email' => 'alice@example.test'] + $recovery;
        expect(fn() => $database->table($tables->emailVerifications())->insert(['account_id' => 'account-b'] + $verification))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->emailVerifications())->insert(['security_epoch' => 0] + $verification))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->emailVerifications())->insert(['consumed_at' => 99] + $verification))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->emailVerifications())->insert(['consumed_at' => 200] + $verification))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->emailVerifications())->insert($verification))->toBeTrue();
        $family = ['id' => 'family-a', 'account_id' => 'account-a', 'family_key' => 'family-key-a', 'kind' => 'remember', 'created_at' => 100];
        expect(fn() => $database->table($tables->tokenFamilies())->insert(['revoked_at' => 99] + $family))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        expect($database->table($tables->tokenFamilies())->insert($family))->toBeTrue()
            ->and($database->table($tables->tokenFamilies())->insert(['id' => 'family-b', 'kind' => 'refresh'] + $family))->toBeTrue()
            ->and(fn() => $database->table($tables->tokenFamilies())->insert(['id' => 'family-c', 'kind' => 'invalid'] + $family))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        $remember = ['id' => 'remember-a', 'account_id' => 'account-a', 'family_id' => 'family-a', 'device_id' => 'device-a', 'selector' => 'selector-a', 'verifier_hash' => 'verifier-hash', 'issued_at' => 100, 'expires_at' => 200];
        expect(fn() => $database->table($tables->rememberTokens())->insert(['family_id' => 'family-b'] + $remember))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->rememberTokens())->insert(['rotated_at' => 99] + $remember))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->rememberTokens())->insert(['revoked_at' => 99] + $remember))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->rememberTokens())->insert($remember))->toBeTrue();
        $refresh = ['id' => 'refresh-a', 'account_id' => 'account-a', 'family_id' => 'family-b', 'token_hash' => str_repeat('b', 64), 'issued_at' => 100, 'expires_at' => 200];
        expect(fn() => $database->table($tables->refreshTokens())->insert(['family_id' => 'family-a'] + $refresh))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->refreshTokens())->insert(['expires_at' => 100] + $refresh))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->refreshTokens())->insert(['rotated_at' => 99] + $refresh))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->refreshTokens())->insert(['revoked_at' => 99] + $refresh))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->refreshTokens())->insert($refresh))->toBeTrue()
            ->and(fn() => $database->table($tables->refreshTokens())->insert(['id' => 'refresh-b'] + $refresh))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        $factor = ['id' => str_repeat('f', 128), 'account_id' => 'account-a', 'type' => 'totp', 'created_at' => 100];
        expect(fn() => $database->table($tables->mfaFactors())->insert(['enabled' => true, 'removed' => true] + $factor))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->mfaFactors())->insert(['revision' => -1] + $factor))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->mfaFactors())->insert($factor))->toBeTrue();
        $passkey = ['id' => 'passkey-a', 'account_id' => 'account-a', 'credential_id' => 'credential-a', 'credential_id_hash' => str_repeat('c', 64), 'public_key' => 'public-key', 'sign_count' => 0, 'created_at' => 100];
        expect(fn() => $database->table($tables->passkeyCredentials())->insert(['sign_count' => -1] + $passkey))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->passkeyCredentials())->insert(['last_used_at' => 99] + $passkey))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->passkeyCredentials())->insert(['revoked_at' => 99] + $passkey))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->passkeyCredentials())->insert($passkey))->toBeTrue()
            ->and(fn() => $database->table($tables->passkeyCredentials())->insert(['id' => 'passkey-b'] + $passkey))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        $impersonation = ['id' => 'impersonation-a', 'actor_account_id' => 'account-a', 'actor_session_id' => 'session-a', 'target_account_id' => 'account-b', 'scope_id' => 'team-a', 'actor_epoch' => 1, 'target_epoch' => 1, 'reason' => 'Support request', 'created_at' => 100, 'expires_at' => 150];
        expect(fn() => $database->table($tables->impersonations())->insert($impersonation))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->scopeMemberships())->insert(['account_id' => 'account-b'] + $membership))->toBeTrue()
            ->and(fn() => $database->table($tables->impersonations())->insert(['target_account_id' => 'account-a'] + $impersonation))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->impersonations())->insert(['target_epoch' => 0] + $impersonation))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->impersonations())->insert(['consumed_at' => 99] + $impersonation))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->impersonations())->insert(['consumed_at' => 150] + $impersonation))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->impersonations())->insert(['revoked_at' => 99] + $impersonation))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->impersonations())->insert($impersonation))->toBeTrue();
        expect($database->table($tables->lockouts())->insert(['account_id' => 'account-a', 'reason' => 'rate-limit']))->toBeTrue()
            ->and(fn() => $database->table($tables->lockoutBudgets())->insert(['account_id' => 'account-a', 'login_count' => -1]))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->lockoutBudgets())->insert(['account_id' => 'account-a']))->toBeTrue()
            ->and($database->table($tables->auditEvents())->insert(['id' => 'event-a', 'type' => 'auth.test', 'severity' => 'info', 'account_id' => 'retired-account', 'occurred_at' => 100]))->toBeTrue();
        $subject = ['subject_hash' => str_repeat('d', 64), 'account_id' => 'account-a'];
        expect(fn() => $database->table($tables->personalAccessTokenSubjects())->insert(['revision' => -1] + $subject))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->personalAccessTokenSubjects())->insert($subject))->toBeTrue()
            ->and(fn() => $database->table($tables->personalAccessTokenSubjects())->insert(['subject_hash' => str_repeat('e', 64)] + $subject))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        $pat = ['token_id' => 'pat-a', 'subject_hash' => $subject['subject_hash'], 'account_id' => 'account-a', 'name' => 'Automation', 'abilities' => '["reports.read"]', 'created_at' => 100];
        expect(fn() => $database->table($tables->personalAccessTokens())->insert(['account_id' => 'account-b'] + $pat))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->personalAccessTokens())->insert(['security_epoch' => 0] + $pat))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->personalAccessTokens())->insert(['expires_at' => 100] + $pat))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->personalAccessTokens())->insert(['revoked_at' => 99] + $pat))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->personalAccessTokens())->insert(['last_used_at' => 99] + $pat))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->personalAccessTokens())->insert($pat))->toBeTrue();
        $client = ['id' => 'client-a', 'realm_id' => 'realm-a', 'client_id' => 'protocol-client-a', 'client_type' => 'public', 'auth_method' => 'none', 'grants' => '["authorization_code"]', 'audiences' => '["reports"]'] + $timestamps;
        expect(fn() => $database->table($tables->oauthClients())->insert(['disabled_at' => 99] + $client))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        expect($database->table($tables->oauthClients())->insert($client))->toBeTrue()
            ->and(fn() => $database->table($tables->oauthClients())->insert(['id' => 'client-b', 'realm_id' => 'realm-b'] + $client))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        $redirect = ['id' => 'redirect-a', 'client_id' => 'client-a', 'redirect_uri_hash' => str_repeat('a', 64), 'redirect_uri' => 'https://example.test/callback', 'created_at' => 100];
        expect($database->table($tables->oauthRedirectUris())->insert($redirect))->toBeTrue()
            ->and(fn() => $database->table($tables->oauthRedirectUris())->insert(['id' => 'redirect-b'] + $redirect))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->oauthClientScopes())->insert(['client_id' => 'client-a', 'scope' => 'reports.read', 'created_at' => 100]))->toBeTrue();
        $authorization = ['id' => 'authorization-a', 'client_id' => 'client-a', 'account_id' => 'account-a', 'realm_id' => 'realm-a', 'scopes' => '["reports.read"]', 'audiences' => '["reports"]', 'created_at' => 100, 'expires_at' => 200];
        expect(fn() => $database->table($tables->oauthAuthorizations())->insert(['realm_id' => 'realm-b'] + $authorization))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->oauthAuthorizations())->insert(['security_epoch' => 0] + $authorization))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->oauthAuthorizations())->insert(['revoked_at' => 99] + $authorization))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->oauthAuthorizations())->insert($authorization))->toBeTrue();
        $consent = ['id' => 'consent-a', 'account_id' => 'account-a', 'client_id' => 'client-a', 'realm_id' => 'realm-a', 'scope_fingerprint' => str_repeat('b', 64), 'scopes' => '["reports.read"]', 'audiences' => '["reports"]', 'granted_at' => 100];
        expect(fn() => $database->table($tables->oauthConsents())->insert(['realm_id' => 'realm-b'] + $consent))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->oauthConsents())->insert(['revoked_at' => 99] + $consent))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->oauthConsents())->insert($consent))->toBeTrue();
        $code = ['id' => 'code-a', 'authorization_id' => 'authorization-a', 'expires_at' => 150, 'state_digest' => str_repeat('c', 64)];
        expect(fn() => $database->table($tables->oauthAuthorizationCodeStates())->insert(['authorization_id' => 'missing'] + $code))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->oauthAuthorizationCodeStates())->insert(['consumed_at' => 150] + $code))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->oauthAuthorizationCodeStates())->insert($code))->toBeTrue();
        $oauthFamily = ['id' => 'oauth-family-a', 'authorization_id' => 'authorization-a', 'expires_at' => 200];
        expect(fn() => $database->table($tables->oauthRefreshFamilies())->insert(['revision' => -1] + $oauthFamily))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->oauthRefreshFamilies())->insert($oauthFamily))->toBeTrue();
        $oauthRefresh = ['id' => 'oauth-refresh-a', 'token_hash' => str_repeat('d', 64), 'family_id' => 'oauth-family-a', 'client_id' => 'client-a', 'account_id' => 'account-a', 'authorization_id' => 'authorization-a', 'device_id' => 'device-a', 'scopes' => '["reports.read"]', 'audiences' => '["reports"]', 'issued_at' => 100, 'expires_at' => 200];
        expect(fn() => $database->table($tables->oauthRefreshTokens())->insert(['account_id' => 'account-b'] + $oauthRefresh))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->oauthRefreshTokens())->insert(['expires_at' => 100] + $oauthRefresh))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->oauthRefreshTokens())->insert(['rotated_at' => 99] + $oauthRefresh))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and(fn() => $database->table($tables->oauthRefreshTokens())->insert(['revoked_at' => 99] + $oauthRefresh))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class)
            ->and($database->table($tables->oauthRefreshTokens())->insert($oauthRefresh))->toBeTrue()
            ->and(fn() => $database->table($tables->oauthRefreshTokens())->insert(['id' => 'oauth-refresh-b'] + $oauthRefresh))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        $access = ['id' => 'access-a', 'issuer' => 'https://issuer.example.test', 'token_id' => 'access-token-a', 'subject' => 'account-a', 'client_id' => 'protocol-client-a', 'authorization_id' => 'authorization-a', 'expires_at' => 200];
        expect($database->table($tables->oauthAccessStatuses())->insert($access))->toBeTrue()
            ->and(fn() => $database->table($tables->oauthAccessStatuses())->insert(['id' => 'access-b', 'authorization_id' => 'missing'] + $access))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        $replay = ['id' => 'replay-a', 'namespace_hash' => str_repeat('e', 64), 'token_id' => 'replay-token-a', 'expires_at' => 150];
        expect($database->table($tables->oauthReplayStates())->insert($replay))->toBeTrue()
            ->and(fn() => $database->table($tables->oauthReplayStates())->insert(['id' => 'replay-b'] + $replay))
            ->toThrow(\Infocyph\DBLayer\Exceptions\DBException::class);
        $schema->table($tables->users(), static function (\Infocyph\DBLayer\Schema\Blueprint $table): void {
            $table->string('unexpected_column', 64)->nullable();
        });
        expect($target->columnAndPrimaryKeyDifferences($schema))->toBe([$tables->users() . ':column_order_or_membership'])
            ->and($state->readiness($schema, $target, $ledger)['differences'])->toContain($tables->users() . ':column_order_or_membership');
        $runner->reset(true);
        expect($schema->hasTable($tables->oauthRefreshTokens()))->toBeFalse()
            ->and($schema->hasTable($tables->oauthClients()))->toBeFalse()
            ->and($schema->hasTable($tables->personalAccessTokens()))->toBeFalse()
            ->and($schema->hasTable($tables->auditEvents()))->toBeFalse()
            ->and($schema->hasTable($tables->mfaFactors()))->toBeFalse()
            ->and($schema->hasTable($tables->tokenFamilies()))->toBeFalse()
            ->and($schema->hasTable($tables->emailVerifications()))->toBeFalse()
            ->and($schema->hasTable($tables->challenges()))->toBeFalse()
            ->and($schema->hasTable($tables->grants()))->toBeFalse()
            ->and($schema->hasTable($tables->groupPermissions()))->toBeFalse()
            ->and($schema->hasTable($tables->roles()))->toBeFalse()
            ->and($schema->hasTable($tables->groups()))->toBeFalse()
            ->and($schema->hasTable($tables->scopes()))->toBeFalse()
            ->and($schema->hasTable($tables->users()))->toBeFalse()
            ->and($schema->hasTable($tables->accounts()))->toBeFalse();

        $oauthRunner = new MigrationRunner($database, $oauthOnly->migrations(), table: $ledger);
        expect($oauthRunner->run())->toHaveCount(10)
            ->and($oauthRunner->run())->toBe([])
            ->and($state->inspect($schema, $oauthOnly, $ledger))->toBe(['pending' => [], 'blockers' => []])
            ->and($state->inspect($schema, $target, $ledger)['pending'])->toHaveCount(1);
        foreach ($tables->personalAccess() as $patTable) {
            expect($schema->hasTable($patTable))->toBeFalse();
        }
        expect($schema->hasTable($tables->oauthRefreshTokens()))->toBeTrue();
        $schema->dropIfExists($tables->auditEvents());
        expect($state->inspect($schema, $oauthOnly, $ledger)['blockers'])->toBe(['missing_owned_table:' . $tables->auditEvents()])
            ->and($oauthRunner->run())->toBe([])
            ->and($schema->hasTable($tables->auditEvents()))->toBeFalse();
        $definition = (new \Infocyph\Foundation\Database\AuthSchema\AuthOperationalSecuritySchema($tables))->definitions($schema)[$tables->auditEvents()];
        $schema->create($tables->auditEvents(), static function (\Infocyph\DBLayer\Schema\Blueprint $table) use ($definition): void {
            $definition($table);
            $table->unique('occurred_at', 'unexpected_auth_unique');
        });
        expect($state->inspect($schema, $oauthOnly, $ledger)['blockers'])->toBe([])
            ->and($state->readiness($schema, $oauthOnly, $ledger)['differences'])->toContain($tables->auditEvents() . ':unexpected_unique_index');
        $schema->dropIfExists($tables->auditEvents());
        if ($driver === 'sqlite') {
            $schema->create($tables->auditEvents(), static function (\Infocyph\DBLayer\Schema\Blueprint $table) use ($definition): void {
                $definition($table);
                $table->check('unexpected_auth_check', \Infocyph\DBLayer\Schema\CheckPredicate::compare('occurred_at', '>', 0));
            });
            expect($state->inspect($schema, $oauthOnly, $ledger)['blockers'])->toBe([])
                ->and((new \Infocyph\Foundation\Database\AuthSchema\AuthTargetConstraints($oauthOnly))->checkExpressionDifferences($schema))
                ->toBe([$tables->auditEvents() . ':check_expression_inventory']);
        }
        $oauthRunner->reset(true);
        expect($schema->hasTable($tables->oauthClients()))->toBeFalse()
            ->and($state->inspect($schema, $oauthOnly, $ledger)['pending'])->toHaveCount(10);
    } finally {
        foreach (array_reverse([...$tables->identity(), ...$tables->scopedAuthorization(), ...$tables->permissionAuthorization(), ...$tables->sessionSecurity(), ...$tables->recoverySecurity(), ...$tables->tokenSecurity(), ...$tables->factorSecurity(), ...$tables->operationalSecurity(), ...$tables->personalAccess(), ...$tables->oauthGrantV2(), ...$tables->oauthTokenV2()]) as $table) {
            $schema->dropIfExists($table);
        }
        $schema->dropIfExists('foundation_identity_migrations');
        $database->disconnect();
        foreach (new FilesystemIterator($directory) as $file) {
            if (!$file instanceof \SplFileInfo) {
                throw new \UnexpectedValueException('Unexpected identity schema fixture entry.');
            }
            unlink($file->getPathname());
        }
        rmdir($directory);
    }
})->with(['sqlite', 'mysql', 'mariadb', 'pgsql', 'mssql']);
