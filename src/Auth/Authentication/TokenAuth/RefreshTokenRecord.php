<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Authentication\TokenAuth;

use Infocyph\Foundation\Auth\Support\AbstractFamilyTokenRecord;

final readonly class RefreshTokenRecord extends AbstractFamilyTokenRecord
{
    /**
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        #[\SensitiveParameter]
        public string $tokenHash,
        public ?string $clientId,
        public ?string $deviceId,
        string $id,
        string $accountId,
        string $familyId,
        int $issuedAt,
        int $expiresAt,
        ?int $rotatedAt = null,
        ?int $revokedAt = null,
        array $metadata = [],
        int $securityEpoch = 0,
    ) {
        parent::__construct($id, $accountId, $familyId, $issuedAt, $expiresAt, $rotatedAt, $revokedAt, $metadata, $securityEpoch);
    }

    public function matchesCredential(self $other): bool
    {
        return $this->id === $other->id
            && $this->accountId === $other->accountId
            && $this->familyId === $other->familyId
            && $this->securityEpoch === $other->securityEpoch
            && $this->clientId === $other->clientId
            && $this->deviceId === $other->deviceId
            && hash_equals($this->tokenHash, $other->tokenHash)
            && $this->issuedAt === $other->issuedAt
            && $this->expiresAt === $other->expiresAt;
    }

    #[\Override]
    protected function recreate(?int $rotatedAt, ?int $revokedAt): static
    {
        return new self(
            tokenHash: $this->tokenHash,
            clientId: $this->clientId,
            deviceId: $this->deviceId,
            id: $this->id,
            accountId: $this->accountId,
            familyId: $this->familyId,
            issuedAt: $this->issuedAt,
            expiresAt: $this->expiresAt,
            rotatedAt: $rotatedAt,
            revokedAt: $revokedAt,
            metadata: $this->metadata,
            securityEpoch: $this->securityEpoch,
        );
    }
}
