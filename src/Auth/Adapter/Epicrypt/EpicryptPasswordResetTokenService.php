<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\Epicrypt;

use Infocyph\Foundation\Auth\Authentication\PasswordReset\PasswordResetTokenServiceInterface;
use Infocyph\Foundation\Auth\Contract\Security\TokenVerificationResult;
use Infocyph\Foundation\Support\ValueNormalizer;

final readonly class EpicryptPasswordResetTokenService extends AbstractEpicryptTimedTokenService implements PasswordResetTokenServiceInterface
{
    private const string CONTEXT = 'auth.password_reset';

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\Token\InvalidTokenException
     * @throws \JsonException
     */
    #[\Override]
    public function issue(string $accountId, array $context = []): string
    {
        return $this->issueTimedToken(self::CONTEXT, [
            'ctx' => $context,
            'pur' => 'password_reset',
            'sub' => $accountId,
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
        $claims = $this->verifyTimedToken($token, self::CONTEXT, 'password_reset');
        if ($claims instanceof TokenVerificationResult) {
            return $claims;
        }

        $context = is_array($claims['ctx'] ?? null) ? $claims['ctx'] : [];

        return $this->verifiedResult(
            $claims,
            is_string($claims['sub'] ?? null) ? $claims['sub'] : null,
            ValueNormalizer::associativeArray(['request_id' => $context['request_id'] ?? null] + $context),
        );
    }
}
