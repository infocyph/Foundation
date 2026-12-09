<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Internal;

use Infocyph\Epicrypt\Token\Jwt\Enum\SymmetricJwtAlgorithm;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Exception\ConfigurationException;
use Infocyph\Foundation\Support\ValueNormalizer;

final readonly class EpicryptTokenPolicyResolver
{
    public function __construct(
        private ConfigRepository $config,
    ) {}

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     */
    public function algorithm(): SymmetricJwtAlgorithm
    {
        $configured = $this->config->get('security.jwt.algorithm', SymmetricJwtAlgorithm::HS256->value);
        if (!is_string($configured)) {
            throw new ConfigurationException('security.jwt.algorithm must be HS256, HS384, or HS512.');
        }

        return SymmetricJwtAlgorithm::tryFrom(strtoupper(trim($configured)))
            ?? throw new ConfigurationException('security.jwt.algorithm must be HS256, HS384, or HS512.');
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     */
    public function audience(): string
    {
        return $this->requiredValue('audience');
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     */
    public function issuer(): string
    {
        return $this->requiredValue('issuer');
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     */
    public function leewaySeconds(): int
    {
        return $this->integer('leeway_seconds', 0, false);
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     */
    public function maximumLifetimeSeconds(): int
    {
        return $this->integer('maximum_lifetime_seconds', 1209600, true);
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     */
    public function minimumKeyBytes(): int
    {
        return match ($this->algorithm()) {
            SymmetricJwtAlgorithm::HS256 => 32,
            SymmetricJwtAlgorithm::HS384 => 48,
            SymmetricJwtAlgorithm::HS512 => 64,
        };
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     */
    private function integer(string $key, int $default, bool $positive): int
    {
        $value = ValueNormalizer::unsignedInt($this->config->get('security.jwt.' . $key, $default));
        if ($value !== null && (!$positive || $value > 0)) {
            return $value;
        }

        throw new ConfigurationException(sprintf(
            'security.jwt.%s must be a %s integer.',
            $key,
            $positive ? 'positive' : 'non-negative',
        ));
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     */
    private function requiredValue(string $key): string
    {
        $value = $this->config->get('security.jwt.' . $key);
        if (!is_string($value) || trim($value) === '') {
            throw new ConfigurationException(sprintf(
                'security.jwt.%s must be configured when auth.drivers.tokens is "security".',
                $key,
            ));
        }

        return trim($value);
    }
}
