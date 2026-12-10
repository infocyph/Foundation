<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Authentication\PasswordReset\PasswordResetRequest;
use Infocyph\Foundation\Auth\Contract\Storage\PasswordResetStoreInterface;

final class InMemoryPasswordResetStore extends AbstractInMemoryConsumableStore implements PasswordResetStoreInterface
{
    #[\Override]
    public function find(string $requestId): ?PasswordResetRequest
    {
        $request = $this->findStored($requestId);

        return $request instanceof PasswordResetRequest ? $request : null;
    }

    /** @throws \LogicException */
    #[\Override]
    public function save(PasswordResetRequest $request): void
    {
        $this->saveStored($request);
    }

    #[\Override]
    public function wasConsumed(string $requestId): bool
    {
        return $this->find($requestId)?->isConsumed() ?? false;
    }
}
