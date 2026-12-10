<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Auth\Authorization\Grant\AccessGrant;
use Infocyph\Foundation\Auth\Authorization\Grant\GrantStoreInterface;

final readonly class DBLayerGrantStore extends ClockedDBLayerStore implements GrantStoreInterface
{
    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function grantsForPrincipal(string $principalId): array
    {
        $grants = [];
        foreach ($this->query('grants')->where('principal_id', '=', $principalId)->get() as $row) {
            if (($row['principal_id'] ?? null) === $principalId) {
                $grants[] = $this->mapGrant($row);
            }
        }

        return $grants;
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function revoke(string $grantId): void
    {
        $this->connection()->transaction(function (Connection $connection) use ($grantId): void {
            $query = $connection->table($this->table('grants'))->where('id', '=', $grantId)->whereNull('revoked_at');
            $row = $query->cloneBuilder()->addSelectAs('id', 'id')->lockForUpdate()->first();
            if ($row !== null && ($row['id'] ?? null) === $grantId) {
                $query->update(['revoked_at' => $this->now()]);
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
    public function save(AccessGrant $grant): void
    {
        $this->upsertRecord('grants', 'id', [
            'id' => $grant->id,
            'principal_id' => $grant->principalId,
            'permission' => $grant->permission,
            'resource_type' => $grant->resourceType,
            'resource_id' => $grant->resourceId,
            'expires_at' => $grant->expiresAt,
            'revoked_at' => $grant->revokedAt,
            'metadata' => DBLayerJson::encode($grant->metadata),
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapGrant(array $row): AccessGrant
    {
        return new AccessGrant(
            id: $this->string($row['id'] ?? ''),
            principalId: $this->string($row['principal_id'] ?? ''),
            permission: $this->string($row['permission'] ?? ''),
            resourceType: $this->stringOrNull($row['resource_type'] ?? null),
            resourceId: $this->stringOrNull($row['resource_id'] ?? null),
            expiresAt: $this->intOrNull($row['expires_at'] ?? null),
            revokedAt: $this->intOrNull($row['revoked_at'] ?? null),
            metadata: DBLayerJson::decode($row['metadata'] ?? null),
        );
    }
}
