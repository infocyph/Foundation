<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Internal;

use Infocyph\Epicrypt\Token\Jwt\SymmetricJwt;
use Infocyph\Epicrypt\Token\Payload\PurposeToken;
use Infocyph\Foundation\Auth\Adapter\Epicrypt\EpicryptAccessTokenService;
use Infocyph\Foundation\Auth\Adapter\Epicrypt\EpicryptEmailVerificationTokenService;
use Infocyph\Foundation\Auth\Adapter\Epicrypt\EpicryptPasswordlessTokenService;
use Infocyph\Foundation\Auth\Adapter\Epicrypt\EpicryptPasswordResetTokenService;
use Infocyph\Foundation\Auth\Adapter\Epicrypt\EpicryptPurposeTokenFactory;
use Infocyph\Foundation\Auth\Adapter\Epicrypt\EpicryptRefreshTokenService;
use Infocyph\Foundation\Auth\Adapter\Epicrypt\EpicryptTokenFactory;
use Infocyph\Foundation\Auth\Authentication\EmailVerification\EmailVerificationTokenServiceInterface;
use Infocyph\Foundation\Auth\Authentication\Passwordless\PasswordlessTokenServiceInterface;
use Infocyph\Foundation\Auth\Authentication\PasswordReset\PasswordResetTokenServiceInterface;
use Infocyph\Foundation\Auth\Authentication\RememberMe\RememberTokenServiceInterface;
use Infocyph\Foundation\Auth\Authentication\TokenAuth\RefreshTokenServiceInterface;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Security\AccessTokenServiceInterface;
use Infocyph\Foundation\Auth\Contract\Storage\RememberTokenStoreInterface;
use Infocyph\Foundation\Auth\Driver\AuthDriverResolver;
use Infocyph\Foundation\Auth\Driver\AuthTokenDriver;
use Infocyph\Foundation\Auth\Support\SimpleAccessTokenService;
use Infocyph\Foundation\Auth\Support\SimpleEmailVerificationTokenService;
use Infocyph\Foundation\Auth\Support\SimplePasswordlessTokenService;
use Infocyph\Foundation\Auth\Support\SimplePasswordResetTokenService;
use Infocyph\Foundation\Auth\Support\SimpleRefreshTokenService;
use Infocyph\Foundation\Auth\Support\SimpleRememberTokenService;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\InterMix\DI\ContainerBuilder;

