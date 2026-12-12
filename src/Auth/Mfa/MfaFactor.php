<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Mfa;

final readonly class MfaFactor
{
    /**
     * @param array<string, mixed> $metadata
     * @throws \InvalidArgumentException
     */
    public function __construct(
        public string $id,
        public string $accountId,
        public string $type,
        public string $label,
        public bool $enabled,
        public int $createdAt,
        public array $metadata = [],
        public int $revision = 0,
    ) {
        if ($this->revision < 0) {
            throw new \InvalidArgumentException('MFA factor revision cannot be negative.');
        }
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    public function activated(): self
    {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            type: $this->type,
            label: $this->label,
            enabled: true,
            createdAt: $this->createdAt,
            metadata: $this->metadata,
            revision: $this->nextRevision(),
        );
    }

    public function isSuccessorOf(self $expected): bool
    {
        return $this->matchesIdentity($expected) && $expected->revision < PHP_INT_MAX
            && $this->revision === $expected->revision + 1;
    }

    public function matchesIdentity(self $other): bool
    {
        return $this->id === $other->id && $this->accountId === $other->accountId
            && $this->type === $other->type && $this->createdAt === $other->createdAt;
    }

    public function matchesRevision(self $other): bool
    {
        return $this->matchesIdentity($other) && $this->revision === $other->revision;
    }

    /**
     * @param array<string, mixed> $metadata
     * @throws \InvalidArgumentException
     * @throws \OverflowException
     */
    public function withMetadata(array $metadata): self
    {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            type: $this->type,
            label: $this->label,
            enabled: $this->enabled,
            createdAt: $this->createdAt,
            metadata: $metadata,
            revision: $this->nextRevision(),
        );
    }

    /**
     * @throws \OverflowException
     */
    private function nextRevision(): int
    {
        if ($this->revision === PHP_INT_MAX) {
            throw new \OverflowException('MFA factor revision is exhausted.');
        }

        return $this->revision + 1;
    }
}
