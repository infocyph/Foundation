<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Routing;

use Closure;
use Infocyph\Foundation\Auth\Authorization\Gate\AuthorizerInterface;
use Infocyph\Foundation\Auth\Authorization\Role\RoleManager;
use Infocyph\Foundation\Auth\OAuth\Http\OAuthHttpThrottleFactory;
use Infocyph\Foundation\Auth\Principal\CurrentPrincipalContext;
use Infocyph\Foundation\Cache\CacheManager;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Http\Middleware\OAuthAudienceMiddleware;
use Infocyph\Foundation\Http\Middleware\OAuthScopeMiddleware;
use Infocyph\Foundation\Http\Middleware\PermissionMiddleware;
use Infocyph\Foundation\Http\Middleware\PolicyMiddleware;
use Infocyph\Foundation\Http\Middleware\RoleMiddleware;
use Infocyph\Foundation\Http\Response\AuthExceptionMapper;
use Infocyph\Foundation\Http\Response\AuthResponseFactory;
use Infocyph\Foundation\Operations\MaintenanceRuntimeState;
use Infocyph\Webrick\Middleware\MaintenanceModeMiddleware;
use Infocyph\Webrick\Middleware\Throttle\AtomicCounterInterface;
use Infocyph\Webrick\Middleware\VerifySignedUrlMiddleware;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;

/**
 * Build-artifact-safe parameterized middleware resolvers.
 *
 * Webrick persists only these static resolver descriptors plus scalar route
 * parameters. The returned closure is created inside the active request scope,
 * where InterMix injects the Foundation services needed by the middleware.
 */
final class RouteMiddlewareRuntimeResolver
{
    /** @return Closure(Request, Closure(Request):Response, MaintenanceRuntimeState):Response */
    public static function maintenance(): Closure
    {
        return static fn(Request $request, Closure $next, MaintenanceRuntimeState $state): Response => new MaintenanceModeMiddleware(
            retryAfter: $state->retryAfter(),
            state: $state,
        )($request, $next);
    }

    /** @return Closure(Request, Closure(Request):Response, CurrentPrincipalContext):Response */
    public static function oauthAudience(string ...$audiences): Closure
    {
        $audiences = array_values($audiences);

        return static fn(
            Request $request,
            Closure $next,
            CurrentPrincipalContext $principals,
        ): Response => new OAuthAudienceMiddleware($principals, $audiences)($request, $next);
    }

    /** @return Closure(Request, Closure(Request):Response, CurrentPrincipalContext):Response */
    public static function oauthScope(string ...$scopes): Closure
    {
        $scopes = array_values($scopes);

        return static fn(
            Request $request,
            Closure $next,
            CurrentPrincipalContext $principals,
        ): Response => new OAuthScopeMiddleware($principals, $scopes)($request, $next);
    }

    /** @return Closure(Request, Closure(Request):Response, OAuthHttpThrottleFactory, CacheManager, ConfigRepository, AtomicCounterInterface|null=):Response */
    public static function oauthThrottle(string $endpoint): Closure
    {
        return static function (
            Request $request,
            Closure $next,
            OAuthHttpThrottleFactory $factory,
            CacheManager $cache,
            ConfigRepository $config,
            ?AtomicCounterInterface $counterStore = null,
        ) use ($endpoint): Response {
            $configured = $config->get('auth.oauth.rate_limit_store');
            $store = is_string($configured) && $configured !== '' ? $configured : null;

            return ($factory->forEndpoint($endpoint, $cache->store($store), $counterStore))($request, $next);
        };
    }

    /** @return Closure(Request, Closure(Request):Response, CurrentPrincipalContext, AuthorizerInterface, AuthExceptionMapper, AuthResponseFactory):Response */
    public static function permission(string ...$abilities): Closure
    {
        return self::permissionRequirement(array_values($abilities), false);
    }

    /** @return Closure(Request, Closure(Request):Response, CurrentPrincipalContext, AuthorizerInterface, AuthExceptionMapper, AuthResponseFactory):Response */
    public static function permissionAll(string ...$abilities): Closure
    {
        return self::permissionRequirement(array_values($abilities), true);
    }

    /**
     * @param list<string> $abilities
     * @return Closure(Request, Closure(Request):Response, CurrentPrincipalContext, AuthorizerInterface, AuthExceptionMapper, AuthResponseFactory):Response
     */
    private static function permissionRequirement(array $abilities, bool $requireAll): Closure
    {

        return static fn(
            Request $request,
            Closure $next,
            CurrentPrincipalContext $principals,
            AuthorizerInterface $authorizer,
            AuthExceptionMapper $exceptions,
            AuthResponseFactory $responses,
        ): Response => new PermissionMiddleware(
            $principals,
            $authorizer,
            $exceptions,
            $responses,
            $abilities,
            $requireAll,
        )($request, $next);
    }

    /** @return Closure(Request, Closure(Request):Response, CurrentPrincipalContext, AuthorizerInterface, AuthExceptionMapper, AuthResponseFactory):Response */
    public static function policy(string $ability, ?string $resourceKey = null): Closure
    {
        return static fn(
            Request $request,
            Closure $next,
            CurrentPrincipalContext $principals,
            AuthorizerInterface $authorizer,
            AuthExceptionMapper $exceptions,
            AuthResponseFactory $responses,
        ): Response => new PolicyMiddleware(
            $principals,
            $authorizer,
            $exceptions,
            $responses,
            $ability,
            $resourceKey,
        )($request, $next);
    }

    /** @return Closure(Request, Closure(Request):Response, CurrentPrincipalContext, RoleManager, AuthResponseFactory):Response */
    public static function role(string ...$roles): Closure
    {
        return self::roleRequirement(array_values($roles), false);
    }

    /** @return Closure(Request, Closure(Request):Response, CurrentPrincipalContext, RoleManager, AuthResponseFactory):Response */
    public static function roleAll(string ...$roles): Closure
    {
        return self::roleRequirement(array_values($roles), true);
    }

    /**
     * @param list<string> $roles
     * @return Closure(Request, Closure(Request):Response, CurrentPrincipalContext, RoleManager, AuthResponseFactory):Response
     */
    private static function roleRequirement(array $roles, bool $requireAll): Closure
    {

        return static fn(
            Request $request,
            Closure $next,
            CurrentPrincipalContext $principals,
            RoleManager $roleManager,
            AuthResponseFactory $responses,
        ): Response => new RoleMiddleware($principals, $roleManager, $responses, $roles, $requireAll)($request, $next);
    }

    /** @return Closure(Request, Closure(Request):Response, ConfigRepository):Response */
    public static function signed(): Closure
    {
        return static function (Request $request, Closure $next, ConfigRepository $config): Response {
            $signedConfig = new SignedUrlKeyResolver($config)->resolve();
            if ($signedConfig === null || $signedConfig->verificationKeys === []) {
                throw new \LogicException('Signed URL middleware requires configured verification keys.');
            }

            return new VerifySignedUrlMiddleware($signedConfig)($request, $next);
        };
    }
}
