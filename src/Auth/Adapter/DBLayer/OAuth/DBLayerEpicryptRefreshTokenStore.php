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
use Infocyph\Foundation\Database\AuthSchema\AuthTables;

final readonly class DBLayerEpicryptRefreshTokenStore extends DBLayerStore implements RefreshTokenStoreInterface
{
    private const int ROTATION_TRANSACTION_ATTEMPTS = 3;

    /**
     * @throws \Throwable
     */
    #[\Override]
    public function create(#[\SensitiveParameter] RefreshTokenRecord $record): bool
    {
        $expected = $this->oauthAuthorizationBinding($record->grant->authorizationId);

        return $this->connection()->transaction(fn(Connection $transaction): bool => $this->createTransaction($transaction, $record, $expected), self::ROTATION_TRANSACTION_ATTEMPTS) === true;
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
        if ($row === null || !$this->validTokenTimeline($row)) {
            return RefreshTokenInspectionStatus::INVALID;
        }
        $stored = $this->mapRecord($row);
        if (!$stored->sameState($record)) {
            return RefreshTokenInspectionStatus::INVALID;
        }
        if ($this->intOrNull($row['family_revoked_at'] ?? null) !== null
            || $this->intOrNull($row['revoked_at'] ?? null) !== null) {
            return RefreshTokenInspectionStatus::REVOKED;
        }
        if ($this->intOrNull($row['rotated_at'] ?? null) !== null) {
            return RefreshTokenInspectionStatus::CONSUMED;
        }
        if ($now >= $stored->grant->expiresAt || $now >= $stored->idleExpiresAt) {
            return RefreshTokenInspectionStatus::EXPIRED;
        }

        return $this->eligibleGrant($this->boundOAuthAuthorizationRow($record->grant->authorizationId), $record->grant, $now)
            ? RefreshTokenInspectionStatus::ACTIVE
            : RefreshTokenInspectionStatus::REVOKED;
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
        if ($revokedAt < 1) {
            return 0;
        }

        $result = $this->connection()->transaction(function (Connection $transaction) use ($authorizationId, $revokedAt): int {
            $families = $this->table('oauthRefreshFamilies');
            $tokens = AuthTables::physicalName($transaction, $this->table('oauthRefreshTokens'));
            $count = $transaction->table($families)
                ->where('authorization_id', '=', $authorizationId)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => $revokedAt]);

            if ($count > 0) {
                // Only families marked revoked by the durable registry may be mirrored.
                $transaction->execute(sprintf(
                    'UPDATE %s SET revoked_at = ? WHERE authorization_id = ? AND revoked_at IS NULL AND EXISTS (SELECT 1 FROM %s f WHERE f.id = %s.family_id AND f.revoked_at = ?)',
                    $tokens,
                    AuthTables::physicalName($transaction, $families),
                    $tokens,
                ), [$revokedAt, $authorizationId, $revokedAt]);
            }

            return $count;
        }, self::ROTATION_TRANSACTION_ATTEMPTS);

        return is_int($result) ? $result : throw new \RuntimeException('OAuth family revocation returned an invalid count.');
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
        if ($revokedAt < 1) {
            return false;
        }

        return $this->connection()->transaction(function (Connection $transaction) use ($tokenId, $revokedAt): bool {
            // Acquire the family write lock before reading token state, also
            // avoiding SQLite's deferred read-to-write lock upgrade race.
            $locked = $transaction->execute(sprintf(
                'UPDATE %s SET revision = revision + 1 WHERE id IN (SELECT family_id FROM %s WHERE id = ?)',
                AuthTables::physicalName($transaction, $this->table('oauthRefreshFamilies')),
                AuthTables::physicalName($transaction, $this->table('oauthRefreshTokens')),
            ), [$tokenId])->rowCount();
            if ($locked !== 1) {
                return false;
            }

            $row = $this->findRow($transaction, $tokenId, true);
            if ($row === null) {
                throw new \RuntimeException('Locked OAuth refresh family has no token record.');
            }

            if (($row['id'] ?? null) !== $tokenId) {
                return false;
            }

            $this->revokeFamilyUsing($transaction, $this->string($row['family_id'] ?? ''), $revokedAt);

            return true;
        }, self::ROTATION_TRANSACTION_ATTEMPTS) === true;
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
        $expected = $this->oauthAuthorizationBinding($current->grant->authorizationId);
        $result = $this->connection()->transaction(
            fn(Connection $transaction): RefreshTokenRotationStatus => $this->rotateTransaction(
                $transaction,
                $current,
                $replacement,
                $clientId,
                $dpopKeyThumbprint,
                $now,
                $expected,
            ),
            self::ROTATION_TRANSACTION_ATTEMPTS,
        );

        return $result instanceof RefreshTokenRotationStatus
            ? $result
            : throw new \RuntimeException('OAuth refresh-token transaction returned an invalid status.');
    }

    /** @throws \Throwable */
    private function claimReplacement(Connection $transaction, RefreshTokenRecord $replacement): bool
    {
        if ($transaction->table($this->table('oauthRefreshTokens'))->insertIfAbsent($this->values($replacement), ['id'])) {
            return true;
        }
        if ($this->findRow($transaction, $replacement->tokenId, true) !== null) {
            return false;
        }

        throw new \RuntimeException('OAuth refresh replacement was not inserted.');
    }

    /** @param array<string, mixed> $authorization */
    private function containsGrantScopes(array $authorization, RefreshTokenGrant $grant): bool
    {
        $scopes = DBLayerJson::decodeStrictStringList($authorization['scopes'] ?? null);

        return $scopes !== null && array_all($grant->scopes, static fn(string $scope): bool => in_array($scope, $scopes, true));
    }

    /**
     * @param array<string,mixed>|null $expected
     * @throws \Throwable
     */
    private function createTransaction(Connection $transaction, #[\SensitiveParameter] RefreshTokenRecord $record, ?array $expected): bool
    {
        if (!$this->eligibleGrant($this->lockOAuthAuthorization($transaction, $record->grant->authorizationId, $expected), $record->grant, $record->issuedAt)) {
            return false;
        }

        $families = $this->table('oauthRefreshFamilies');
        if (!$transaction->table($families)->insertIfAbsent([
            'id' => $record->familyId,
            'authorization_id' => $record->grant->authorizationId,
            'expires_at' => $record->grant->expiresAt,
            'revision' => 0,
        ], ['id'])) {
            if ($this->mutationQuery($transaction->table($families)->where('id', '=', $record->familyId))->first() === null) {
                throw new \RuntimeException('OAuth refresh family was not inserted.');
            }

            return false;
        }

        if ($transaction->table($this->table('oauthRefreshTokens'))->insertIfAbsent($this->values($record), ['id'])) {
            return true;
        }

        if ($this->findRow($transaction, $record->tokenId, true) === null) {
            throw new \RuntimeException('Initial OAuth refresh token was not inserted.');
        }

        // A token identity conflict must not reserve an otherwise unused family.
        if ($transaction->table($families)->where('id', '=', $record->familyId)->delete() !== 1) {
            throw new \RuntimeException('Unused OAuth refresh family was not released.');
        }

        return false;
    }

    /** @param array<string, mixed>|null $authorization */
    private function eligibleGrant(?array $authorization, RefreshTokenGrant $grant, int $now): bool
    {
        return $authorization !== null && ($authorization['id'] ?? null) === $grant->authorizationId
            && ($authorization['account_id'] ?? null) === $grant->subject
            && ($authorization['client_id'] ?? null) === $grant->clientId
            && ($authorization['revoked_at'] ?? null) === null
            && $this->validUnsignedFields($authorization, ['created_at', 'expires_at'])
            && $this->int($authorization['created_at'] ?? null) <= $now
            && $this->int($authorization['expires_at'] ?? null) >= $grant->expiresAt
            && $grant->expiresAt > $now
            && DBLayerJson::decodeStrictStringList($authorization['audiences'] ?? null) === $grant->audiences
            && $this->containsGrantScopes($authorization, $grant);
    }

    /**
     * @return array<string,mixed>|null
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Throwable
     */
    private function findRow(Connection $connection, string $tokenId, bool $forUpdate = false): ?array
    {
        $query = $connection->table($this->table('oauthRefreshTokens'))
            ->as('t')
            ->joinAs($this->table('oauthRefreshFamilies'), 'f', 't.family_id', '=', 'f.id')
            ->addSelectAs('f.id', 'registry_family_id')
            ->addSelectAs('f.authorization_id', 'registry_authorization_id')
            ->addSelectAs('f.expires_at', 'registry_expires_at')
            ->addSelectAs('f.revoked_at', 'family_revoked_at')
            ->addSelect('t.*')
            ->where('t.id', '=', $tokenId);

        $row = ($forUpdate ? $this->mutationQuery($query) : $query)->first();

        return $row !== null && ($row['id'] ?? null) === $tokenId
            && ($row['family_id'] ?? null) === ($row['registry_family_id'] ?? null)
            && ($row['authorization_id'] ?? null) === ($row['registry_authorization_id'] ?? null)
            && $this->validUnsignedFields($row, ['registry_expires_at', 'expires_at'])
            && $this->int($row['registry_expires_at']) === $this->int($row['expires_at']) ? $row : null;
    }

    /**
     * @param array<string,mixed> $row
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     * @throws \RuntimeException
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
                audiences: DBLayerJson::requireStringList($row['audiences'] ?? null),
                scopes: DBLayerJson::requireStringList($row['scopes'] ?? null),
                expiresAt: $expiresAt,
                dpopKeyThumbprint: $this->stringOrNull($row['dpop_jkt'] ?? null),
            ),
            issuedAt: $this->int($row['issued_at'] ?? 0),
            idleExpiresAt: $idleExpiresAt,
        );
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
     * @throws \RuntimeException
     * @throws \Throwable
     */
    private function revokeFamilyUsing(Connection $connection, string $familyId, int $revokedAt): void
    {
        $connection->table($this->table('oauthRefreshFamilies'))
            ->where('id', '=', $familyId)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => $revokedAt]);
        $connection->execute(
            sprintf(
                'UPDATE %s SET revoked_at = ? WHERE family_id = ? AND revoked_at IS NULL',
                AuthTables::physicalName($connection, $this->table('oauthRefreshTokens')),
            ),
            [$revokedAt, $familyId],
        );
    }

    /**
     * @throws \RuntimeException
     * @throws \Throwable
     * @throws \LogicException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     * @param array<string,mixed>|null $expected
     */
    private function rotateTransaction(
        Connection $transaction,
        RefreshTokenRecord $current,
        RefreshTokenRecord $replacement,
        string $clientId,
        ?string $dpopKeyThumbprint,
        int $now,
        ?array $expected,
    ): RefreshTokenRotationStatus {
        if (!$this->eligibleGrant($this->lockOAuthAuthorization($transaction, $current->grant->authorizationId, $expected), $current->grant, $now)) {
            return RefreshTokenRotationStatus::REVOKED;
        }

        // Write-lock the durable family before reading any token state. SQLite's
        // native SELECT lock is a no-op, so a real mutation is required here.
        $locked = $transaction->execute(
            sprintf('UPDATE %s SET revision = revision + 1 WHERE id = ?', AuthTables::physicalName($transaction, $this->table('oauthRefreshFamilies'))),
            [$current->familyId],
        )->rowCount();
        if ($locked !== 1) {
            return RefreshTokenRotationStatus::INVALID;
        }

        $row = $this->findRow($transaction, $current->tokenId, true);
        if ($row === null || !$this->validTokenTimeline($row)) {
            return RefreshTokenRotationStatus::INVALID;
        }

        $stored = $this->mapRecord($row);
        if (!$stored->sameState($current)) {
            return RefreshTokenRotationStatus::INVALID;
        }
        if ($this->intOrNull($row['family_revoked_at'] ?? null) !== null
            || $this->intOrNull($row['revoked_at'] ?? null) !== null) {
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
        // Claim the replacement before consuming its predecessor. A collision
        // can now return CONFLICT without leaving the predecessor consumed.
        if (!$this->claimReplacement($transaction, $replacement)) {
            return RefreshTokenRotationStatus::CONFLICT;
        }

        $affected = $transaction->execute(
            sprintf(
                'UPDATE %s SET rotated_at = ? WHERE id = ? AND rotated_at IS NULL AND revoked_at IS NULL',
                AuthTables::physicalName($transaction, $this->table('oauthRefreshTokens')),
            ),
            [$now, $current->tokenId],
        )->rowCount();
        if ($affected !== 1) {
            throw new \RuntimeException('Locked OAuth refresh predecessor was not consumed.');
        }

        return RefreshTokenRotationStatus::ROTATED;
    }

    /** @param array<string, mixed> $row */
    private function validTokenTimeline(array $row): bool
    {
        return $this->validUnsignedFields($row, ['expires_at', 'issued_at', 'idle_expires_at'], ['family_revoked_at', 'revoked_at', 'rotated_at'])
            && DBLayerJson::decodeStrictStringList($row['scopes'] ?? null) !== null
            && DBLayerJson::decodeStrictStringList($row['audiences'] ?? null) !== null;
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
