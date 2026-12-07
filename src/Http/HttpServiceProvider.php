<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Http;

use Infocyph\Foundation\Application\FoundationBuildContext;
use Infocyph\Foundation\Application\ServiceProvider;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Filesystem\PathManager;
use Infocyph\Foundation\Http\Response\AuthExceptionMapper;
use Infocyph\Foundation\Http\Response\AuthResponseFactory;
use Infocyph\Foundation\Http\Response\ExceptionRenderer;
use Infocyph\Foundation\Http\Response\ValidationExceptionMapper;
use Infocyph\Foundation\Operations\MaintenanceManager;
use Infocyph\Foundation\Operations\MaintenanceRuntimeState;
use Infocyph\Foundation\Routing\WebrickRouterFactory;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\ServiceReference;
use Infocyph\Webrick\Router\Kernel\ErrorHandler;
use Infocyph\Webrick\Router\Kernel\RouterKernel;
use Psr\Container\ContainerInterface;

/**
 * Built-in application service provider selected through Foundation composition.
 *
 * @api
 */
final class HttpServiceProvider extends ServiceProvider
{
    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    #[\Override]
    public function contribute(ContainerBuilder $builder, FoundationBuildContext $context): void
    {
        $appConfig = is_array($context->config['app'] ?? null) ? $context->config['app'] : [];
        $operations = is_array($context->config['operations'] ?? null) ? $context->config['operations'] : [];
        $maintenance = is_array($operations['maintenance'] ?? null) ? $operations['maintenance'] : [];
        $refreshMilliseconds = $this->nonNegativeInt($maintenance['refresh_milliseconds'] ?? null, 1000);
        $retryAfter = $this->nonNegativeInt($maintenance['retry_after'] ?? null, 3600);

        $builder->factory(AuthResponseFactory::class, FactoryDefinition::construct(AuthResponseFactory::class));
        $builder->factory(AuthExceptionMapper::class, FactoryDefinition::construct(
            AuthExceptionMapper::class,
            [new ServiceReference(AuthResponseFactory::class)],
        ));
        $builder->factory(ValidationExceptionMapper::class, FactoryDefinition::construct(
            ValidationExceptionMapper::class,
        ));
        $builder->factory(ExceptionRenderer::class, FactoryDefinition::construct(
            ExceptionRenderer::class,
            [
                new ServiceReference(AuthExceptionMapper::class),
                new ServiceReference(ValidationExceptionMapper::class),
            ],
        ));

        $builder->factory(MaintenanceManager::class, FactoryDefinition::construct(
            MaintenanceManager::class,
            [
                new ServiceReference(ConfigRepository::class),
                new ServiceReference(PathManager::class),
                new ServiceReference(ContainerInterface::class),
            ],
        ));
        $builder->factory(MaintenanceRuntimeState::class, FactoryDefinition::construct(
            MaintenanceRuntimeState::class,
            [
                new ServiceReference(MaintenanceManager::class),
                $refreshMilliseconds,
                $retryAfter,
            ],
        ));

        // Error-handler and live RouterKernel ownership remain development/embedded-only.
        // Production web execution uses the compiled Webrick release runtime.
        $builder->factory(ErrorHandler::class, FactoryDefinition::staticFactory(
            HttpRuntimeFactory::class,
            'errorHandler',
            [new ServiceReference(ContainerInterface::class), ($appConfig['debug'] ?? false) === true],
        ));
        $builder->factory(RouterKernel::class, FactoryDefinition::staticFactory(
            HttpRuntimeFactory::class,
            'routerKernel',
            [new ServiceReference(WebrickRouterFactory::class), new ServiceReference(ErrorHandler::class)],
        ));
        $builder->factory(HttpKernel::class, FactoryDefinition::construct(
            HttpKernel::class,
            [new ServiceReference(RouterKernel::class)],
        ));

        $builder->alias('foundation.http', HttpKernel::class);
    }

    private function nonNegativeInt(mixed $value, int $default): int
    {
        if (is_int($value)) {
            return max(0, $value);
        }
        if (is_string($value) && preg_match('/^\d+$/D', $value) === 1) {
            return (int) $value;
        }

        return $default;
    }
}
