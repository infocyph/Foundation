<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Epicrypt\Auth\OAuth\RefreshTokenGrant;
use Infocyph\Epicrypt\Auth\OAuth\RefreshTokenInspectionStatus;
use Infocyph\Epicrypt\Auth\OAuth\RefreshTokenRecord;
use Infocyph\Epicrypt\Auth\OAuth\RefreshTokenRotationStatus;
use Infocyph\Epicrypt\Auth\OAuth\RefreshTokenStoreInterface;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerJson;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerStore;

final readonly class DBLayerEpicryptRefreshTokenStore extends DBLayerStore implements RefreshTokenStoreInterface
{
    private const int ROTATION_TRANSACTION_ATTEMPTS = 3;

    /**
     * @throws \Throwable
     */
    #[\Override]
    public function create(#[\SensitiveParameter] RefreshTokenRecord $record): bool
    {
        return $this->connection()->transaction(function (Connection $transaction) use ($record): bool {
            $families = $this->table('oauthRefreshFamilies');
            if (!$transaction->table($families)->insertIfAbsent([
                'id' => $record->familyId,
                'authorization_id' => $record->grant->authorizationId,
                'expires_at' => $record->grant->expiresAt,
                'revision' => 0,
            ], ['id'])) {
                return false;
            }

            if ($transaction->table($this->table('oauthRefreshTokens'))->insertIfAbsent($this->values($record), ['id'])) {
                return true;
            }

            // A token identity conflict must not reserve an otherwise unused family.
            $transaction->table($families)->where('id', '=', $record->familyId)->delete();

            return false;
        }, self::ROTATION_TRANSACTION_ATTEMPTS) === true;
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \RuntimeException
     * @throws \Throwable
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    #[\Override]
    public function inspect(#[\SensitiveParameter] RefreshTokenRecord $record, int $now): RefreshTokenInspectionStatus
    {
        $row = $this->findRow($this->connection(), $record->tokenId);
        if ($row === null) {
            return RefreshTokenInspectionStatus::INVALID;
        }
        $stored = $this->mapRecord($row);
        if (!$stored->sameState($record)) {
            return RefreshTokenInspectionStatus::INVALID;
        }
        if ($this->intOrNull($row['revoked_at'] ?? null) !== null) {
            return RefreshTokenInspectionStatus::REVOKED;
        }
        if ($this->intOrNull($row['rotated_at'] ?? null) !== null) {
            return RefreshTokenInspectionStatus::CONSUMED;
        }
        if ($now >= $stored->grant->expiresAt || $now >= $stored->idleExpiresAt) {
            return RefreshTokenInspectionStatus::EXPIRED;
        }

        return RefreshTokenInspectionStatus::ACTIVE;
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function revokeAuthorization(string $authorizationId, int $revokedAt): int
    {
        $connection = $this->connection();
        $families = $connection->select(
            sprintf(
                'SELECT DISTINCT family_id FROM %s WHERE authorization_id = ? AND revoked_at IS NULL',
                $this->table('oauthRefreshTokens'),
            ),
            [$authorizationId],
        );
        if ($families === []) {
            return 0;
        }

        $connection->execute(
            sprintf(
                'UPDATE %s SET revoked_at = ? WHERE authorization_id = ? AND revoked_at IS NULL',
                $this->table('oauthRefreshTokens'),
            ),
            [$revokedAt, $authorizationId],
        );

        return count($families);
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function revokeFamily(string $tokenId, int $revokedAt): bool
    {
        $row = $this->findRow($this->connection(), $tokenId);
        if ($row === null) {
            return false;
        }
        $familyId = $this->string($row['family_id'] ?? '');
        $this->connection()->execute(
            sprintf(
                'UPDATE %s SET revoked_at = ? WHERE family_id = ? AND revoked_at IS NULL',
                $this->table('oauthRefreshTokens'),
            ),
            [$revokedAt, $familyId],
        );

        return true;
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
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    #[\Override]
    public function rotate(
        #[\SensitiveParameter]
        RefreshTokenRecord $current,
        #[\SensitiveParameter]
        RefreshTokenRecord $replacement,
        string $clientId,
        ?string $dpopKeyThumbprint,
        int $now,
    ): RefreshTokenRotationStatus {
        $result = $this->connection()->transaction(
            fn(Connection $transaction): RefreshTokenRotationStatus => $this->rotateTransaction(
                $transaction,
                $current,
                $replacement,
                $clientId,
                $dpopKeyThumbprint,
                $now,
            ),
            self::ROTATION_TRANSACTION_ATTEMPTS,
        );

        return $result instanceof RefreshTokenRotationStatus
            ? $result
            : throw new \RuntimeException('OAuth refresh-token transaction returned an invalid status.');
    }

    /**
     * @return array<string,mixed>|null
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Throwable
     */
    private function findRow(Connection $connection, string $tokenId): ?array
    {
        $row = $connection->select(
            sprintf('SELECT * FROM %s WHERE id = ?', $this->table('oauthRefreshTokens')),
            [$tokenId],
        )[0] ?? null;

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string,mixed> $row
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    private function mapRecord(array $row): RefreshTokenRecord
    {
        $expiresAt = $this->int($row['expires_at'] ?? 0);
        $idleExpiresAt = $this->intOrNull($row['idle_expires_at'] ?? null);
        $idleExpiresAt ??= $expiresAt;

        return new RefreshTokenRecord(
            tokenId: $this->string($row['id'] ?? ''),
            familyId: $this->string($row['family_id'] ?? ''),
            grant: new RefreshTokenGrant(
                authorizationId: $this->string($row['authorization_id'] ?? ''),
                subject: $this->string($row['account_id'] ?? ''),
                clientId: $this->string($row['client_id'] ?? ''),
                audiences: DBLayerJson::decodeStringList($row['audiences'] ?? null),
                scopes: DBLayerJson::decodeStringList($row['scopes'] ?? null),
                expiresAt: $expiresAt,
                dpopKeyThumbprint: $this->stringOrNull($row['dpop_jkt'] ?? null),
            ),
            issuedAt: $this->int($row['issued_at'] ?? 0),
            idleExpiresAt: $idleExpiresAt,
        );
    }

    /**
     * @throws \RuntimeException
     * @throws \Throwable
     */
    private function revokeFamilyUsing(Connection $connection, string $familyId, int $revokedAt): void
    {
        $connection->execute(
            sprintf(
                'UPDATE %s SET revoked_at = ? WHERE family_id = ? AND revoked_at IS NULL',
                $this->table('oauthRefreshTokens'),
            ),
            [$revokedAt, $familyId],
        );
    }

    /**
     * @throws \RuntimeException
     * @throws \Throwable
     * @throws \LogicException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    private function rotateTransaction(
        Connection $transaction,
        RefreshTokenRecord $current,
        RefreshTokenRecord $replacement,
        string $clientId,
        ?string $dpopKeyThumbprint,
        int $now,
    ): RefreshTokenRotationStatus {
        $row = $this->findRow($transaction, $current->tokenId);
        if ($row === null) {
            return RefreshTokenRotationStatus::INVALID;
        }

        $stored = $this->mapRecord($row);
        if (!$stored->sameState($current)) {
            return RefreshTokenRotationStatus::INVALID;
        }
        if ($this->intOrNull($row['revoked_at'] ?? null) !== null) {
            return RefreshTokenRotationStatus::REVOKED;
        }
        if ($this->intOrNull($row['rotated_at'] ?? null) !== null) {
            $this->revokeFamilyUsing($transaction, $stored->familyId, $now);

            return RefreshTokenRotationStatus::REUSED;
        }
        $invalid = $this->replacementFailure($stored, $replacement, $clientId, $dpopKeyThumbprint, $now);
        if ($invalid !== null) {
            return $invalid;
        }
        if ($this->findRow($transaction, $replacement->tokenId) !== null) {
            return RefreshTokenRotationStatus::CONFLICT;
        }

        $affected = $transaction->execute(
            sprintf(
                'UPDATE %s SET rotated_at = ? WHERE id = ? AND rotated_at IS NULL AND revoked_at IS NULL',
                $this->table('oauthRefreshTokens'),
            ),
            [$now, $current->tokenId],
        )->rowCount();
        if ($affected !== 1) {
            return RefreshTokenRotationStatus::CONFLICT;
        }

        if (!$transaction->table($this->table('oauthRefreshTokens'))->insert($this->values($replacement))) {
            throw new \RuntimeException('OAuth refresh replacement was not inserted.');
        }

        return RefreshTokenRotationStatus::ROTATED;
    }

    private function replacementFailure(
        RefreshTokenRecord $stored,
        RefreshTokenRecord $replacement,
        string $clientId,
        ?string $dpopKeyThumbprint,
        int $now,
    ): ?RefreshTokenRotationStatus {
        if ($now >= $stored->grant->expiresAt || $now >= $stored->idleExpiresAt) {
            return RefreshTokenRotationStatus::EXPIRED;
        }
        if (!hash_equals($stored->grant->clientId, $clientId)) {
            return RefreshTokenRotationStatus::CLIENT_MISMATCH;
        }
        $sender = $stored->grant->dpopKeyThumbprint;
        if ($sender === null || $dpopKeyThumbprint === null
            ? $sender !== $dpopKeyThumbprint
            : !hash_equals($sender, $dpopKeyThumbprint)) {
            return RefreshTokenRotationStatus::SENDER_MISMATCH;
        }
        if ($replacement->familyId !== $stored->familyId
            || !$stored->grant->sameAuthorization($replacement->grant)
            || $replacement->issuedAt !== $now
            || $replacement->idleExpiresAt <= $now
            || $replacement->idleExpiresAt > $stored->grant->expiresAt) {
            return RefreshTokenRotationStatus::INVALID;
        }
        if (!$stored->grant->scopesContain($replacement->grant)) {
            return RefreshTokenRotationStatus::SCOPE_MISMATCH;
        }

        return null;
    }

    /**
     * @return array<string,mixed>
     * @throws \Throwable
     */
    private function values(RefreshTokenRecord $record): array
    {
        $grant = $record->grant;

        return [
            'id' => $record->tokenId,
            'token_hash' => hash('sha256', "epicrypt-refresh\0" . $record->tokenId),
            'family_id' => $record->familyId,
            'client_id' => $grant->clientId,
            'account_id' => $grant->subject,
            'device_id' => null,
            'authorization_id' => $grant->authorizationId,
            'scopes' => DBLayerJson::encodeList($grant->scopes),
            'audiences' => DBLayerJson::encodeList($grant->audiences),
            'issued_at' => $record->issuedAt,
            'expires_at' => $grant->expiresAt,
            'idle_expires_at' => $record->idleExpiresAt,
            'dpop_jkt' => $grant->dpopKeyThumbprint,
            'rotated_at' => null,
            'revoked_at' => null,
            'metadata' => null,
        ];
    }
}
