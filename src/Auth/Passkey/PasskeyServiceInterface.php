<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Passkey;

use Infocyph\Foundation\Auth\Account\AccountInterface;

interface PasskeyServiceInterface
{
    public function finishAuthentication(PasskeyAuthenticationResult $result): PasskeyVerificationResult;

    public function finishRegistration(PasskeyRegistrationResult $result, AccountInterface $account): PasskeyCredential;

    public function startAuthentication(?string $accountId = null): PasskeyChallenge;

    public function startRegistration(AccountInterface $account): PasskeyChallenge;
}
