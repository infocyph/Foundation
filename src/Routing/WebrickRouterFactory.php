<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Routing;

use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\InterMix\DI\Container;
use Infocyph\Webrick\Interfaces\RouteInterface;
use Infocyph\Webrick\Router\Definition\Registrar;
use Infocyph\Webrick\Router\Facade\Router;
use Infocyph\Webrick\Router\Kernel\ErrorHandler;
use Infocyph\Webrick\Router\Kernel\RouterKernel;
use Infocyph\Webrick\Router\Matching\FusedMatcher;
use Infocyph\Webrick\Router\Matching\GeneratedMatcher;
use Infocyph\Webrick\Router\Matching\MatcherInterface;
use Infocyph\Webrick\Router\Matching\ShardedMatcher;
use Infocyph\Webrick\Router\Route\Collection;
use Infocyph\Webrick\Router\Url\SignedUrlConfig;
use Psr\Log\LoggerInterface;

/**
 * Public development-mode Webrick router composition.
 *
 * @api
 */
final class WebrickRouterFactory
{
    private ?RouterKernel $kernel = null;

    private ?Registrar $registrar = null;

    private ?Collection $routes = null;

    public function __construct(
        private readonly ConfigRepository $config,
        private readonly WebrickMiddlewareFactory $middleware,
        private readonly RouteMiddlewareRegistrar $middlewareRegistrar,
        private readonly Container $container,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \RuntimeException
     */
    public function kernel(?ErrorHandler $errorHandler = null): RouterKernel
    {
        if ($this->kernel !== null) {
            return $this->kernel;
        }

        $matcher = $this->matcher();
        $this->middlewareRegistrar->register();
        $routes = $this->routes();
        $aliases = $this->aliasesByRoute($routes);
        $signedConfig = $this->signedUrlConfig();

        return $this->kernel = RouterKernel::bootWithRegistrar(
            log: $this->logger,
            matcher: $matcher,
            register: function (Registrar $registrar) use ($routes, $aliases): void {
                foreach ($routes->all() as $route) {
                    $this->replayRoute(
                        $registrar,
                        $route,
                        $aliases[spl_object_id($route)] ?? [],
                    );
                }
            },
            invoker: $this->container,
            registrarOptions: [
                'autoSlashRedirect' => (bool) $this->config->get('router.auto_slash_redirect', false),
                'exposeUrlServices' => (bool) $this->config->get('router.expose_url_services', false),
                'signKey' => null,
                'signedDefaultTtl' => $this->optionalInt($this->config->get('router.signed_urls.default_ttl')),
                'signedUrlConfig' => $signedConfig,
                'urlBaseUri' => $this->stringConfig('router.url_base_uri'),
            ],
            preGlobal: $this->middleware->preGlobal(),
            postGlobal: $this->middleware->postGlobal(),
            errorHandler: $errorHandler,
        );
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \RuntimeException
     */
    public function router(): Registrar
    {
        if ($this->registrar !== null) {
            Router::setInstance($this->registrar);

            return $this->registrar;
        }

        $this->routes ??= new Collection();
        $registrar = new Registrar(
            routes: $this->routes,
            autoSlashRedirect: (bool) $this->config->get('router.auto_slash_redirect', false),
            exposeUrlServices: (bool) $this->config->get('router.expose_url_services', false),
            signedDefaultTtl: $this->optionalInt($this->config->get('router.signed_urls.default_ttl')),
            signedUrlConfig: $this->signedUrlConfig(),
            urlBaseUri: $this->stringConfig('router.url_base_uri'),
        );
        $this->registrar = $registrar;

        Router::setInstance($registrar);
        if ($this->kernel === null) {
            $this->bindUrlServices();
        }

        return $registrar;
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \RuntimeException
     */
    public function routes(): Collection
    {
        $this->router();

        return $this->routes ??= new Collection();
    }

    /** @return array<int, list<string>> */
    private function aliasesByRoute(Collection $routes): array
    {
        $aliases = [];

        foreach ($routes->aliasIndex() as $name => $tuple) {
            unset($tuple);

            $route = $routes->findByName($name);
            if (!$route instanceof RouteInterface) {
                continue;
            }

            $primaryName = $route->getName();
            if ($primaryName === null || $primaryName === '' || $primaryName === $name) {
                continue;
            }

            $aliases[spl_object_id($route)][] = $name;
        }

        return $aliases;
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \RuntimeException
     */
    private function bindUrlServices(): void
    {
        $callback = $this->bindUrlServicesCallback();
        if ($callback === null) {
            return;
        }

        $callback($this->routes());
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    private function bindUrlServicesCallback(): ?\Closure
    {
        $baseUri = $this->stringConfig('router.url_base_uri');
        $signedConfig = $this->signedUrlConfig();
        $defaultTtl = $this->optionalInt($this->config->get('router.signed_urls.default_ttl'));
        $shouldBind = (bool) $this->config->get('router.expose_url_services', false)
            || $baseUri !== ''
            || $signedConfig !== null;

        if (!$shouldBind) {
            return null;
        }

        return static function (Collection $routes) use ($defaultTtl, $signedConfig, $baseUri): void {
            Router::bindUrlServices(
                routes: $routes,
                defaultTtl: $defaultTtl,
                signedUrlConfig: $signedConfig,
                baseUri: $baseUri,
            );
        };
    }

    private function matcher(): MatcherInterface
    {
        return match (strtolower($this->stringConfig('router.matcher', 'fused'))) {
            'generated' => GeneratedMatcher::make(),
            'sharded' => ShardedMatcher::make(),
            default => FusedMatcher::make(),
        };
    }

    private function optionalInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && $value !== ''
            ? (int) $value
            : null;
    }

    /**
     * @param list<string> $aliases
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function replayRoute(Registrar $registrar, RouteInterface $route, array $aliases): void
    {
        $register = function (Registrar $target) use ($route, $aliases): void {
            $method = strtolower($route->getMethod());
            $options = [];

            if ($route->getMiddlewares() !== []) {
                $options['middleware'] = $route->getMiddlewares();
            }

            if ($route->getName() !== null && $route->getName() !== '') {
                $options['name'] = $route->getName();
            }

            if ($aliases !== []) {
                $options['aliases'] = $aliases;
            }

            $target->{$method}(
                $route->getPath(),
                $route->getHandler(),
                $options !== [] ? $options : null,
            );
        };

        $domain = $route->getDomain();
        if ($domain !== null && $domain !== '') {
            $registrar->group(
                domain: $domain,
                callback: static fn() => $register($registrar),
            );

            return;
        }

        $register($registrar);
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    private function signedUrlConfig(): ?SignedUrlConfig
    {
        return new SignedUrlKeyResolver($this->config)->resolve();
    }

    private function stringConfig(string $key, string $default = ''): string
    {
        $value = $this->config->get($key, $default);

        return is_string($value)
            ? $value
            : $default;
    }
}
