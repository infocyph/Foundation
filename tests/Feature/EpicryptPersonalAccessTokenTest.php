<?php

declare(strict_types=1);

use Infocyph\Epicrypt\Auth\Personal\PersonalAccessTokenManager;
use Infocyph\Epicrypt\Certificate\KeyPairGenerator;
use Infocyph\Foundation\Auth\Account\Account;
use Infocyph\Foundation\Auth\AuthServices;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerEpicryptPersonalAccessTokenStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerAccountStore;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Database\AuthSchema\AuthSchemaInstaller;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\Foundation\Foundation;

it('uses Epicrypt PATs with authoritative serialized DB state and never persists raw JWTs', function (): void {
    $base = sys_get_temp_dir() . '/foundation-pat-' . bin2hex(random_bytes(6));
    mkdir($base . '/keys', 0700, true);
    $database = $base . '/pat.sqlite';
    $pair = KeyPairGenerator::ec()->generate();
    file_put_contents($base . '/keys/pat-private.pem', $pair['private']);
    file_put_contents($base . '/keys/pat-public.pem', $pair['public']);

    $app = Foundation::web([
        'app' => [
            'base_path' => $base,
            'env' => 'testing',
        ],
        '_config_cache' => false,
        'database' => [
            'default' => 'pat',
            'connections' => [
                'pat' => ['driver' => 'sqlite', 'database' => $database],
            ],
        ],
        'auth' => [
            'drivers' => ['storage' => 'database'],
            'personal_access_tokens' => [
                'enabled' => true,
                'issuer' => 'https://issuer.example.test',
                'audience' => 'https://api.example.test',
                'default_lifetime_seconds' => 3600,
                'maximum_lifetime_seconds' => 86400,
                'wildcard_policy' => 'disabled',
                'last_used_write_interval_seconds' => 60,
                'signing' => [
                    'algorithm' => 'ES256',
                    'active_key_id' => 'pat-active',
                    'private_key' => 'keys/pat-private.pem',
                    'public_keys' => [[
                        'id' => 'pat-active',
                        'path' => 'keys/pat-public.pem',
                        'status' => 'active',
                    ]],
                ],
            ],
        ],
    ]);

    try {
        $app->boot();
        $app->container()->withinScope('webrick.request', static function () use ($app): void {
            $app->make(AuthSchemaInstaller::class)->install();

            $accounts = $app->make(AccountProviderInterface::class);
            if (!$accounts instanceof DBLayerAccountStore) {
                throw new \LogicException('Expected database account ownership.');
            }
            $account = new Account('account-1', 'pat@example.test');
            expect($accounts->createIfAbsent($account))->toBeTrue();
            $tokens = $app->make(PersonalAccessTokenManager::class);
            $store = $app->make(DBLayerEpicryptPersonalAccessTokenStore::class);
            $services = $app->make(AuthServices::class);
            $first = $tokens->issue('account-1', 'automation', ['orders.read']);
            expect($tokens->verify($first->token)->accepted())->toBeFalse();
            expect($store->bindAccountEpoch($first->record, 0, $accounts))->toBeFalse()
                ->and($store->bindAccountEpoch($first->record, 2, $accounts))->toBeFalse()
                ->and($store->bindAccountEpoch($first->record, $account->securityEpoch(), $accounts))->toBeTrue()
                ->and($store->bindAccountEpoch($first->record, $account->securityEpoch(), $accounts))->toBeFalse();
            $verified = $tokens->verify($first->token);

            expect($verified->accepted())->toBeTrue()
                ->and($verified->allows('orders.read'))->toBeTrue()
                ->and($verified->allows('orders.write'))->toBeFalse()
                ->and($tokens->list('account-1'))->toHaveCount(1);

            $tables = $app->make(AuthTables::class);
            $connection = $app->make(DBLayerFactory::class)->connection();
            $row = $connection->select(
                sprintf('SELECT * FROM %s WHERE token_id = ?', $tables->personalAccessTokens()),
                [$first->record->tokenId],
            )[0] ?? null;
            expect($row)->toBeArray()
                ->and($row['security_epoch'] ?? null)->toEqual(1)
                ->and(json_encode($row, JSON_THROW_ON_ERROR))->not->toContain($first->token);

            $query = $connection->table($tables->personalAccessTokens())->where('token_id', '=', $first->record->tokenId);
            $query->update(['security_epoch' => 1.5]);
            expect($store->find($first->record->tokenId))->toBeNull()
                ->and($tokens->verify($first->token)->accepted())->toBeFalse()
                ->and($store->touch($first->record->tokenId, 'account-1', time() + 120, 0))->toBeNull();
            $query->update(['security_epoch' => 1, 'expires_at' => 'malformed']);
            expect($store->find($first->record->tokenId))->toBeNull()
                ->and($store->touch($first->record->tokenId, 'account-1', time() + 120, 0))->toBeNull();
            $query->update(['expires_at' => $first->record->expiresAt, 'abilities' => '["orders.read",1]']);
            expect($store->find($first->record->tokenId))->toBeNull()
                ->and($store->touch($first->record->tokenId, 'account-1', time() + 120, 0))->toBeNull();
            $query->update(['abilities' => '["orders.read"]']);
            expect($tokens->verify($first->token)->accepted())->toBeTrue();

            $revoked = $tokens->revoke($first->record->tokenId, 'account-1');
            $again = $tokens->revoke($first->record->tokenId, 'account-1');
            expect($revoked?->revokedAt)->not->toBeNull()
                ->and($again?->revokedAt)->toBe($revoked?->revokedAt)
                ->and($tokens->verify($first->token)->accepted())->toBeFalse();

            $beforeA = $services->issuePersonalAccessToken($account, 'before-a', ['orders.read']);
            $beforeB = $services->issuePersonalAccessToken($account, 'before-b', ['orders.read']);
            expect($tokens->revokeAll('account-1'))->toBe(2)
                ->and($tokens->revokeAll('account-1'))->toBe(0)
                ->and($tokens->verify($beforeA->token)->accepted())->toBeFalse()
                ->and($tokens->verify($beforeB->token)->accepted())->toBeFalse();

            $after = $services->issuePersonalAccessToken($account, 'after-revoke-all', ['orders.read']);
            expect($tokens->verify($after->token)->accepted())->toBeTrue();
            $lastUsed = $store->lastUsedAt($after->record->tokenId, $account->id());
            expect($store->touch($after->record->tokenId, $account->id(), -1, 0))->toBeNull()
                ->and($store->touch($after->record->tokenId, $account->id(), time(), -1))->toBeNull()
                ->and($store->lastUsedAt($after->record->tokenId, $account->id()))->toBe($lastUsed);
            $accounts->updatePasswordHash($account->id(), 'reset');
            expect($store->touch($after->record->tokenId, $account->id(), $after->record->createdAt + 120, 0))->toBeNull()
                ->and($store->lastUsedAt($after->record->tokenId, $account->id()))->toBe($lastUsed);
            expect($tokens->verify($after->token)->accepted())->toBeFalse()
                ->and($tokens->list($account->id()))->toHaveCount(4)
                ->and(fn() => $services->issuePersonalAccessToken($account, 'stale', ['orders.read']))->toThrow(\LogicException::class);
            $fresh = $accounts->findById($account->id()) ?? throw new \LogicException('Expected current PAT account.');
            $freshToken = $services->issuePersonalAccessToken($fresh, 'fresh', ['orders.read']);
            expect($tokens->verify($freshToken->token)->accepted())->toBeTrue()
                ->and($tokens->verify($after->token)->accepted())->toBeFalse();
            $accounts->updateStatus($account->id(), \Infocyph\Foundation\Auth\Account\AccountStatus::DISABLED);
            $accounts->updateStatus($account->id(), \Infocyph\Foundation\Auth\Account\AccountStatus::ACTIVE);
            expect($tokens->verify($freshToken->token)->accepted())->toBeFalse();

            $state = $connection->select(
                sprintf('SELECT revision FROM %s WHERE subject_hash = ?', $tables->personalAccessTokenSubjects()),
                [hash('sha3-256', "foundation.personal-access-token.subject\0account-1")],
            )[0] ?? null;
            if (!is_array($state) || !is_numeric($state['revision'] ?? null)) {
                throw new \UnexpectedValueException('PAT subject revision must be numeric.');
            }
            expect((int) ($state['revision']))->toBeGreaterThanOrEqual(5);

        });
    } finally {
        unset($app);
        foundationPatRemove($base);
    }
});

/** @throws \UnexpectedValueException */
function foundationPatRemove(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }

    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($files as $file) {
        if (!($file instanceof \SplFileInfo)) {
            throw new \UnexpectedValueException('Unexpected directory iterator entry.');
        }

        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($directory);
}
