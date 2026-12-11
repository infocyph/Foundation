<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Auth\Authentication\RememberMe\RememberTokenRecord;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\RememberTokenStoreInterface;

/**
 * Native DBLayer remember-token persistence adapter.
 *
 * @api
 */
final readonly class DBLayerRememberTokenStore extends DBLayerFamilyTokenStore implements RememberTokenStoreInterface
{
    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function find(string $recordId): ?RememberTokenRecord
    {
        $row = $this->query('rememberTokens')->where('id', '=', $recordId)->first();

        return $row !== null && ($row['id'] ?? null) === $recordId && $this->hasFamilyOwner('rememberTokens', $row)
            ? $this->mapRecord($row) : null;
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function findBySelector(string $selector): ?RememberTokenRecord
    {
        $row = $this->query('rememberTokens')->where('selector', '=', $selector)->first();

        return $row !== null && ($row['selector'] ?? null) === $selector && $this->hasFamilyOwner('rememberTokens', $row)
            ? $this->mapRecord($row) : null;
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function markUsed(RememberTokenRecord $expected, int $usedAt, ?AccountProviderInterface $accounts = null): ?RememberTokenRecord
    {
        $connection = $accounts === null ? $this->connection() : $this->accountConnection($accounts);

        return $this->recordResult($connection->transaction(function (Connection $connection) use ($expected, $usedAt, $accounts): ?RememberTokenRecord {
            if ($accounts !== null && !$this->lockEligibleAccount($connection, $expected->accountId, $expected->securityEpoch)) {
                return null;
            }
            if (!$this->lockActiveFamily($connection, 'rememberTokens', $expected->familyId, $expected->accountId)) {
                return null;
            }

            $query = $connection->table($this->table('rememberTokens'))->where('id', '=', $expected->id)
                ->whereNull('revoked_at')->whereNull('rotated_at')->where('expires_at', '>', $this->now());
            $row = $query->cloneBuilder()->lockForUpdate()->first();
            if ($row === null) {
                return null;
            }

            $actual = $this->mapRecord($row);
            if (!$actual->matchesCredential($expected)) {
                return null;
            }

            if ($actual->lastUsedAt !== null && $usedAt <= $actual->lastUsedAt) {
                return $actual;
            }

            return $query->update(['last_used_at' => $usedAt]) === 1 ? $actual->withLastUsedAt($usedAt) : null;
        }, 3), RememberTokenRecord::class);
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function revokeFamily(string $familyId): void
    {
        $this->revokeTokenFamily('rememberTokens', $familyId);
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function rotate(string $recordId, RememberTokenRecord $replacement): void
    {
        $current = $this->find($recordId);
        if ($current === null || !$this->rotateIfActive($current, $replacement)) {
            throw new \RuntimeException('Token cannot be rotated more than once.');
        }
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\TransactionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    #[\Override]
    public function rotateIfActive(RememberTokenRecord $current, RememberTokenRecord $replacement, ?AccountProviderInterface $accounts = null): bool
    {
        if ($replacement->id === $current->id
            || $replacement->accountId !== $current->accountId
            || $replacement->familyId !== $current->familyId
            || $replacement->securityEpoch !== $current->securityEpoch
            || $replacement->deviceId !== $current->deviceId
        ) {
            return false;
        }

        return $this->rotateTokenIfActive(
            'rememberTokens',
            $current->id,
            $current->accountId,
            $current->familyId,
            'verifier_hash',
            $current->verifierHash,
            $current->securityEpoch,
            ['device_id' => $current->deviceId, 'selector' => $current->selector],
            fn() => $this->insertRecord('rememberTokens', $this->record($replacement)),
            $accounts,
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
    public function save(RememberTokenRecord $record): void
    {
        if (!$this->issueToken('rememberTokens', $record->familyId, $record->accountId, $this->record($record))) {
            throw new \LogicException('Token family identity already exists.');
        }
    }

    /** @throws \Throwable */
    #[\Override]
    public function saveForAccount(RememberTokenRecord $record, AccountProviderInterface $accounts): bool
    {
        return $this->issueToken('rememberTokens', $record->familyId, $record->accountId, $this->record($record), $accounts);
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function wasFamilyRevoked(string $familyId): bool
    {
        return $this->tokenFamilyWasRevoked('rememberTokens', $familyId);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapRecord(array $row): RememberTokenRecord
    {
        return new RememberTokenRecord(
            deviceId: $this->string($row['device_id'] ?? ''),
            selector: $this->string($row['selector'] ?? ''),
            verifierHash: $this->string($row['verifier_hash'] ?? ''),
            id: $this->string($row['id'] ?? ''),
            accountId: $this->string($row['account_id'] ?? ''),
            familyId: $this->string($row['family_id'] ?? ''),
            issuedAt: $this->int($row['issued_at'] ?? 0),
            expiresAt: $this->int($row['expires_at'] ?? 0),
            lastUsedAt: $this->intOrNull($row['last_used_at'] ?? null),
            rotatedAt: $this->intOrNull($row['rotated_at'] ?? null),
            revokedAt: $this->intOrNull($row['revoked_at'] ?? null),
            metadata: DBLayerJson::decode($row['metadata'] ?? null),
            securityEpoch: $this->int($row['security_epoch'] ?? null),
        );
    }

    /** @return array<string, mixed> */
    private function record(RememberTokenRecord $record): array
    {
        return [
            'id' => $record->id,
            'account_id' => $record->accountId,
            'device_id' => $record->deviceId,
            'selector' => $record->selector,
            'verifier_hash' => $record->verifierHash,
            'family_id' => $record->familyId,
            'issued_at' => $record->issuedAt,
            'expires_at' => $record->expiresAt,
            'last_used_at' => $record->lastUsedAt,
            'rotated_at' => $record->rotatedAt,
            'revoked_at' => $record->revokedAt,
            'metadata' => DBLayerJson::encode($record->metadata),
            'security_epoch' => $record->securityEpoch,
        ];
    }
}
