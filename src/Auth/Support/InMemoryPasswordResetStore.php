<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Authentication\PasswordReset\PasswordResetRequest;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\PasswordResetStoreInterface;

final class InMemoryPasswordResetStore extends AbstractInMemoryConsumableStore implements PasswordResetStoreInterface
{
    /** @throws \Throwable */
    #[\Override]
    public function consumeAtEpoch(PasswordResetRequest $request, int $epoch, #[\SensitiveParameter] string $passwordHash, AccountProviderInterface $accounts): bool
    {
        if (!$accounts instanceof InMemoryAccountStore) {
            throw new \LogicException('Password reset requires the owning in-memory account store.');
        }
        $account = $accounts->findById($request->accountId);
        if ($account === null || $account->id() !== $request->accountId || $epoch < 1
            || $account->securityEpoch() !== $epoch || !$account->status()->allowsPasswordReset()
            || $this->find($request->id)?->matchesEpoch($request, $epoch) !== true
        ) {
            return false;
        }

        return $this->consumeAndApply($request->id, fn() => $accounts->updatePasswordHash($request->accountId, $passwordHash));
    }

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
