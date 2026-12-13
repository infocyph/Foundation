<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Account;

use Infocyph\Foundation\Support\ValueNormalizer;

/** @api */
final readonly class Account implements AccountInterface
{
    /**
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        private string $id,
        private string $identifier,
        private AccountStatus $status = AccountStatus::ACTIVE,
        #[\SensitiveParameter]
        private ?string $passwordHash = null,
        private array $metadata = [],
        private int $securityEpoch = 1,
    ) {}

    /** @param array<string,mixed> $metadata */
    public static function emailDestination(string $identifier, array $metadata): ?string
    {
        if (filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false) {
            return $identifier;
        }

        $email = ValueNormalizer::nullableString($metadata['email'] ?? null);

        return $email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }

    /** @throws \OverflowException */
    public static function nextSecurityEpoch(int $epoch): int
    {
        if ($epoch < 1 || $epoch === PHP_INT_MAX) {
            throw new \OverflowException('Account security epoch cannot be advanced.');
        }

        return $epoch + 1;
    }

    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    public static function withoutEmailVerification(array $metadata): array
    {
        unset($metadata['verified_at'], $metadata['email_verified']);

        return $metadata;
    }

    #[\Override]
    public function id(): string
    {
        return $this->id;
    }

    #[\Override]
    public function identifier(): string
    {
        return $this->identifier;
    }

    #[\Override]
    public function metadata(): array
    {
        return $this->metadata;
    }

    #[\Override]
    public function passwordHash(): ?string
    {
        return $this->passwordHash;
    }

    #[\Override]
    public function securityEpoch(): int
    {
        return $this->securityEpoch;
    }

    #[\Override]
    public function status(): AccountStatus
    {
        return $this->status;
    }

    /**
     * @param array<string, mixed> $metadata
     * @throws \OverflowException
     */
    public function withMetadata(array $metadata): self
    {
        $changed = self::emailDestination($this->identifier, $this->metadata) !== self::emailDestination($this->identifier, $metadata);

        return new self(
            id: $this->id,
            identifier: $this->identifier,
            status: $this->status,
            passwordHash: $this->passwordHash,
            metadata: $changed ? self::withoutEmailVerification($metadata) : $metadata,
            securityEpoch: $changed ? self::nextSecurityEpoch($this->securityEpoch) : $this->securityEpoch,
        );
    }

    /** @throws \OverflowException */
    public function withPasswordHash(#[\SensitiveParameter] string $passwordHash, bool $invalidate = true): self
    {
        return new self(
            id: $this->id,
            identifier: $this->identifier,
            status: $this->status,
            passwordHash: $passwordHash,
            metadata: $this->metadata,
            securityEpoch: $invalidate ? self::nextSecurityEpoch($this->securityEpoch) : $this->securityEpoch,
        );
    }

    /** @throws \OverflowException */
    public function withStatus(AccountStatus $status): self
    {
        return new self(
            id: $this->id,
            identifier: $this->identifier,
            status: $status,
            passwordHash: $this->passwordHash,
            metadata: $this->metadata,
            securityEpoch: $status === $this->status ? $this->securityEpoch : self::nextSecurityEpoch($this->securityEpoch),
        );
    }
}
