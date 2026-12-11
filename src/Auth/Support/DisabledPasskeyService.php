<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Account\AccountInterface;
use Infocyph\Foundation\Auth\Exception\PasskeyException;
use Infocyph\Foundation\Auth\Passkey\PasskeyAuthenticationResult;
use Infocyph\Foundation\Auth\Passkey\PasskeyRegistrationResult;
use Infocyph\Foundation\Auth\Passkey\PasskeyServiceInterface;

final class DisabledPasskeyService implements PasskeyServiceInterface
{
    /**
     * @throws \Infocyph\Foundation\Auth\Exception\PasskeyException
     */
    #[\Override]
    public function finishAuthentication(PasskeyAuthenticationResult $result): never
    {
        unset($result);

        throw new PasskeyException('Passkeys are disabled for this Foundation application.');
    }

    /**
     * @throws \Infocyph\Foundation\Auth\Exception\PasskeyException
     */
    #[\Override]
    public function finishRegistration(PasskeyRegistrationResult $result, AccountInterface $account): never
    {
        unset($result, $account);

        throw new PasskeyException('Passkeys are disabled for this Foundation application.');
    }

    /**
     * @throws \Infocyph\Foundation\Auth\Exception\PasskeyException
     */
    #[\Override]
    public function startAuthentication(?string $accountId = null): never
    {
        unset($accountId);

        throw new PasskeyException('Passkeys are disabled for this Foundation application.');
    }

    /**
     * @throws \Infocyph\Foundation\Auth\Exception\PasskeyException
     */
    #[\Override]
    public function startRegistration(AccountInterface $account): never
    {
        unset($account);

        throw new PasskeyException('Passkeys are disabled for this Foundation application.');
    }
}
