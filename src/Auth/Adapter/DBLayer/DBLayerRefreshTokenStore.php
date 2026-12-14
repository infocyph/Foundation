<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Auth\Authentication\TokenAuth\RefreshTokenRecord;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\RefreshTokenStoreInterface;

/**
 * Native DBLayer refresh-token persistence adapter.
 *
 * @api
 */
final readonly class DBLayerRefreshTokenStore extends DBLayerFamilyTokenStore implements RefreshTokenStoreInterface
{
    /** @throws \Throwable */
    #[\Override]
    public function accept(RefreshTokenRecord $expected, AccountProviderInterface $accounts): bool
    {
        return $this->accountConnection($accounts)->transaction(function (Connection $connection) use ($expected): bool {
            if (!$this->lockEligibleAccount($connection, $expected->accountId, $expected->securityEpoch)
                || !$this->lockActiveFamily($connection, 'refreshTokens', $expected->familyId, $expected->accountId)
            ) {
                return false;
            }

            $row = $this->mutationQuery($connection->table($this->table('refreshTokens'))->where('id', '=', $expected->id))->first();
            if ($row === null) {
                return false;
            }

            $actual = $this->mapRecord($row);

            return $actual->matchesCredential($expected) && $actual->rotatedAt === null
                && !$actual->isRevoked() && !$actual->isExpiredAt($this->now());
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
    public function find(string $tokenId): ?RefreshTokenRecord
    {
        $row = $this->query('refreshTokens')->where('id', '=', $tokenId)->first();

        return $row !== null && ($row['id'] ?? null) === $tokenId && $this->hasFamilyOwner('refreshTokens', $row)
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
    public function revokeFamily(string $familyId): void
    {
        $this->revokeTokenFamily('refreshTokens', $familyId);
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function rotate(string $tokenId, RefreshTokenRecord $replacement): void
    {
        $current = $this->find($tokenId);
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
    public function rotateIfActive(RefreshTokenRecord $current, RefreshTokenRecord $replacement, ?AccountProviderInterface $accounts = null): bool
    {
        if ($replacement->id === $current->id
            || $replacement->accountId !== $current->accountId
            || $replacement->familyId !== $current->familyId
            || $replacement->securityEpoch !== $current->securityEpoch
            || $replacement->clientId !== $current->clientId
            || $replacement->deviceId !== $current->deviceId
        ) {
            return false;
        }

        return $this->rotateTokenIfActive(
            'refreshTokens',
            $current->id,
            $current->accountId,
            $current->familyId,
            'token_hash',
            $current->tokenHash,
            $current->securityEpoch,
            ['client_id' => $current->clientId, 'device_id' => $current->deviceId],
            fn() => $this->insertRecord('refreshTokens', $this->record($replacement)),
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
    public function save(RefreshTokenRecord $record): void
    {
        if (!$this->issueToken('refreshTokens', $record->familyId, $record->accountId, $this->record($record))) {
            throw new \LogicException('Token family identity already exists.');
        }
    }

    /** @throws \Throwable */
    #[\Override]
    public function saveForAccount(RefreshTokenRecord $record, AccountProviderInterface $accounts): bool
    {
        return $this->issueToken('refreshTokens', $record->familyId, $record->accountId, $this->record($record), $accounts);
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
        return $this->tokenFamilyWasRevoked('refreshTokens', $familyId);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapRecord(array $row): RefreshTokenRecord
    {
        return new RefreshTokenRecord(
            tokenHash: $this->string($row['token_hash'] ?? ''),
            clientId: $this->stringOrNull($row['client_id'] ?? null),
            deviceId: $this->stringOrNull($row['device_id'] ?? null),
            id: $this->string($row['id'] ?? ''),
            accountId: $this->string($row['account_id'] ?? ''),
            familyId: $this->string($row['family_id'] ?? ''),
            issuedAt: $this->int($row['issued_at'] ?? 0),
            expiresAt: $this->int($row['expires_at'] ?? 0),
            rotatedAt: $this->intOrNull($row['rotated_at'] ?? null),
            revokedAt: $this->intOrNull($row['revoked_at'] ?? null),
            metadata: DBLayerJson::decode($row['metadata'] ?? null),
            securityEpoch: $this->epoch($row['security_epoch'] ?? null),
        );
    }

    /** @return array<string, mixed> */
    private function record(RefreshTokenRecord $record): array
    {
        return [
            'id' => $record->id,
            'account_id' => $record->accountId,
            'token_hash' => $record->tokenHash,
            'family_id' => $record->familyId,
            'client_id' => $record->clientId,
            'device_id' => $record->deviceId,
            'issued_at' => $record->issuedAt,
            'expires_at' => $record->expiresAt,
            'rotated_at' => $record->rotatedAt,
            'revoked_at' => $record->revokedAt,
            'metadata' => DBLayerJson::encode($record->metadata),
            'security_epoch' => $record->securityEpoch,
        ];
    }
}
