<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Auth\Device\DeviceRecord;
use Infocyph\Foundation\Auth\Device\DeviceStoreInterface;

final readonly class DBLayerDeviceStore extends ClockedDBLayerStore implements DeviceStoreInterface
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
    public function create(DeviceRecord $device): void
    {
        $this->insertRecord('devices', [
            'id' => $device->id,
            'account_id' => $device->accountId,
            'label' => $device->label,
            'fingerprint' => $device->fingerprint,
            'trusted' => $device->trusted ? 1 : 0,
            'created_at' => $device->createdAt,
            'last_seen_at' => $device->lastSeenAt,
            'revoked_at' => $device->revokedAt,
            'metadata' => DBLayerJson::encode($device->metadata),
        ]);
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[\Override]
    public function find(string $deviceId): ?DeviceRecord
    {
        $row = $this->query('devices')->where('id', '=', $deviceId)->first();

        return $row !== null && ($row['id'] ?? null) === $deviceId ? $this->mapDevice($row) : null;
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
        $devices = [];
        foreach ($this->query('devices')->where('account_id', '=', $accountId)->get() as $row) {
            if (($row['account_id'] ?? null) === $accountId) {
                $devices[] = $this->mapDevice($row);
            }
        }

        return $devices;
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function markTrusted(string $deviceId, bool $trusted): void
    {
        $this->updateActive($deviceId, ['trusted' => $trusted ? 1 : 0]);
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function revoke(string $deviceId): void
    {
        $this->updateActive($deviceId, ['trusted' => 0, 'revoked_at' => $this->now()]);
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function touch(string $deviceId, int $lastSeenAt): void
    {
        $this->updateActive($deviceId, ['last_seen_at' => $lastSeenAt], $lastSeenAt);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapDevice(array $row): DeviceRecord
    {
        return new DeviceRecord(
            id: $this->string($row['id'] ?? ''),
            accountId: $this->string($row['account_id'] ?? ''),
            label: $this->stringOrNull($row['label'] ?? null),
            fingerprint: $this->stringOrNull($row['fingerprint'] ?? null),
            trusted: $this->truthy($row['trusted'] ?? false),
            createdAt: $this->int($row['created_at'] ?? 0),
            lastSeenAt: $this->intOrNull($row['last_seen_at'] ?? null),
            revokedAt: $this->intOrNull($row['revoked_at'] ?? null),
            metadata: DBLayerJson::decode($row['metadata'] ?? null),
        );
    }

    /**
     * @param array<string, int> $values
     * @throws \Throwable
     */
    private function updateActive(string $deviceId, array $values, ?int $seenAt = null): void
    {
        $this->connection()->transaction(function (Connection $connection) use ($deviceId, $values, $seenAt): void {
            $query = $connection->table($this->table('devices'))->where('id', '=', $deviceId)->whereNull('revoked_at');
            $row = $this->mutationQuery($query->cloneBuilder())->first();
            if ($row === null || ($row['id'] ?? null) !== $deviceId) {
                return;
            }

            $lastSeen = $this->intOrNull($row['last_seen_at'] ?? null);
            if ($seenAt !== null && $lastSeen !== null && $seenAt <= $lastSeen) {
                return;
            }

            $query->update($values);
        }, 3);
    }
}
