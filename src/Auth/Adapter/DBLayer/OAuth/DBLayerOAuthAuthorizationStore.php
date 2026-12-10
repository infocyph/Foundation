<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth;

use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerJson;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerStore;
use Infocyph\Foundation\Auth\OAuth\Authorization\OAuthAuthorization;
use Infocyph\Foundation\Auth\OAuth\Contract\OAuthAuthorizationStoreInterface;

final readonly class DBLayerOAuthAuthorizationStore extends DBLayerStore implements OAuthAuthorizationStoreInterface
{
    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function find(string $authorizationId): ?OAuthAuthorization
    {
        return $this->firstMapped(
            sprintf('SELECT * FROM %s WHERE id = ?', $this->table('oauthAuthorizations')),
            $this->mapAuthorization(...),
            [$authorizationId],
        );
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function recent(int $limit = 100, ?string $clientId = null): array
    {
        if ($limit < 1 || $limit > 500) {
            throw new \InvalidArgumentException('OAuth authorization list limit must be between 1 and 500.');
        }
        $query = $this->query('oauthAuthorizations');
        if (is_string($clientId) && $clientId !== '') {
            $query->where('client_id', '=', $clientId);
        }

        return array_map(
            $this->mapAuthorization(...),
            $query->orderBy('created_at', 'desc')->orderBy('id', 'asc')->limit($limit)->get(),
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
    public function revoke(string $authorizationId, int $revokedAt): bool
    {
        return $this->connection()->execute(
            sprintf(
                'UPDATE %s SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL',
                $this->table('oauthAuthorizations'),
            ),
            [$revokedAt, $authorizationId],
        )->rowCount() === 1;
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
    public function save(OAuthAuthorization $authorization): void
    {
        $this->upsertRecord('oauthAuthorizations', 'id', [
            'id' => $authorization->id,
            'client_id' => $authorization->clientId,
            'account_id' => $authorization->accountId,
            'scopes' => DBLayerJson::encodeList($authorization->scopes),
            'audiences' => DBLayerJson::encodeList($authorization->audiences),
            'created_at' => $authorization->createdAt,
            'expires_at' => $authorization->expiresAt,
            'revoked_at' => $authorization->revokedAt,
            'metadata' => DBLayerJson::encode($authorization->metadata),
        ]);
    }

    /** @param array<string, mixed> $row */
    private function mapAuthorization(array $row): OAuthAuthorization
    {
        return new OAuthAuthorization(
            id: $this->string($row['id'] ?? ''),
            clientId: $this->string($row['client_id'] ?? ''),
            accountId: $this->stringOrNull($row['account_id'] ?? null),
            scopes: DBLayerJson::decodeStringList($row['scopes'] ?? null),
            audiences: DBLayerJson::decodeStringList($row['audiences'] ?? null),
            createdAt: $this->int($row['created_at'] ?? 0),
            expiresAt: $this->intOrNull($row['expires_at'] ?? null),
            revokedAt: $this->intOrNull($row['revoked_at'] ?? null),
            metadata: DBLayerJson::decode($row['metadata'] ?? null),
        );
    }
}
