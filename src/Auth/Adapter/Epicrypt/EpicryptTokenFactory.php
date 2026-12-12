<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\Epicrypt;

use Infocyph\Epicrypt\Token\Jwt\Enum\SymmetricJwtAlgorithm;
use Infocyph\Epicrypt\Token\Jwt\JwtFailureReason;
use Infocyph\Epicrypt\Token\Jwt\JwtPolicy;
use Infocyph\Epicrypt\Token\Jwt\SymmetricJwt;
use Infocyph\Epicrypt\Token\Payload\SignedPayload;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface as AuthClockInterface;
use Infocyph\Foundation\Auth\Contract\Security\TokenVerificationResult;
use Infocyph\Foundation\Auth\Internal\AuthSecretResolver;

final readonly class EpicryptTokenFactory
{
    private SymmetricJwtAlgorithm $algorithm;

    private EpicryptClockAdapter $nativeClock;

    public function __construct(
        private AuthSecretResolver $secrets,
        private AuthClockInterface $clock,
        private string $issuer,
        private string $audience,
        string $algorithm = 'HS256',
        private int $maximumLifetimeSeconds = 1209600,
        private int $leewaySeconds = 0,
        private int $minimumKeyBytes = 32,
    ) {
        $this->algorithm = SymmetricJwtAlgorithm::from($algorithm);
        $this->nativeClock = new EpicryptClockAdapter($this->clock);
    }

    public function audience(): string
    {
        return $this->audience;
    }

    public function issuer(): string
    {
        return $this->issuer;
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    public function jwtIssuer(string $type): SymmetricJwt
    {
        return SymmetricJwt::issuer(
            key: $this->key(),
            type: $type,
            algorithm: $this->algorithm,
            clock: $this->nativeClock,
        );
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    public function jwtVerifier(string $type): SymmetricJwt
    {
        return SymmetricJwt::verifier(
            key: $this->key(),
            policy: new JwtPolicy(
                expectedIssuer: $this->issuer,
                expectedAudience: $this->audience,
                expectedType: $type,
                maximumLifetimeSeconds: $this->maximumLifetimeSeconds,
                leewaySeconds: $this->leewaySeconds,
            ),
            algorithm: $this->algorithm,
            clock: $this->nativeClock,
        );
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     */
    public function key(): string
    {
        return $this->secrets->tokenSecret($this->minimumKeyBytes);
    }

    public function now(): int
    {
        return $this->clock->now();
    }

    public function payload(string $context): SignedPayload
    {
        return new SignedPayload(
            $context,
            $this->nativeClock,
        );
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    public function verify(#[\SensitiveParameter] string $token, string $type, string $purpose): TokenVerificationResult
    {
        $result = $this->jwtVerifier($type)->verifyResult($token);
        if (!$result->valid) {
            return new TokenVerificationResult(
                false,
                failureReason: $result->failureReason === JwtFailureReason::EXPIRED
                    ? 'expired_token'
                    : 'invalid_token',
            );
        }

        $claims = $result->claims;
        if (($claims['pur'] ?? null) !== $purpose) {
            return new TokenVerificationResult(false, failureReason: 'invalid_token');
        }

        return new TokenVerificationResult(
            verified: true,
            subjectId: is_string($claims['sub'] ?? null) ? $claims['sub'] : null,
            tokenId: is_string($claims['jti'] ?? null) ? $claims['jti'] : null,
            claims: $claims,
            expiresAt: is_int($claims['exp'] ?? null) ? $claims['exp'] : null,
        );
    }
}
