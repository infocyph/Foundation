<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth;

use Infocyph\Foundation\Application\FoundationBuildContext;
use Infocyph\Foundation\Application\RuntimeMode;
use Infocyph\Foundation\Application\ServiceProvider;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Driver\AuthDriverResolver;
use Infocyph\Foundation\Auth\Driver\AuthMfaDriver;
use Infocyph\Foundation\Auth\Driver\AuthPasskeyDriver;
use Infocyph\Foundation\Auth\Internal\AuthAuthorizationRegistrar;
use Infocyph\Foundation\Auth\Internal\AuthCacheRegistrar;
use Infocyph\Foundation\Auth\Internal\AuthCoreRegistrar;
use Infocyph\Foundation\Auth\Internal\AuthHttpGraphFactory;
use Infocyph\Foundation\Auth\Internal\AuthManagerRegistrar;
use Infocyph\Foundation\Auth\Internal\AuthMfaRegistrar;
use Infocyph\Foundation\Auth\Internal\AuthNotificationRegistrar;
use Infocyph\Foundation\Auth\Internal\AuthOAuthRegistrar;
use Infocyph\Foundation\Auth\Internal\AuthPasskeyRegistrar;
use Infocyph\Foundation\Auth\Internal\AuthPasswordRegistrar;
use Infocyph\Foundation\Auth\Internal\AuthPersonalAccessTokenRegistrar;
use Infocyph\Foundation\Auth\Internal\AuthProductionGuard;
use Infocyph\Foundation\Auth\Internal\AuthRuntimeRegistrar;
use Infocyph\Foundation\Auth\Internal\AuthSecretResolver;
use Infocyph\Foundation\Auth\Internal\AuthStoreRegistrar;
use Infocyph\Foundation\Auth\Internal\AuthTokenRegistrar;
use Infocyph\Foundation\Auth\Internal\EpicryptTokenPolicyResolver;
use Infocyph\Foundation\Auth\Principal\CurrentPrincipalContext;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Http\Middleware\AuthMiddleware;
use Infocyph\Foundation\Http\Middleware\GuestMiddleware;
use Infocyph\Foundation\Http\Middleware\MfaRequiredMiddleware;
use Infocyph\Foundation\Http\Middleware\RecentAuthMiddleware;
use Infocyph\Foundation\Http\Middleware\ResolvePrincipalMiddleware;
use Infocyph\Foundation\Http\Middleware\VerifiedMiddleware;
use Infocyph\Foundation\Http\Resolver\BearerTokenPrincipalResolver;
use Infocyph\Foundation\Http\Resolver\OAuthBearerTokenPrincipalResolver;
use Infocyph\Foundation\Http\Resolver\RememberMePrincipalResolver;
use Infocyph\Foundation\Http\Resolver\RequestPrincipalResolver;
use Infocyph\Foundation\Http\Resolver\SessionPrincipalResolver;
use Infocyph\Foundation\Http\Response\AuthResponseFactory;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\ServiceReference;
use Psr\Container\ContainerInterface;

/**
 * Built-in application service provider, selected through Foundation composition.
 *
 * @api
 */
