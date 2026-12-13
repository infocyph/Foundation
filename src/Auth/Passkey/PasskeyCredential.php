<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Passkey;

final readonly class PasskeyCredential
{
    /**
     * @param list<string> $transports
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $id,
        public string $accountId,
        public string $credentialId,
        #[\SensitiveParameter]
        public ?string $credentialRecordJson,
        public string $publicKey,
        public int $signCount,
        public array $transports,
        public int $createdAt,
        public ?int $lastUsedAt = null,
        public ?int $revokedAt = null,
        public array $metadata = [],
        public int $revision = 0,
    ) {}

    public function hasValidState(): bool
    {
        return $this->id !== '' && $this->accountId !== '' && $this->credentialId !== ''
            && $this->signCount >= 0 && $this->revision >= 0 && $this->createdAt >= 0
            && ($this->lastUsedAt === null || $this->lastUsedAt >= 0)
            && ($this->revokedAt === null || $this->revokedAt >= 0);
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    public function isSuccessorOf(self $expected): bool
    {
        return $this->hasValidState() && !$expected->isRevoked() && $this->matchesIdentity($expected)
            && $expected->revision >= 0 && $expected->revision < PHP_INT_MAX
            && $this->revision === $expected->revision + 1;
    }

    public function matchesIdentity(self $other): bool
    {
        return $this->id === $other->id
            && $this->accountId === $other->accountId
            && $this->credentialId === $other->credentialId
            && $this->publicKey === $other->publicKey
            && $this->createdAt === $other->createdAt;
    }

    /** @throws \OverflowException */
    public function revokedAt(int $timestamp): self
    {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            credentialId: $this->credentialId,
            credentialRecordJson: $this->credentialRecordJson,
            publicKey: $this->publicKey,
            signCount: $this->signCount,
            transports: $this->transports,
            createdAt: $this->createdAt,
            lastUsedAt: $this->lastUsedAt,
            revokedAt: $timestamp,
            metadata: $this->metadata,
            revision: $this->nextRevision(),
        );
    }

    /** @throws \OverflowException */
    public function used(int $signCount, int $timestamp): self
    {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            credentialId: $this->credentialId,
            credentialRecordJson: $this->credentialRecordJson,
            publicKey: $this->publicKey,
            signCount: $signCount,
            transports: $this->transports,
            createdAt: $this->createdAt,
            lastUsedAt: $timestamp,
            revokedAt: $this->revokedAt,
            metadata: $this->metadata,
            revision: $this->nextRevision(),
        );
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    public function withCredentialRecord(
        #[\SensitiveParameter]
        string $credentialRecordJson,
        int $timestamp,
        ?int $signCount = null,
    ): self {
        if ($credentialRecordJson === '') {
            throw new \InvalidArgumentException('Passkey credential record must not be empty.');
        }

        return new self(
            id: $this->id,
            accountId: $this->accountId,
            credentialId: $this->credentialId,
            credentialRecordJson: $credentialRecordJson,
            publicKey: $this->publicKey,
            signCount: $signCount ?? $this->signCount,
            transports: $this->transports,
            createdAt: $this->createdAt,
            lastUsedAt: $timestamp,
            revokedAt: $this->revokedAt,
            metadata: $this->metadata,
            revision: $this->nextRevision(),
        );
    }

    /** @throws \OverflowException */
    private function nextRevision(): int
    {
        if ($this->revision < 0 || $this->revision === PHP_INT_MAX) {
            throw new \OverflowException('Passkey credential revision cannot be advanced.');
        }

        return $this->revision + 1;
    }
}
