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

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function save(OAuthConsent $consent): void
    {
        $this->upsertRecord('oauthConsents', 'id', [
            'id' => $consent->id,
            'account_id' => $consent->accountId,
            'client_id' => $consent->clientId,
            'scope_fingerprint' => $consent->scopeFingerprint,
            'scopes' => DBLayerJson::encodeList($consent->scopes),
            'audiences' => DBLayerJson::encodeList($consent->audiences),
            'granted_at' => $consent->grantedAt,
            'revoked_at' => $consent->revokedAt,
            'metadata' => DBLayerJson::encode($consent->metadata),
        ]);
    }

    /** @param array<string, mixed> $row */
    private function mapConsent(array $row): OAuthConsent
    {
        return new OAuthConsent(
            id: $this->string($row['id'] ?? ''),
            accountId: $this->string($row['account_id'] ?? ''),
            clientId: $this->string($row['client_id'] ?? ''),
            scopeFingerprint: $this->string($row['scope_fingerprint'] ?? ''),
            scopes: DBLayerJson::decodeStringList($row['scopes'] ?? null),
            audiences: DBLayerJson::decodeStringList($row['audiences'] ?? null),
            grantedAt: $this->int($row['granted_at'] ?? 0),
            revokedAt: $this->intOrNull($row['revoked_at'] ?? null),
            metadata: DBLayerJson::decode($row['metadata'] ?? null),
        );
    }
}
