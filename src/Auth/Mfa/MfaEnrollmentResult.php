<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Mfa;

use Infocyph\Foundation\Auth\Support\TracksSuccessfulStatus;

final readonly class MfaEnrollmentResult
{
    use TracksSuccessfulStatus;

    /**
     * @param list<string> $recoveryCodes
     * @param array<string, mixed> $context
     */
    public function __construct(
        public MfaStatus $status,
        public ?MfaFactor $factor = null,
        #[\SensitiveParameter]
        public array $recoveryCodes = [],
        public ?string $code = null,
        public array $context = [],
    ) {}

    /** @param list<string> $codes */
    public static function recoveryGeneration(MfaFactor $factor, #[\SensitiveParameter] array $codes, bool $completed): self
    {
        return new self(
            $completed ? MfaStatus::ENROLLMENT_COMPLETED : MfaStatus::RECOVERY_CODES_REGENERATED,
            $factor,
            $codes,
            $completed ? 'mfa_enrollment_completed' : 'mfa_recovery_regenerated',
        );
    }

    /**
     * @return list<\UnitEnum>
     */
    #[\Override]
    protected function successfulStatuses(): array
    {
        return [MfaStatus::ENROLLED, MfaStatus::ACTIVATED, MfaStatus::ENROLLMENT_COMPLETED, MfaStatus::RECOVERY_CODES_REGENERATED, MfaStatus::REMOVED];
    }
}
