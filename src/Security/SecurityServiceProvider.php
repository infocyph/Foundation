<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Security;

use Infocyph\Epicrypt\Crypto\AeadCipher;
use Infocyph\Epicrypt\Password\Enum\PasswordHashAlgorithm;
use Infocyph\Epicrypt\Password\PasswordHasher;
use Infocyph\Epicrypt\Password\PasswordHashOptions;
use Infocyph\Foundation\Application\FoundationBuildContext;
use Infocyph\Foundation\Application\ServiceProvider;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\ServiceReference;

/**
 * Built-in application service provider selected through Foundation composition.
 *
 * @api
 */
final class SecurityServiceProvider extends ServiceProvider
{
    /**
     * @throws \LogicException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    #[\Override]
    public function contribute(ContainerBuilder $builder, FoundationBuildContext $context): void
    {
        if (!class_exists(AeadCipher::class)) {
            throw new \LogicException(
                'Foundation security services require infocyph/epicrypt; run "php infbyte module:install security.crypto".',
            );
        }

        $security = is_array($context->config['security'] ?? null) ? $context->config['security'] : [];
        $password = is_array($security['password'] ?? null) ? $security['password'] : [];

        $builder->factory(
            PasswordHashOptions::class,
            FactoryDefinition::staticFactory(
                self::class,
                'passwordOptions',
                [$password],
            ),
        );
        $builder->factory(
            PasswordHasher::class,
            FactoryDefinition::construct(PasswordHasher::class, [
                new ServiceReference(PasswordHashOptions::class),
            ]),
        );
        $builder->factory(AeadCipher::class, FactoryDefinition::construct(AeadCipher::class));

        $builder->alias('foundation.security', AeadCipher::class);
        $builder->alias('foundation.crypto', AeadCipher::class);
    }

    /**
     * @param array<string, mixed> $config
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Epicrypt\Exception\Password\PasswordHashException
     */
    public static function passwordOptions(array $config): PasswordHashOptions
    {
        $algorithm = $config['algorithm'] ?? PasswordHashAlgorithm::ARGON2ID->value;
        if (is_string($algorithm)) {
            $algorithm = PasswordHashAlgorithm::tryFrom(strtolower($algorithm))
                ?? throw new \InvalidArgumentException('Unsupported security.password.algorithm.');
        }
        if (!$algorithm instanceof PasswordHashAlgorithm) {
            throw new \InvalidArgumentException('security.password.algorithm must be a valid Epicrypt password algorithm.');
        }

        return new PasswordHashOptions(
            algorithm: $algorithm,
            memoryCost: self::positiveInt($config, 'memory_cost', PASSWORD_ARGON2_DEFAULT_MEMORY_COST),
            timeCost: self::positiveInt($config, 'time_cost', PASSWORD_ARGON2_DEFAULT_TIME_COST),
            threads: self::positiveInt($config, 'threads', PASSWORD_ARGON2_DEFAULT_THREADS),
            bcryptCost: self::positiveInt($config, 'cost', 12),
        );
    }

    /**
     * @param array<string, mixed> $config
     * @throws \InvalidArgumentException
     */
    private static function positiveInt(array $config, string $key, int $default): int
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        if (is_int($config[$key]) && $config[$key] > 0) {
            return $config[$key];
        }
        if (is_string($config[$key]) && preg_match('/^[1-9]\d*$/D', $config[$key]) === 1) {
            return (int) $config[$key];
        }

        throw new \InvalidArgumentException(sprintf(
            'security.password.%s must be a positive integer.',
            $key,
        ));
    }
}
