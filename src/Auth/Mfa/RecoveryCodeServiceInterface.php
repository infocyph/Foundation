<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Mfa;

interface RecoveryCodeServiceInterface
{
    /**
     * A non-positive count selects the configured/provider default.
     * Epoch zero is an unbound low-level generation, never accepted by MfaManager.
     *
     * @return list<string>
     */
    public function generate(string $accountId, int $count = 0, int $securityEpoch = 0): array;

    public function verify(string $accountId, #[\SensitiveParameter] string $code, int $securityEpoch = 0): RecoveryCodeVerificationResult;
}