final class AuthServiceProvider extends ServiceProvider
{
    /**
     * @throws \LogicException
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \UnexpectedValueException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    #[\Override]
    public function contribute(ContainerBuilder $builder, FoundationBuildContext $context): void
    {
        $config = new ConfigRepository($context->config, $context->compiledConfig);
        $drivers = new AuthDriverResolver($config);
        if ($context->featureSelections !== null) {
            if ($drivers->mfa() === AuthMfaDriver::OTP && !$context->hasFeature('security.mfa')) {
                throw new \LogicException('OTP MFA requires explicitly enabled security.mfa module feature.');
            }
            if ($drivers->passkey() === AuthPasskeyDriver::WEBAUTHN && !$context->hasFeature('security.passkey')) {
                throw new \LogicException('WebAuthn requires explicitly enabled security.passkey module feature.');
            }
        }
        $secrets = new AuthSecretResolver($config);
        $epicryptTokens = new EpicryptTokenPolicyResolver($config);

        new AuthCoreRegistrar($builder, $config)->register($drivers);
        new AuthProductionGuard($config)->guard($drivers);
        new AuthStoreRegistrar($config, $builder)->register($drivers);
        new AuthCacheRegistrar($config, $builder)->register($drivers);
        new AuthPasswordRegistrar($config, $builder)->register($drivers);
        new AuthTokenRegistrar($config, $builder, $secrets, $epicryptTokens)->register($drivers);
        new AuthMfaRegistrar($config, $builder)->register($drivers);
        new AuthPasskeyRegistrar($config, $builder)->register($drivers);
        new AuthPersonalAccessTokenRegistrar($config, $builder)->register();
        new AuthNotificationRegistrar($config, $builder)->register($drivers);
        new AuthManagerRegistrar($config, $builder)->register($drivers);
        new AuthAuthorizationRegistrar($config, $builder)->register();
        new AuthRuntimeRegistrar($config, $builder)->register();
        $oauth = new AuthOAuthRegistrar($config, $builder);
        $oauth->register($context->runtimeMode === RuntimeMode::Web);

        if ($context->runtimeMode === RuntimeMode::Web) {
            $this->contributeHttp($builder, $context, $oauth->enabled());
        }

        $builder->alias('foundation.auth', AuthDriverResolver::class);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    private function contributeHttp(
        ContainerBuilder $builder,
        FoundationBuildContext $context,
        bool $oauthEnabled,
    ): void {
        $builder->factory(SessionPrincipalResolver::class, FactoryDefinition::construct(
            SessionPrincipalResolver::class,
            [new ServiceReference(ConfigRepository::class), new ServiceReference(ContainerInterface::class)],
        ));
        $builder->factory(BearerTokenPrincipalResolver::class, FactoryDefinition::construct(
            BearerTokenPrincipalResolver::class,
            [new ServiceReference(ConfigRepository::class), new ServiceReference(ContainerInterface::class)],
        ));
        $builder->factory(RememberMePrincipalResolver::class, FactoryDefinition::construct(
            RememberMePrincipalResolver::class,
            [new ServiceReference(ConfigRepository::class), new ServiceReference(ContainerInterface::class)],
        ));
        if ($oauthEnabled) {
            $builder->factory(OAuthBearerTokenPrincipalResolver::class, FactoryDefinition::construct(
                OAuthBearerTokenPrincipalResolver::class,
                [new ServiceReference(ConfigRepository::class), new ServiceReference(ContainerInterface::class)],
            ));
        }

        $builder->factory(RequestPrincipalResolver::class, FactoryDefinition::staticFactory(
            AuthHttpGraphFactory::class,
            'requestPrincipalResolver',
            [
                new ServiceReference(ConfigRepository::class),
                new ServiceReference(SessionPrincipalResolver::class),
                new ServiceReference(BearerTokenPrincipalResolver::class),
                new ServiceReference(RememberMePrincipalResolver::class),
                $oauthEnabled ? new ServiceReference(OAuthBearerTokenPrincipalResolver::class) : null,
                $this->principalResolverOrder($context, $oauthEnabled),
            ],
        ));
        $builder->factory(ResolvePrincipalMiddleware::class, FactoryDefinition::construct(
            ResolvePrincipalMiddleware::class,
            [new ServiceReference(CurrentPrincipalContext::class), new ServiceReference(RequestPrincipalResolver::class)],
        ));
        $builder->factory(AuthMiddleware::class, FactoryDefinition::construct(
            AuthMiddleware::class,
            [new ServiceReference(CurrentPrincipalContext::class), new ServiceReference(AuthResponseFactory::class)],
        ));
        $builder->factory(GuestMiddleware::class, FactoryDefinition::construct(
            GuestMiddleware::class,
            [new ServiceReference(CurrentPrincipalContext::class), new ServiceReference(AuthResponseFactory::class)],
        ));
        $builder->factory(VerifiedMiddleware::class, FactoryDefinition::construct(
            VerifiedMiddleware::class,
            [
                new ServiceReference(CurrentPrincipalContext::class),
                new ServiceReference(AccountProviderInterface::class),
                new ServiceReference(AuthResponseFactory::class),
            ],
        ));
        $builder->factory(MfaRequiredMiddleware::class, FactoryDefinition::construct(
            MfaRequiredMiddleware::class,
            [new ServiceReference(CurrentPrincipalContext::class), new ServiceReference(AuthResponseFactory::class)],
        ));
        $builder->factory(RecentAuthMiddleware::class, FactoryDefinition::construct(
            RecentAuthMiddleware::class,
            [new ServiceReference(CurrentPrincipalContext::class), new ServiceReference(AuthResponseFactory::class)],
        ));
    }

    /** @return list<string> */
    private function principalResolverOrder(FoundationBuildContext $context, bool $oauthEnabled): array
    {
        $auth = is_array($context->config['auth'] ?? null) ? $context->config['auth'] : [];
        $http = is_array($auth['http'] ?? null) ? $auth['http'] : [];
        $order = $this->resolverNames($http['principal_resolvers'] ?? null);
        if ($order === []) {
            $order = ['session', 'bearer', 'remember'];
        }

        return $this->withOAuthResolver($order, $oauthEnabled);
    }

    /** @return list<string> */
    private function resolverNames(mixed $configured): array
    {
        if (!is_array($configured)) {
            return [];
        }

        $order = [];
        foreach ($configured as $name) {
            if (is_string($name) && $name !== '' && !in_array($name, $order, true)) {
                $order[] = $name;
            }
        }

        return $order;
    }

    /**
     * @param list<string> $order
     * @return list<string>
     */
    private function withOAuthResolver(array $order, bool $oauthEnabled): array
    {
        if (!$oauthEnabled || in_array('oauth_bearer', $order, true)) {
            return $order;
        }

        $bearer = array_search('bearer', $order, true);
        if ($bearer === false) {
            $order[] = 'oauth_bearer';

            return $order;
        }

        array_splice($order, $bearer, 0, ['oauth_bearer']);

        return $order;
    }
}
