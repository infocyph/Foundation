<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\Epicrypt;

use Infocyph\Epicrypt\Token\Jwt\JwtClaims;
use Infocyph\Foundation\Auth\Authentication\TokenAuth\IssuedRefreshToken;
use Infocyph\Foundation\Auth\Authentication\TokenAuth\RefreshTokenClaims;
use Infocyph\Foundation\Auth\Authentication\TokenAuth\RefreshTokenServiceInterface;
use Infocyph\Foundation\Auth\Contract\Security\TokenVerificationResult;

final readonly class EpicryptRefreshTokenService implements RefreshTokenServiceInterface
{
    private const string TYPE = 'foundation-refresh+jwt';

    public function __construct(
        private EpicryptTokenFactory $factory,
    ) {}

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     * @throws \JsonException
     */
    #[\Override]
    public function issue(RefreshTokenClaims $claims): IssuedRefreshToken
    {
        $token = $this->factory->jwtIssuer(self::TYPE)->issue(new JwtClaims(
            issuer: $this->factory->issuer(),
            subject: $claims->accountId,
            audiences: [$this->factory->audience()],
            expiresAt: $claims->expiresAt,
            notBefore: $claims->issuedAt,
            issuedAt: $claims->issuedAt,
            jwtId: $claims->tokenId,
            custom: [
                'aid' => $claims->accountId,
                'cid' => $claims->clientId,
                'did' => $claims->deviceId,
                'fam' => $claims->familyId,
                'metadata' => $claims->metadata,
                'pur' => 'refresh',
            ],
        ));

        return new IssuedRefreshToken(
            value: $token,
            tokenHash: hash('sha3-256', $token),
            tokenId: $claims->tokenId,
            familyId: $claims->familyId,
            expiresAt: $claims->expiresAt,
        );
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    #[\Override]
    public function verify(#[\SensitiveParameter] string $token): TokenVerificationResult
    {
        return $this->factory->verify($token, self::TYPE, 'refresh');
    }
}
