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

    public static function hasVerifiedEmail(AccountInterface $account): bool
    {
        $metadata = $account->metadata();
        $email = self::emailDestination($account->identifier(), $metadata);
        $verifiedAt = $metadata['verified_at'] ?? null;

        return $email !== null && ($metadata['verified_email'] ?? null) === $email
            && is_int($verifiedAt) && $verifiedAt > 0;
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
     * @param array<string, mixed> $current
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    public static function preserveEmailVerification(array $current, array $metadata): array
    {
        return self::withoutEmailVerification($metadata) + array_intersect_key($current, array_fill_keys(['verified_at', 'verified_email', 'email_verified'], true));
    }

    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    public static function withoutEmailVerification(array $metadata): array
    {
        unset($metadata['verified_at'], $metadata['verified_email'], $metadata['email_verified']);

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

    /** @throws \OverflowException */
    public function withEmailVerification(int $verifiedAt): self
    {
        $metadata = self::withoutEmailVerification($this->metadata);
        $email = self::emailDestination($this->identifier, $metadata);
        if ($email !== null && $verifiedAt > 0) {
            $metadata['verified_email'] = $email;
            $metadata['verified_at'] = $verifiedAt;
        }

        return new self(
            id: $this->id,
            identifier: $this->identifier,
            status: $this->status === AccountStatus::PENDING_VERIFICATION ? AccountStatus::ACTIVE : $this->status,
            passwordHash: $this->passwordHash,
            metadata: $metadata,
            securityEpoch: $this->status === AccountStatus::PENDING_VERIFICATION ? self::nextSecurityEpoch($this->securityEpoch) : $this->securityEpoch,
        );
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
            metadata: $changed ? self::withoutEmailVerification($metadata) : self::preserveEmailVerification($this->metadata, $metadata),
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
