<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\Epicrypt;

use Infocyph\Epicrypt\Password\PasswordHasher;
use Infocyph\Foundation\Auth\Contract\Security\PasswordHasherInterface;
use Infocyph\Foundation\Auth\Contract\Security\PasswordVerificationResult;
use Infocyph\Foundation\Auth\Contract\Security\PasswordVerifierInterface;

final readonly class EpicryptPasswordHasher implements PasswordHasherInterface, PasswordVerifierInterface
{
    public function __construct(
        private PasswordHasher $hasher,
    ) {}

    /**
     * @throws \Infocyph\Epicrypt\Exception\Password\PasswordHashException
     */
    #[\Override]
    public function hash(#[\SensitiveParameter] string $plainPassword, array $context = []): string
    {
        unset($context);

        return $this->hasher->hashPassword($plainPassword);
    }

    /**
     * @throws \Infocyph\Epicrypt\Exception\Password\PasswordHashException
     */
    #[\Override]
    public function verify(#[\SensitiveParameter] string $plainPassword, #[\SensitiveParameter] string $storedHash): PasswordVerificationResult
    {
        $result = $this->hasher->verifyAndRehash($plainPassword, $storedHash);

        return new PasswordVerificationResult(
            verified: $result->verified,
            needsRehash: $result->needsRehash,
            rehash: $result->rehashedHash,
        );
    }
}
