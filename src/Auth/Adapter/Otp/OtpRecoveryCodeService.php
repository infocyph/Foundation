<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\Otp;

use Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration as CacheRunwire;
use Infocyph\Foundation\Auth\Mfa\RecoveryCodeServiceInterface;
use Infocyph\Foundation\Auth\Mfa\RecoveryCodeVerificationResult;
use Infocyph\OTP\RecoveryCodes;
use Infocyph\OTP\Support\RunwireState;

final readonly class OtpRecoveryCodeService implements RecoveryCodeServiceInterface
{
    public function __construct(
        private RecoveryCodes $recoveryCodes,
        private int $defaultCount = 10,
        private int $codeLength = 12,
    ) {}

    /**
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    #[\Override]
    public function generate(string $accountId, int $count = 0, int $securityEpoch = 0): array
    {
        RunwireState::checkpoint(CacheRunwire::current());

        $result = $this->recoveryCodes->generate(
            $this->binding($accountId, $securityEpoch),
            $count > 0 ? $count : $this->defaultCount,
            $this->codeLength,
        );

        return $result->plainCodes;
    }

    /**
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    #[\Override]
    public function verify(string $accountId, #[\SensitiveParameter] string $code, int $securityEpoch = 0): RecoveryCodeVerificationResult
    {
        RunwireState::checkpoint(CacheRunwire::current());

        $result = $this->recoveryCodes->consume($this->binding($accountId, $securityEpoch), $code);

        return new RecoveryCodeVerificationResult(
            verified: $result->consumed,
            reason: $result->consumed ? null : 'recovery_code_invalid',
        );
    }

    /** @throws \InvalidArgumentException */
    private function binding(string $accountId, int $securityEpoch): string
    {
        if ($accountId === '' || $securityEpoch < 0) {
            throw new \InvalidArgumentException('Invalid recovery account identity or epoch.');
        }

        return $securityEpoch === 0
            ? 'account:' . $accountId
            : 'account-epoch:' . $securityEpoch . ':' . $accountId;
    }
}