final readonly class AuthTokenRegistrar extends AbstractAuthRegistrar
{
    public function __construct(
        ConfigRepository $config,
        ContainerBuilder $builder,
        private AuthSecretResolver $secrets,
        private EpicryptTokenPolicyResolver $epicrypt,
    ) {
        parent::__construct($config, $builder);
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    public function register(AuthDriverResolver $drivers): void
    {
        $this->bindRememberTokens();
        $this->registerSecretResolver();

        if ($drivers->tokens() === AuthTokenDriver::SECURITY) {
            $this->requirePackage(SymmetricJwt::class, 'infocyph/epicrypt', 'security.crypto');
            $this->registerEpicryptTokens();

            return;
        }

        if (!class_exists(PurposeToken::class)) {
            return;
        }

        $this->recipe(EpicryptPurposeTokenFactory::class, EpicryptPurposeTokenFactory::class, [
            $this->ref(AuthSecretResolver::class),
            $this->ref(ClockInterface::class),
        ]);
        $this->registerSimpleTokens();
    }

    /**
     * @param class-string $implementation
     * @param class-string $dependency
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    private function bindClockedToken(string $service, string $implementation, string $dependency): void
    {
        $this->recipe($service, $implementation, [
            $this->ref($dependency),
            $this->ref(ClockInterface::class),
        ]);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    private function bindRememberTokens(): void
    {
        $this->recipe(RememberTokenServiceInterface::class, SimpleRememberTokenService::class, [
            $this->ref(RememberTokenStoreInterface::class),
            $this->ref(ClockInterface::class),
            $this->intConfig('auth.remember_me_ttl', 2592000),
            $this->ref(AuthSecretResolver::class),
        ]);
    }

    /**
     * @param class-string $implementation
     * @param class-string $dependency
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    private function bindSingleDependencyToken(string $service, string $implementation, string $dependency): void
    {
        $this->recipe($service, $implementation, [$this->ref($dependency)]);
    }

    /**
     * @param class-string $implementation
     * @param class-string $dependency
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    private function bindTimedSingleDependencyToken(
        string $service,
        string $implementation,
        string $dependency,
        string $ttlKey,
        int $ttlDefault,
    ): void {
        $this->recipe($service, $implementation, [
            $this->ref($dependency),
            $this->intConfig($ttlKey, $ttlDefault),
        ]);
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    private function registerEpicryptTokens(): void
    {
        $minimumKeyBytes = $this->epicrypt->minimumKeyBytes();
        if ($this->config->isProduction()) {
            // Validate before traffic without embedding the resolved secret in
            // the generated InterMix definition.
            $this->secrets->tokenSecret($minimumKeyBytes);
        }

        $this->recipe(EpicryptTokenFactory::class, EpicryptTokenFactory::class, [
            $this->ref(AuthSecretResolver::class),
            $this->ref(ClockInterface::class),
            $this->epicrypt->issuer(),
            $this->epicrypt->audience(),
            $this->epicrypt->algorithm()->value,
            $this->epicrypt->maximumLifetimeSeconds(),
            $this->epicrypt->leewaySeconds(),
            $minimumKeyBytes,
        ]);

        $this->bindSingleDependencyToken(AccessTokenServiceInterface::class, EpicryptAccessTokenService::class, EpicryptTokenFactory::class);
        $this->bindSingleDependencyToken(RefreshTokenServiceInterface::class, EpicryptRefreshTokenService::class, EpicryptTokenFactory::class);
        $this->bindTimedSingleDependencyToken(PasswordResetTokenServiceInterface::class, EpicryptPasswordResetTokenService::class, EpicryptTokenFactory::class, 'auth.password_reset_ttl', 3600);
        $this->bindTimedSingleDependencyToken(EmailVerificationTokenServiceInterface::class, EpicryptEmailVerificationTokenService::class, EpicryptTokenFactory::class, 'auth.email_verification_ttl', 3600);
        $this->bindTimedSingleDependencyToken(PasswordlessTokenServiceInterface::class, EpicryptPasswordlessTokenService::class, EpicryptTokenFactory::class, 'auth.passwordless_ttl', 900);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    private function registerSecretResolver(): void
    {
        $this->recipe(AuthSecretResolver::class, AuthSecretResolver::class, [
            $this->ref(ConfigRepository::class),
        ]);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    private function registerSimpleTokens(): void
    {
        $this->bindClockedToken(AccessTokenServiceInterface::class, SimpleAccessTokenService::class, EpicryptPurposeTokenFactory::class);
        $this->bindClockedToken(RefreshTokenServiceInterface::class, SimpleRefreshTokenService::class, EpicryptPurposeTokenFactory::class);
        $this->bindTimedSingleDependencyToken(PasswordResetTokenServiceInterface::class, SimplePasswordResetTokenService::class, EpicryptPurposeTokenFactory::class, 'auth.password_reset_ttl', 3600);
        $this->bindTimedSingleDependencyToken(EmailVerificationTokenServiceInterface::class, SimpleEmailVerificationTokenService::class, EpicryptPurposeTokenFactory::class, 'auth.email_verification_ttl', 3600);
        $this->bindTimedSingleDependencyToken(PasswordlessTokenServiceInterface::class, SimplePasswordlessTokenService::class, EpicryptPurposeTokenFactory::class, 'auth.passwordless_ttl', 900);
    }
}
