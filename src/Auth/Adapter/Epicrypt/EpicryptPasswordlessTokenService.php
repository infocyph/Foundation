<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\Epicrypt;

use Infocyph\Foundation\Auth\Authentication\Passwordless\PasswordlessTokenServiceInterface;
use Infocyph\Foundation\Auth\Contract\Security\TokenVerificationResult;
use Infocyph\Foundation\Support\ValueNormalizer;

final readonly class EpicryptPasswordlessTokenService extends AbstractEpicryptTimedTokenService implements PasswordlessTokenServiceInterface
{
    private const string CONTEXT = 'auth.passwordless';

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\Token\InvalidTokenException
     * @throws \JsonException
     */
    #[\Override]
    public function issue(string $identifier, array $context = []): string
    {
        return $this->issueTimedToken(self::CONTEXT, [
            'ctx' => $context,
            'identifier' => $identifier,
            'pur' => 'passwordless',
            'tid' => bin2hex(random_bytes(16)),
        ]);
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     * @throws \JsonException
     */
    #[\Override]
    public function verify(#[\SensitiveParameter] string $token): TokenVerificationResult
    {
        $claims = $this->verifyTimedToken($token, self::CONTEXT, 'passwordless');
        if ($claims instanceof TokenVerificationResult) {
            return $claims;
        }

        return $this->verifiedResult(
            $claims,
            is_string($claims['identifier'] ?? null) ? $claims['identifier'] : null,
            ValueNormalizer::associativeArray(is_array($claims['ctx'] ?? null) ? $claims['ctx'] : []),
        );
    }
}
