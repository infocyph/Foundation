<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\Epicrypt;

use Infocyph\Epicrypt\Token\Jwt\JwtClaims;
use Infocyph\Foundation\Auth\Authentication\TokenAuth\AccessTokenClaims;
use Infocyph\Foundation\Auth\Contract\Security\AccessTokenServiceInterface;
use Infocyph\Foundation\Auth\Contract\Security\TokenVerificationResult;

final readonly class EpicryptAccessTokenService implements AccessTokenServiceInterface
{
    private const string TYPE = 'at+jwt';

    public function __construct(
        private EpicryptTokenFactory $factory,
    ) {}

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     * @throws \JsonException
     */
    #[\Override]
    public function issue(AccessTokenClaims $claims): string
    {
        return $this->factory->jwtIssuer(self::TYPE)->issue(new JwtClaims(
            issuer: $this->factory->issuer(),
            subject: $claims->subjectId,
            audiences: [$this->factory->audience()],
            expiresAt: $claims->expiresAt,
            notBefore: $claims->issuedAt,
            issuedAt: $claims->issuedAt,
            jwtId: bin2hex(random_bytes(24)),
            custom: [
                'act' => $claims->actorId,
                'actor_security_epoch' => $claims->actorSecurityEpoch,
                'security_epoch' => $claims->securityEpoch,
                'metadata' => $claims->metadata,
                'pur' => 'access',
                'scopes' => $claims->scopes,
            ],
        ));
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    #[\Override]
    public function verify(#[\SensitiveParameter] string $token): TokenVerificationResult
    {
        return $this->factory->verify($token, self::TYPE, 'access');
    }
}
