<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Contract\Security\PasswordHasherInterface;
use Infocyph\Foundation\Auth\Contract\Security\PasswordVerificationResult;
use Infocyph\Foundation\Auth\Contract\Security\PasswordVerifierInterface;

final class NativePasswordHasher implements PasswordHasherInterface, PasswordVerifierInterface
{
    private const int COST = 12;

    /** @throws \InvalidArgumentException */
    #[\Override]
    public function hash(#[\SensitiveParameter] string $plainPassword, array $context = []): string
    {
        unset($context);

        if (!$this->supportsBcrypt($plainPassword)) {
            throw new \InvalidArgumentException('Bcrypt passwords cannot exceed 72 bytes or contain NUL bytes.');
        }

        return password_hash($plainPassword, PASSWORD_BCRYPT, ['cost' => self::COST]);
    }

    /** @throws \InvalidArgumentException */
    #[\Override]
    public function verify(#[\SensitiveParameter] string $plainPassword, #[\SensitiveParameter] string $storedHash): PasswordVerificationResult
    {
        $supported = $this->supportsBcrypt($plainPassword);
        if (str_starts_with($storedHash, '$2') && !$supported) {
            return new PasswordVerificationResult(false);
        }

        $verified = password_verify($plainPassword, $storedHash);
        if (!$verified) {
            return new PasswordVerificationResult(false);
        }

        // Do not downgrade a verified non-bcrypt password into a representation
        // that cannot preserve all of its bytes.
        $needsRehash = $supported && password_needs_rehash($storedHash, PASSWORD_BCRYPT, ['cost' => self::COST]);

        return new PasswordVerificationResult(
            verified: true,
            needsRehash: $needsRehash,
            rehash: $needsRehash ? $this->hash($plainPassword) : null,
        );
    }

    private function supportsBcrypt(#[\SensitiveParameter] string $password): bool
    {
        return strlen($password) <= 72 && !str_contains($password, "\0");
    }
}
