<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Authentication\PasswordReset;

use Infocyph\Foundation\Auth\Support\AbstractConsumableRequest;

final readonly class PasswordResetRequest extends AbstractConsumableRequest
{
    public function matchesEpoch(self $expected, int $epoch): bool
    {
        return $epoch > 0 && $this->id === $expected->id && $this->accountId === $expected->accountId
            && $this->requestedAt === $expected->requestedAt && $this->expiresAt === $expected->expiresAt
            && !$this->isConsumed() && ($this->context['security_epoch'] ?? null) === $epoch
            && ($expected->context['security_epoch'] ?? null) === $epoch;
    }

    #[\Override]
    public function withConsumedAt(int $consumedAt): self
    {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            requestedAt: $this->requestedAt,
            expiresAt: $this->expiresAt,
            consumedAt: $consumedAt,
            context: $this->context,
        );
    }
}
