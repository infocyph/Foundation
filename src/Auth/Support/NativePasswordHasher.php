<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Contract\Security\PasswordHasherInterface;
use Infocyph\Foundation\Auth\Contract\Security\PasswordVerificationResult;
use Infocyph\Foundation\Auth\Contract\Security\PasswordVerifierInterface;

final class NativePasswordHasher implements PasswordHasherInterface, PasswordVerifierInterface
{
    #[\Override]
    public function hash(#[\SensitiveParameter] string $plainPassword, array $context = []): string
    {
        unset($context);

        return password_hash($plainPassword, PASSWORD_DEFAULT);
    }

    #[\Override]
    public function verify(#[\SensitiveParameter] string $plainPassword, string $storedHash): PasswordVerificationResult
    {
        $verified = password_verify($plainPassword, $storedHash);
        if (!$verified) {
            return new PasswordVerificationResult(false);
        }

        $needsRehash = password_needs_rehash($storedHash, PASSWORD_DEFAULT);

        return new PasswordVerificationResult(
            verified: true,
            needsRehash: $needsRehash,
            rehash: $needsRehash ? $this->hash($plainPassword) : null,
        );
    }
}
