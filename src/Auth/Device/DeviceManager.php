<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Device;

use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Id\AuthIdGeneratorInterface;
use Infocyph\Foundation\Auth\Support\SystemClock;

/**
 * Application-facing registered device lifecycle operations.
 *
 * @api
 */
final readonly class DeviceManager
{
    public function __construct(
        private DeviceStoreInterface $devices,
        private AuthIdGeneratorInterface $ids,
        private ClockInterface $clock = new SystemClock(),
    ) {}

    /** A fresh ownership/revocation check; no account-wide enumeration. */
    public function isTrustedForAccount(string $accountId, string $deviceId): bool
    {
        $device = $this->devices->find($deviceId);

        return $device !== null && $device->accountId === $accountId
            && $device->trusted && !$device->isRevoked();
    }

    /**
     * @return list<DeviceRecord>
     */
    public function listForAccount(string $accountId): array
    {
        return $this->devices->findForAccount($accountId);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function register(string $accountId, ?string $label, ?string $fingerprint, array $metadata = []): DeviceResult
    {
        $device = new DeviceRecord(
            id: $this->ids->deviceId(),
            accountId: $accountId,
            label: $label,
            fingerprint: $fingerprint,
            trusted: false,
            createdAt: $this->clock->now(),
            metadata: $metadata,
        );

        $this->devices->create($device);

        return new DeviceResult(DeviceStatus::REGISTERED, device: $device, code: 'device_registered', context: $metadata);
    }

    public function revoke(string $deviceId): DeviceResult
    {
        $device = $this->devices->find($deviceId);

        if ($device === null) {
            return new DeviceResult(DeviceStatus::NOT_FOUND, code: 'device_not_found');
        }

        $this->devices->revoke($deviceId);

        $device = $this->devices->find($deviceId);
        if ($device === null) {
            return new DeviceResult(DeviceStatus::NOT_FOUND, code: 'device_not_found');
        }

        return $device->isRevoked()
            ? new DeviceResult(DeviceStatus::REVOKED, device: $device, code: 'device_revoked')
            : new DeviceResult(DeviceStatus::REJECTED, device: $device, code: 'device_revocation_not_applied');
    }

    public function touch(string $deviceId, ?int $seenAt = null): DeviceResult
    {
        $device = $this->devices->find($deviceId);

        if ($device === null) {
            return new DeviceResult(DeviceStatus::NOT_FOUND, code: 'device_not_found');
        }

        if ($device->isRevoked()) {
            return new DeviceResult(DeviceStatus::REJECTED, device: $device, code: 'device_revoked');
        }

        $seenAt ??= $this->clock->now();
        $this->devices->touch($deviceId, $seenAt);
        $device = $this->devices->find($deviceId);
        if ($device === null) {
            return new DeviceResult(DeviceStatus::NOT_FOUND, code: 'device_not_found');
        }
        if ($device->isRevoked()) {
            return new DeviceResult(DeviceStatus::REJECTED, device: $device, code: 'device_revoked');
        }

        return $device->lastSeenAt !== null && $device->lastSeenAt >= $seenAt
            ? new DeviceResult(DeviceStatus::TOUCHED, device: $device, code: 'device_touched')
            : new DeviceResult(DeviceStatus::REJECTED, device: $device, code: 'device_touch_not_applied');
    }

    public function trust(string $deviceId): DeviceResult
    {
        $device = $this->devices->find($deviceId);

        if ($device === null) {
            return new DeviceResult(DeviceStatus::NOT_FOUND, code: 'device_not_found');
        }

        if ($device->isRevoked()) {
            return new DeviceResult(DeviceStatus::REJECTED, device: $device, code: 'device_revoked');
        }

        $this->devices->markTrusted($deviceId, true);

        $device = $this->devices->find($deviceId);
        if ($device === null) {
            return new DeviceResult(DeviceStatus::NOT_FOUND, code: 'device_not_found');
        }
        if ($device->isRevoked()) {
            return new DeviceResult(DeviceStatus::REJECTED, device: $device, code: 'device_revoked');
        }

        return $device->trusted
            ? new DeviceResult(DeviceStatus::TRUSTED, device: $device, code: 'device_trusted')
            : new DeviceResult(DeviceStatus::REJECTED, device: $device, code: 'device_trust_not_applied');
    }
}
