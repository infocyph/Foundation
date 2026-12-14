<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\LockoutStoreInterface;
use Infocyph\Foundation\Auth\Passkey\PasskeyCredential;
use Infocyph\Foundation\Auth\Passkey\PasskeyCredentialCompareAndSwapStoreInterface;
use Infocyph\Foundation\Support\ValueNormalizer;

final readonly class DBLayerPasskeyCredentialStore extends ClockedDBLayerStore implements PasskeyCredentialCompareAndSwapStoreInterface
{
    /**
     * @throws \Throwable
     */
    #[\Override]
    public function compareAndSwap(?PasskeyCredential $expected, PasskeyCredential $updated): bool
    {
        return $this->connection()->transaction(fn(Connection $connection): bool => $this->swapLocked($connection, $expected, $updated), 3) === true;
    }

    /** @throws \Throwable */
    #[\Override]
    public function compareAndSwapForAccount(?PasskeyCredential $expected, PasskeyCredential $updated, int $securityEpoch, AccountProviderInterface $accounts, ?LockoutStoreInterface $locks = null): bool
    {
        $connection = $this->accountConnection($accounts);
        if ($locks !== null) {
            if (!$locks instanceof DBLayerLockoutStore) {
                throw new \LogicException('Passkey authentication requires the native lockout owner.');
            }
            $locks->accountConnection($accounts);
            if ($connection->transactionLevel() !== 0) {
                throw new \LogicException('Passkey authentication requires a fresh owning transaction.');
            }
        }

        return $connection->transaction(fn(Connection $connection): bool => $this->lockEligibleAccount($connection, $updated->accountId, $securityEpoch)
            && ($locks === null || !$locks->isLocked($updated->accountId, true))
            && $this->swapLocked($connection, $expected, $updated), 3) === true;
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function findByCredentialId(string $credentialId): ?PasskeyCredential
    {
        $row = $this->query('passkeyCredentials')->where('credential_id_hash', '=', hash('sha3-256', $credentialId))
            ->whereNull('revoked_at')->first();

        return $row !== null && ($row['credential_id'] ?? null) === $credentialId ? $this->mapCredential($row) : null;
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function findForAccount(string $accountId): array
    {
        $credentials = [];
        foreach ($this->query('passkeyCredentials')->where('account_id', '=', $accountId)->whereNull('revoked_at')->get() as $row) {
            if (($row['account_id'] ?? null) === $accountId) {
                $credentials[] = $this->mapCredential($row);
            }
        }

        return $credentials;
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function revoke(string $credentialId): void
    {
        $this->connection()->transaction(function (Connection $connection) use ($credentialId): void {
            $table = $this->table('passkeyCredentials');
            $rows = $this->mutationQuery($connection->table($table)
                ->addSelectAs('id', 'id')->addSelectAs('credential_id', 'credential_id')->addSelectAs('revision', 'revision')
                ->where('credential_id_hash', '=', hash('sha3-256', $credentialId))
                ->whereNull('revoked_at')->orderBy('id', 'asc'))->get();
            $now = $this->now();
            foreach ($rows as $row) {
                $id = $this->string($row['id'] ?? null);
                if (($row['credential_id'] ?? null) !== $credentialId) {
                    continue;
                }

                $revision = $this->unsignedField($row, 'revision');
                if ($revision === PHP_INT_MAX) {
                    throw new \RuntimeException('Passkey credential revision is exhausted.');
                }

                $connection->table($table)->where('id', '=', $id)->whereNull('revoked_at')
                    ->update(['revoked_at' => $now, 'revision' => $revision + 1]);
            }
        }, 3);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function save(PasskeyCredential $credential): void
    {
        if (!$credential->hasValidState()) {
            throw new \LogicException('Invalid passkey credential state.');
        }
        $this->insertRecord('passkeyCredentials', $this->record($credential));
    }

    /**
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function updateUsage(string $credentialId, int $signCount, int $usedAt): void
    {
        $credential = $this->findByCredentialId($credentialId);
        if (!$credential instanceof PasskeyCredential) {
            return;
        }

        if (!$this->compareAndSwap($credential, $credential->used($signCount, $usedAt))) {
            throw new \RuntimeException('Passkey credential changed concurrently during usage persistence.');
        }
    }

    /**
     * @param array<string, mixed> $row
     * @throws \RuntimeException
     */
    private function mapCredential(array $row): PasskeyCredential
    {
        return new PasskeyCredential(
            id: $this->string($row['id'] ?? ''),
            accountId: $this->string($row['account_id'] ?? ''),
            credentialId: $this->string($row['credential_id'] ?? ''),
            credentialRecordJson: $this->stringOrNull($row['credential_record'] ?? null),
            publicKey: $this->string($row['public_key'] ?? ''),
            signCount: $this->unsignedField($row, 'sign_count'),
            transports: DBLayerJson::decodeStringList($row['transports'] ?? null),
            createdAt: $this->unsignedField($row, 'created_at'),
            lastUsedAt: $this->nullableUnsignedField($row, 'last_used_at'),
            revokedAt: $this->nullableUnsignedField($row, 'revoked_at'),
            metadata: DBLayerJson::decode($row['metadata'] ?? null),
            revision: $this->unsignedField($row, 'revision'),
        );
    }

    /**
     * @param array<string, mixed> $row
     * @throws \RuntimeException
     */
    private function nullableUnsignedField(array $row, string $name): ?int
    {
        return ($row[$name] ?? null) === null ? null : $this->unsignedField($row, $name);
    }

    /** @return array<string, mixed> */
    private function record(PasskeyCredential $credential): array
    {
        return [
            'id' => $credential->id,
            'account_id' => $credential->accountId,
            'credential_id' => $credential->credentialId,
            'credential_id_hash' => hash('sha3-256', $credential->credentialId),
            'credential_record' => $credential->credentialRecordJson,
            'public_key' => $credential->publicKey,
            'sign_count' => $credential->signCount,
            'transports' => DBLayerJson::encodeList($credential->transports),
            'created_at' => $credential->createdAt,
            'last_used_at' => $credential->lastUsedAt,
            'revoked_at' => $credential->revokedAt,
            'metadata' => DBLayerJson::encode($credential->metadata),
            'revision' => $credential->revision,
        ];
    }

    /** @throws \Throwable */
    private function swapLocked(Connection $connection, ?PasskeyCredential $expected, PasskeyCredential $updated): bool
    {
        if ($expected === null) {
            if (!$updated->hasValidState() || $updated->revision !== 0) {
                return false;
            }

            return $connection->table($this->table('passkeyCredentials'))->insertIfAbsentAny($this->record($updated));
        }

        if (!$updated->isSuccessorOf($expected)) {
            return false;
        }

        $record = $this->record($updated);
        unset($record['id'], $record['account_id'], $record['credential_id'], $record['credential_id_hash'], $record['public_key'], $record['created_at']);

        $query = $connection->table($this->table('passkeyCredentials'))
            ->where('id', '=', $expected->id)->where('revision', '=', $expected->revision)->whereNull('revoked_at');
        $row = $this->mutationQuery($query->cloneBuilder())->first();
        if ($row === null || ValueNormalizer::unsignedInt($row['revision'] ?? null) !== $expected->revision
            || !$this->mapCredential($row)->matchesIdentity($expected)
        ) {
            return false;
        }

        return $query->update($record) === 1;
    }

    /**
     * @param array<string, mixed> $row
     * @throws \RuntimeException
     */
    private function unsignedField(array $row, string $name): int
    {
        $value = ValueNormalizer::unsignedInt($row[$name] ?? null);
        if ($value === null) {
            throw new \RuntimeException(sprintf('Stored passkey credential %s is malformed.', $name));
        }

        return $value;
    }
}
