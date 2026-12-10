<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Authentication\EmailVerification\EmailVerificationRequest;
use Infocyph\Foundation\Auth\Contract\Storage\EmailVerificationStoreInterface;

final class InMemoryEmailVerificationStore extends AbstractInMemoryConsumableStore implements EmailVerificationStoreInterface
{
    #[\Override]
    public function find(string $requestId): ?EmailVerificationRequest
    {
        $request = $this->findStored($requestId);

        if (!$request instanceof EmailVerificationRequest) {
            return null;
        }

        return $request;
    }

    /** @throws \LogicException */
    #[\Override]
    public function save(EmailVerificationRequest $request): void
    {
        $this->saveStored($request);
    }
}
