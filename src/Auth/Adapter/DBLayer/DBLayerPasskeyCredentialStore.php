<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Auth\Passkey\PasskeyCredential;
use Infocyph\Foundation\Auth\Passkey\PasskeyCredentialCompareAndSwapStoreInterface;

final readonly class DBLayerPasskeyCredentialStore extends ClockedDBLayerStore implements PasskeyCredentialCompareAndSwapStoreInterface
{
    /**
     * @throws \Throwable
     */
    #[\Override]
    public function compareAndSwap(?PasskeyCredential $expected, PasskeyCredential $updated): bool
    {
        if ($expected === null) {
            if ($updated->revision !== 0) {
                return false;
            }

            return $this->query('passkeyCredentials')->insertIfAbsent($this->record($updated), ['id']);
        }

        if (!$updated->matchesIdentity($expected) || $updated->revision !== $expected->revision + 1 || $expected->isRevoked()) {
            return false;
        }

        $record = $this->record($updated);
        unset($record['id'], $record['account_id'], $record['credential_id'], $record['credential_id_hash'], $record['public_key'], $record['created_at']);

        return $this->connection()->transaction(function (Connection $connection) use ($expected, $record): bool {
            $query = $connection->table($this->table('passkeyCredentials'))
                ->where('id', '=', $expected->id)->where('revision', '=', $expected->revision)->whereNull('revoked_at');
            $row = $query->cloneBuilder()->lockForUpdate()->first();
            if ($row === null || !$this->mapCredential($row)->matchesIdentity($expected)) {
                return false;
            }

            return $query->update($record) === 1;
        }, 3) === true;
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
        $credential = $this->firstMapped(
            sprintf('SELECT * FROM %s WHERE credential_id_hash = ? AND revoked_at IS NULL', $this->table('passkeyCredentials')),
            $this->mapCredential(...),
            [hash('sha3-256', $credentialId)],
        );

        return $credential?->credentialId === $credentialId ? $credential : null;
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
        return $this->allMapped(
            sprintf('SELECT * FROM %s WHERE account_id = ? AND revoked_at IS NULL', $this->table('passkeyCredentials')),
            $this->mapCredential(...),
            [$accountId],
        );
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
        $this->execute(
            sprintf(
                'UPDATE %s SET revoked_at = ?, revision = revision + 1 WHERE (credential_id_hash = ? OR id = ?) AND revoked_at IS NULL',
                $this->table('passkeyCredentials'),
            ),
            [$this->now(), hash('sha3-256', $credentialId), $credentialId],
        );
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
        $this->upsertRecord('passkeyCredentials', 'id', $this->record($credential));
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

    /** @param array<string, mixed> $row */
    private function mapCredential(array $row): PasskeyCredential
    {
        return new PasskeyCredential(
            id: $this->string($row['id'] ?? ''),
            accountId: $this->string($row['account_id'] ?? ''),
            credentialId: $this->string($row['credential_id'] ?? ''),
            credentialRecordJson: $this->stringOrNull($row['credential_record'] ?? null),
            publicKey: $this->string($row['public_key'] ?? ''),
            signCount: $this->int($row['sign_count'] ?? 0),
            transports: DBLayerJson::decodeStringList($row['transports'] ?? null),
            createdAt: $this->int($row['created_at'] ?? 0),
            lastUsedAt: $this->intOrNull($row['last_used_at'] ?? null),
            revokedAt: $this->intOrNull($row['revoked_at'] ?? null),
            metadata: DBLayerJson::decode($row['metadata'] ?? null),
            revision: $this->int($row['revision'] ?? 0),
        );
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
}
