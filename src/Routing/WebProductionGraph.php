<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Routing;

use Infocyph\Foundation\Container\DevelopmentRuntimeBindings;
use Infocyph\Foundation\Http\HttpKernel;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\Webrick\Router\Definition\Registrar;
use Infocyph\Webrick\Router\Kernel\ErrorHandler;
use Infocyph\Webrick\Router\Kernel\RouterKernel;
use Infocyph\Webrick\Router\Route\Collection;

/** Finalizes the web graph after route discovery and before production compilation/load. */
final class WebProductionGraph
{
    /** @var list<string> */
    private const array DEVELOPMENT_ONLY = [
        WebrickMiddlewareFactory::class,
        RouteMiddlewareRegistrar::class,
        WebrickRouterFactory::class,
        Registrar::class,
        Collection::class,
        RouteFileLoader::class,
        RoutePresetRegistrar::class,
        OAuthRouteRegistrar::class,
        ErrorHandler::class,
        RouterKernel::class,
        HttpKernel::class,
        'foundation.router',
        'foundation.http',
    ];

    /**
     * @param array<string, bool> $capabilities
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     */
    public function prepare(ContainerBuilder $builder, array $capabilities = []): void
    {
        DevelopmentRuntimeBindings::remove($builder);
        foreach (self::DEVELOPMENT_ONLY as $id) {
            $builder->unbind($id);
        }
        $builder->value('foundation.web.capabilities', $capabilities);
    }
}
