<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Mfa\RecoveryCodeServiceInterface;
use Infocyph\Foundation\Auth\Mfa\RecoveryCodeVerificationResult;

final class InMemoryRecoveryCodeService implements RecoveryCodeServiceInterface
{
    /**
     * @var array<string, array{epoch:int,digests:array<string,true>}>
     */
    private array $codes = [];

    private ?string $key = null;

    /** @throws \InvalidArgumentException|\RuntimeException */
    #[\Override]
    public function generate(string $accountId, int $count = 0, int $securityEpoch = 0): array
    {
        if ($accountId === '' || $securityEpoch < 0) {
            throw new \InvalidArgumentException('Invalid recovery account identity or epoch.');
        }
        $count = $count > 0 ? $count : 10;
        if ($count > 100) {
            throw new \InvalidArgumentException('Recovery code count must not exceed 100.');
        }

        if (($this->codes[$accountId]['epoch'] ?? 0) > $securityEpoch) {
            throw new \RuntimeException('Cannot replace recovery codes from an older account epoch.');
        }

        $plain = [];
        $key = $this->key ??= random_bytes(32);
        $digests = [];

        for ($i = 0; $i < $count; $i++) {
            do {
                $code = strtoupper(substr(bin2hex(random_bytes(6)), 0, 10));
                $digest = hash_hmac('sha3-256', $securityEpoch . "\0" . $code, $key);
            } while (isset($digests[$digest]));

            $plain[] = $code;
            $digests[$digest] = true;
        }

        $this->codes[$accountId] = ['epoch' => $securityEpoch, 'digests' => $digests];

        return $plain;
    }

    #[\Override]
    public function verify(string $accountId, #[\SensitiveParameter] string $code, int $securityEpoch = 0): RecoveryCodeVerificationResult
    {
        if ($this->key === null || $accountId === '' || $securityEpoch < 0 || strlen($code) !== 10) {
            return new RecoveryCodeVerificationResult(false, 'recovery_code_invalid');
        }

        $digest = hash_hmac('sha3-256', $securityEpoch . "\0" . $code, $this->key);
        if (!isset($this->codes[$accountId]['digests'][$digest])) {
            return new RecoveryCodeVerificationResult(false, 'recovery_code_invalid');
        }

        unset($this->codes[$accountId]['digests'][$digest]);

        return new RecoveryCodeVerificationResult(true);
    }
}
