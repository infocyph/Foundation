<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Support;

use Infocyph\Foundation\Auth\Authentication\Passwordless\PasswordlessTokenServiceInterface;
use Infocyph\Foundation\Auth\Contract\Security\TokenVerificationResult;
use Infocyph\Foundation\Support\ValueNormalizer;

final readonly class SimplePasswordlessTokenService extends AbstractSimpleTimedTokenService implements PasswordlessTokenServiceInterface
{
    private const string PURPOSE = 'passwordless';

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\Token\InvalidTokenException
     * @throws \JsonException
     */
    #[\Override]
    public function issue(string $identifier, array $context = []): string
    {
        return $this->issueTimedToken(
            self::PURPOSE,
            [
                'ctx' => $context,
                'identifier' => $identifier,
            ],
        );
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    #[\Override]
    public function verify(#[\SensitiveParameter] string $token): TokenVerificationResult
    {
        $verification = $this->verifyTimedToken($token, self::PURPOSE);
        if ($verification instanceof TokenVerificationResult) {
            return $verification;
        }

        return $this->verifiedResult(
            $verification,
            is_string($verification->claims['identifier'] ?? null)
                ? $verification->claims['identifier']
                : null,
            ValueNormalizer::associativeArray(
                is_array($verification->claims['ctx'] ?? null)
                    ? $verification->claims['ctx']
                    : [],
            ),
        );
    }
}
