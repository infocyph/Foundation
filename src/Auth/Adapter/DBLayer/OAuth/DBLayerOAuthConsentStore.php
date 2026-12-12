<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerJson;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerStore;
use Infocyph\Foundation\Auth\OAuth\Consent\OAuthConsent;
use Infocyph\Foundation\Auth\OAuth\Contract\OAuthConsentStoreInterface;

final readonly class DBLayerOAuthConsentStore extends DBLayerStore implements OAuthConsentStoreInterface
{
    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function find(string $accountId, string $clientId, string $scopeFingerprint): ?OAuthConsent
    {
        $row = $this->query('oauthConsents')
            ->where('account_id', '=', $accountId)
            ->where('client_id', '=', $clientId)
            ->where('scope_fingerprint', '=', $scopeFingerprint)
            ->first();

        return $row !== null
            && ($row['account_id'] ?? null) === $accountId
            && ($row['client_id'] ?? null) === $clientId
            && ($row['scope_fingerprint'] ?? null) === $scopeFingerprint
            ? $this->mapConsent($row)
            : null;
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function findActive(string $accountId, string $clientId, string $scopeFingerprint): ?OAuthConsent
    {
        $consent = $this->find($accountId, $clientId, $scopeFingerprint);

        return $consent instanceof OAuthConsent && $consent->revokedAt === null ? $consent : null;
    }

    /** @throws \Throwable */
    #[\Override]
    public function grant(OAuthConsent $consent): OAuthConsent
    {
        if (!$consent->active() || !hash_equals($consent->scopeFingerprint, OAuthConsent::fingerprint($consent->scopes, $consent->audiences))) {
            throw new \InvalidArgumentException('OAuth consent grant requires an active matching scope and audience identity.');
        }

        $result = $this->connection()->transaction(
            fn(Connection $connection): OAuthConsent => $this->grantUsing($connection, $consent),
            3,
        );
        if (!$result instanceof OAuthConsent) {
            throw new \RuntimeException('OAuth consent grant returned an invalid result.');
        }

        return $result;
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function revoke(string $accountId, string $clientId, int $revokedAt): int
    {
        $result = $this->connection()->transaction(function (Connection $connection) use ($accountId, $clientId, $revokedAt): int {
            $table = $this->table('oauthConsents');
            $rows = $connection->table($table)
                ->addSelectAs('id', 'id')
                ->addSelectAs('account_id', 'account_id')
                ->addSelectAs('client_id', 'client_id')
                ->where('account_id', '=', $accountId)
                ->where('client_id', '=', $clientId)
                ->whereNull('revoked_at')
                ->orderBy('id', 'asc')
                ->lockForUpdate()
                ->get();
            $affected = 0;
            foreach ($rows as $row) {
                if (($row['account_id'] ?? null) !== $accountId || ($row['client_id'] ?? null) !== $clientId) {
                    continue;
                }

                $affected += $connection->table($table)
                    ->where('id', '=', $this->string($row['id'] ?? ''))
                    ->whereNull('revoked_at')
                    ->update(['revoked_at' => $revokedAt]);
            }

            return $affected;
        }, 3);

        if (!is_int($result)) {
            throw new \RuntimeException('OAuth consent revocation returned an invalid result.');
        }

        return $result;
    }

    /** @throws \Throwable */
    private function grantUsing(Connection $connection, OAuthConsent $consent): OAuthConsent
    {
        $table = $this->table('oauthConsents');
        $values = [
            'id' => $consent->id,
            'account_id' => $consent->accountId,
            'client_id' => $consent->clientId,
            'scope_fingerprint' => $consent->scopeFingerprint,
            'scopes' => DBLayerJson::encodeList($consent->scopes),
            'audiences' => DBLayerJson::encodeList($consent->audiences),
            'granted_at' => $consent->grantedAt,
            'revoked_at' => null,
            'metadata' => DBLayerJson::encode($consent->metadata),
        ];
        if ($connection->table($table)->insertIfAbsentAny($values)) {
            return $consent;
        }

        $row = $connection->table($table)
            ->where('account_id', '=', $consent->accountId)
            ->where('client_id', '=', $consent->clientId)
            ->where('scope_fingerprint', '=', $consent->scopeFingerprint)
            ->lockForUpdate()
            ->first();
        if ($row === null) {
            throw new \RuntimeException('OAuth consent claim conflicted with an unrelated identity.');
        }

        $existing = $this->mapConsent($row);
        if ($existing->accountId !== $consent->accountId
            || $existing->clientId !== $consent->clientId
            || $existing->scopeFingerprint !== $consent->scopeFingerprint
            || !hash_equals($consent->scopeFingerprint, OAuthConsent::fingerprint($existing->scopes, $existing->audiences))
        ) {
            throw new \RuntimeException('Stored OAuth consent does not match its authorization identity.');
        }
        if ($existing->revokedAt === null) {
            return $existing;
        }
        if ($consent->grantedAt < $existing->revokedAt) {
            throw new \RuntimeException('OAuth consent grant predates its revocation.');
        }

        $affected = $connection->table($table)->where('id', '=', $existing->id)
            ->where('revoked_at', '=', $existing->revokedAt)
            ->update(['granted_at' => $consent->grantedAt, 'revoked_at' => null]);
        if ($affected !== 1) {
            throw new \RuntimeException('Locked OAuth consent was not regranted.');
        }

        return new OAuthConsent(
            id: $existing->id,
            accountId: $existing->accountId,
            clientId: $existing->clientId,
            scopeFingerprint: $existing->scopeFingerprint,
            scopes: $existing->scopes,
            audiences: $existing->audiences,
            grantedAt: $consent->grantedAt,
            metadata: $existing->metadata,
        );
    }

    /**
     * @param array<string, mixed> $row
     * @throws \RuntimeException
     */
    private function mapConsent(array $row): OAuthConsent
    {
        if (!$this->validUnsignedFields($row, ['granted_at'], ['revoked_at'])) {
            throw new \RuntimeException('Stored OAuth consent timeline is malformed.');
        }

        return new OAuthConsent(
            id: $this->string($row['id'] ?? ''),
            accountId: $this->string($row['account_id'] ?? ''),
            clientId: $this->string($row['client_id'] ?? ''),
            scopeFingerprint: $this->string($row['scope_fingerprint'] ?? ''),
            scopes: DBLayerJson::requireStringList($row['scopes'] ?? null),
            audiences: DBLayerJson::requireStringList($row['audiences'] ?? null),
            grantedAt: $this->int($row['granted_at'] ?? 0),
            revokedAt: $this->intOrNull($row['revoked_at'] ?? null),
            metadata: DBLayerJson::decode($row['metadata'] ?? null),
        );
    }
}
