<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Account\Account;
use Infocyph\Foundation\Auth\Authentication\EmailVerification\EmailDestinationChanged;
use Infocyph\Foundation\Auth\Authentication\EmailVerification\EmailVerificationRequest;
use Infocyph\Foundation\Auth\Contract\Storage\AccountStoreInterface;
use Infocyph\Foundation\Auth\Contract\Storage\EmailVerificationStoreInterface;

final class InMemoryEmailVerificationStore extends AbstractInMemoryConsumableStore implements EmailVerificationStoreInterface
{
    /** @throws \Throwable */
    #[\Override]
    public function consumeAtEpoch(EmailVerificationRequest $request, int $epoch, int $verifiedAt, AccountStoreInterface $accounts): bool
    {
        if (!$accounts instanceof InMemoryAccountStore) {
            throw new \LogicException('Email verification requires the owning in-memory account store.');
        }
        $account = $accounts->findById($request->accountId);
        if ($account === null || $account->id() !== $request->accountId || $epoch < 1
            || $account->securityEpoch() !== $epoch || $this->find($request->id)?->matchesEpoch($request, $epoch) !== true
        ) {
            return false;
        }
        $destination = Account::emailDestination($account->identifier(), $account->metadata());
        if ($destination === null || strcasecmp($destination, $request->email) !== 0) {
            return false;
        }

        return $this->consumeAndApply($request->id, static function () use ($request, $verifiedAt, $accounts): void {
            if (!$accounts->markVerifiedForEmail($request->accountId, $request->email, $verifiedAt)) {
                throw new EmailDestinationChanged('Verification destination changed before account mutation.');
            }
        });
    }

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
