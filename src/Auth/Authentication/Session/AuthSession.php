<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Authentication\Session;

use Infocyph\Foundation\Auth\Account\AccountInterface;
use Infocyph\Foundation\Auth\Account\AccountStatus;

final readonly class AuthSession
{
    /**
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        #[\SensitiveParameter]
        public string $id,
        public string $accountId,
        public ?string $deviceId,
        public int $createdAt,
        public int $lastSeenAt,
        public int $expiresAt,
        public ?int $recentAuthAt = null,
        public array $metadata = [],
        public int $securityEpoch = 0,
    ) {}

    public function canRotateTo(self $replacement, int $now): bool
    {
        return $replacement->id !== $this->id
            && $replacement->accountId === $this->accountId
            && $this->securityEpoch > 0
            && $replacement->securityEpoch === $this->securityEpoch
            && $replacement->deviceId === $this->deviceId
            && $replacement->recentAuthAt === $this->recentAuthAt
            && $replacement->metadata === $this->metadata
            && !$this->isExpiredAt($now)
            && !$replacement->isExpiredAt($now);
    }

    public function isExpiredAt(?int $timestamp = null): bool
    {
        return $this->expiresAt <= ($timestamp ?? time());
    }

    public function matchesAccount(AccountInterface $account): bool
    {
        return $this->accountId === $account->id()
            && $this->securityEpoch > 0
            && $this->securityEpoch === $account->securityEpoch()
            && $account->status() === AccountStatus::ACTIVE;
    }

    public function matchesCredential(self $expected): bool
    {
        return $this->id === $expected->id
            && $this->accountId === $expected->accountId
            && $this->securityEpoch === $expected->securityEpoch
            && $this->deviceId === $expected->deviceId
            && $this->createdAt === $expected->createdAt
            && $this->expiresAt === $expected->expiresAt
            && $this->recentAuthAt === $expected->recentAuthAt
            && $this->metadata === $expected->metadata;
    }

    public function seenAt(int $timestamp): self
    {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            deviceId: $this->deviceId,
            createdAt: $this->createdAt,
            lastSeenAt: $timestamp,
            expiresAt: $this->expiresAt,
            recentAuthAt: $this->recentAuthAt,
            metadata: $this->metadata,
            securityEpoch: $this->securityEpoch,
        );
    }
}
