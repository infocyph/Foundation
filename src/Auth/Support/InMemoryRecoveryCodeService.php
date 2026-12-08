<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Mfa\RecoveryCodeServiceInterface;
use Infocyph\Foundation\Auth\Mfa\RecoveryCodeVerificationResult;

final class InMemoryRecoveryCodeService implements RecoveryCodeServiceInterface
{
    /**
     * @var array<string, array<string, true>>
     */
    private array $codes = [];

    private ?string $key = null;

    /** @throws \InvalidArgumentException */
    #[\Override]
    public function generate(string $accountId, int $count = 0): array
    {
        $count = $count > 0 ? $count : 10;
        if ($count > 100) {
            throw new \InvalidArgumentException('Recovery code count must not exceed 100.');
        }

        $plain = [];
        $key = $this->key ??= random_bytes(32);
        $digests = [];

        for ($i = 0; $i < $count; $i++) {
            do {
                $code = strtoupper(substr(bin2hex(random_bytes(6)), 0, 10));
                $digest = hash_hmac('sha3-256', $code, $key);
            } while (isset($digests[$digest]));

            $plain[] = $code;
            $digests[$digest] = true;
        }

        $this->codes[$accountId] = $digests;

        return $plain;
    }

    #[\Override]
    public function verify(string $accountId, #[\SensitiveParameter] string $code): RecoveryCodeVerificationResult
    {
        if ($this->key === null || strlen($code) !== 10) {
            return new RecoveryCodeVerificationResult(false, 'recovery_code_invalid');
        }

        $digest = hash_hmac('sha3-256', $code, $this->key);
        if (!isset($this->codes[$accountId][$digest])) {
            return new RecoveryCodeVerificationResult(false, 'recovery_code_invalid');
        }

        unset($this->codes[$accountId][$digest]);
        if ($this->codes[$accountId] === []) {
            unset($this->codes[$accountId]);
        }

        return new RecoveryCodeVerificationResult(true);
    }
}
