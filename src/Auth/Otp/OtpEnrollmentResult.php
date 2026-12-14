<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Otp;

use Infocyph\Foundation\Auth\Mfa\MfaEnrollmentResult;
use Infocyph\OTP\ValueObjects\EnrollmentPayload;

final readonly class OtpEnrollmentResult
{
    /**
     * @param array<string, mixed> $factorMetadata
     */
    public function __construct(
        public MfaEnrollmentResult $enrollment,
        #[\SensitiveParameter]
        public EnrollmentPayload $payload,
        #[\SensitiveParameter]
        public array $factorMetadata,
    ) {}
}
