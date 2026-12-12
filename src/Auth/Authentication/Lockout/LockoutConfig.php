<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Authentication\Lockout;

use Infocyph\Foundation\Auth\Contract\Storage\LockoutReason;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Support\ValueNormalizer;

final readonly class LockoutConfig
{
    /** @throws \InvalidArgumentException */
    public function __construct(
        public int $maxLoginFailures = 5,
        public int $maxMfaFailures = 5,
        public int $maxPasskeyFailures = 5,
        public int $windowSeconds = 900,
        public int $lockSeconds = 900,
    ) {
        if (min($maxLoginFailures, $maxMfaFailures, $maxPasskeyFailures, $windowSeconds, $lockSeconds) < 1) {
            throw new \InvalidArgumentException('Authentication lockout thresholds and durations must be positive.');
        }
    }

    /**
     * @return list<int>
     * @throws \InvalidArgumentException
     */
    public static function configuredArguments(ConfigRepository $config): array
    {
        $arguments = [];
        foreach ([
            'max_login_failures' => 5,
            'max_mfa_failures' => 5,
            'max_passkey_failures' => 5,
            'window_seconds' => 900,
            'lock_seconds' => 900,
        ] as $name => $default) {
            $key = 'auth.lockout.' . $name;
            $value = ValueNormalizer::unsignedInt($config->get($key, $default));
            if ($value === null || $value < 1) {
                throw new \InvalidArgumentException($key . ' must be a positive integer.');
            }
            $arguments[] = $value;
        }

        return $arguments;
    }

    /**
     * @return array{string, int}
     * @throws \InvalidArgumentException
     */
    public function failurePolicy(LockoutReason $reason): array
    {
        return match ($reason) {
            LockoutReason::TOO_MANY_LOGIN_ATTEMPTS => ['login', $this->maxLoginFailures],
            LockoutReason::TOO_MANY_MFA_FAILURES => ['mfa', $this->maxMfaFailures],
            LockoutReason::TOO_MANY_PASSKEY_FAILURES => ['passkey', $this->maxPasskeyFailures],
            default => throw new \InvalidArgumentException('Invalid automatic lockout reason.'),
        };
    }
}
