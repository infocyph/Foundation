<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\Epicrypt;

use Infocyph\Epicrypt\Token\Jwt\Enum\SymmetricJwtAlgorithm;
use Infocyph\Epicrypt\Token\Jwt\JwtPolicy;
use Infocyph\Epicrypt\Token\Jwt\SymmetricJwt;
use Infocyph\Epicrypt\Token\Payload\SignedPayload;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface as AuthClockInterface;
use Infocyph\Foundation\Auth\Internal\AuthSecretResolver;

final readonly class EpicryptTokenFactory
{
    private SymmetricJwtAlgorithm $algorithm;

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
            clock: new EpicryptClockAdapter($this->clock),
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
            clock: new EpicryptClockAdapter($this->clock),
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
            new EpicryptClockAdapter($this->clock),
        );
    }
}
