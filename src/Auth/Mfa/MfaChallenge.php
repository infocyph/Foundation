<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Mfa;

use Infocyph\Foundation\Support\ValueNormalizer;

final readonly class MfaChallenge
{
    /**
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $id,
        public string $accountId,
        public ?string $factorId,
        public string $purpose,
        public int $issuedAt,
        public int $expiresAt,
        public array $metadata = [],
        public int $securityEpoch = 0,
        public ?string $sessionBinding = null,
    ) {}

    /** @param array<string, mixed> $payload */
    public static function fromArray(array $payload): ?self
    {
        $id = $payload['id'] ?? null;
        $accountId = $payload['account_id'] ?? null;
        $purpose = $payload['purpose'] ?? null;
        $issuedAt = ValueNormalizer::nullableInt($payload['issued_at'] ?? null);
        $expiresAt = ValueNormalizer::nullableInt($payload['expires_at'] ?? null);
        $securityEpoch = ValueNormalizer::nullableInt($payload['security_epoch'] ?? null);
        $sessionBinding = $payload['session_binding'] ?? null;
        if ($sessionBinding !== null && !is_string($sessionBinding)) {
            return null;
        }
        if (
            !is_string($id)
            || !is_string($accountId)
            || !is_string($purpose)
            || $issuedAt === null || $issuedAt < 1
            || $expiresAt === null || $expiresAt <= $issuedAt
            || $securityEpoch === null || $securityEpoch < 1
        ) {
            return null;
        }

        return new self(
            id: $id,
            accountId: $accountId,
            factorId: is_string($payload['factor_id'] ?? null) ? $payload['factor_id'] : null,
            purpose: $purpose,
            issuedAt: $issuedAt,
            expiresAt: $expiresAt,
            metadata: ValueNormalizer::associativeArray($payload['metadata'] ?? null),
            securityEpoch: $securityEpoch,
            sessionBinding: $sessionBinding,
        );
    }

    public function isExpiredAt(?int $timestamp = null): bool
    {
        return $this->expiresAt <= ($timestamp ?? time());
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'account_id' => $this->accountId,
            'factor_id' => $this->factorId,
            'purpose' => $this->purpose,
            'issued_at' => $this->issuedAt,
            'expires_at' => $this->expiresAt,
            'metadata' => $this->metadata,
            'security_epoch' => $this->securityEpoch,
            'session_binding' => $this->sessionBinding,
        ];
    }
}
