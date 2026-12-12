<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\Epicrypt;

use Infocyph\Foundation\Auth\Authentication\EmailVerification\EmailVerificationTokenServiceInterface;
use Infocyph\Foundation\Auth\Contract\Security\TokenVerificationResult;
use Infocyph\Foundation\Support\ValueNormalizer;

final readonly class EpicryptEmailVerificationTokenService extends AbstractEpicryptTimedTokenService implements EmailVerificationTokenServiceInterface
{
    private const string CONTEXT = 'auth.email_verification';

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\Token\InvalidTokenException
     * @throws \JsonException
     */
    #[\Override]
    public function issue(string $accountId, string $email, array $context = []): string
    {
        return $this->issueTimedToken(self::CONTEXT, [
            'ctx' => $context,
            'email' => $email,
            'pur' => 'email_verification',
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
        $claims = $this->verifyTimedToken($token, self::CONTEXT, 'email_verification');
        if ($claims instanceof TokenVerificationResult) {
            return $claims;
        }

        $context = is_array($claims['ctx'] ?? null) ? $claims['ctx'] : [];

        return $this->verifiedResult(
            $claims,
            is_string($claims['sub'] ?? null) ? $claims['sub'] : null,
            ValueNormalizer::associativeArray([
                'request_id' => $context['request_id'] ?? null,
                'email' => $claims['email'] ?? null,
            ] + $context),
        );
    }
}
