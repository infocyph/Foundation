<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Auth\Authorization\Grant\AccessGrant;
use Infocyph\Foundation\Auth\Authorization\Grant\GrantStoreInterface;

final readonly class DBLayerGrantStore extends ClockedDBLayerStore implements GrantStoreInterface
{
    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function create(AccessGrant $grant): void
    {
        $this->insertRecord('grants', [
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
            $row = $this->mutationQuery($query->cloneBuilder()->addSelectAs('id', 'id'))->first();
            if ($row !== null && ($row['id'] ?? null) === $grantId) {
                $query->update(['revoked_at' => $this->now()]);
            }
        }, 3);
    }

    /**
     * @param array<string, mixed> $row
     * @throws \RuntimeException
     */
    private function mapGrant(array $row): AccessGrant
    {
        $resourceType = $row['resource_type'] ?? null;
        $resourceId = $row['resource_id'] ?? null;
        if (($resourceType !== null && !is_string($resourceType))
            || ($resourceId !== null && !is_string($resourceId))
            || !$this->validUnsignedFields($row, [], ['expires_at', 'revoked_at'])) {
            throw new \RuntimeException('Stored grant resource or timeline is malformed.');
        }

        return new AccessGrant(
            id: $this->string($row['id'] ?? ''),
            principalId: $this->string($row['principal_id'] ?? ''),
            permission: $this->string($row['permission'] ?? ''),
            resourceType: $resourceType,
            resourceId: $resourceId,
            expiresAt: $this->intOrNull($row['expires_at'] ?? null),
            revokedAt: $this->intOrNull($row['revoked_at'] ?? null),
            metadata: DBLayerJson::decode($row['metadata'] ?? null),
        );
    }
}
