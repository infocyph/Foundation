<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Tests\Unit\Application;

use Infocyph\Foundation\Application\Application;
use Infocyph\Foundation\Application\FoundationBuildContext;
use Infocyph\Foundation\Application\RuntimeMode;

use Infocyph\Foundation\Application\ServiceRegistry;
use Infocyph\Foundation\Bootstrap\Bootstrapper;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Container\DevelopmentRuntimeBindings;
use Infocyph\Foundation\Container\FoundationGraph;
use Infocyph\InterMix\DI\Container;
use LogicException;
use Psr\Container\ContainerInterface;
use RuntimeException;
use stdClass;

it('keeps generated production resolution behind the runtime-neutral application facade', function (): void {
    $context = FoundationBuildContext::fromConfig(
        new ConfigRepository([
            'app' => [
                'env' => 'production',
                'container' => ['lazy_loading' => false],
            ],
        ]),
        RuntimeMode::Cli,
    );
    $builder = FoundationGraph::compose($context);
    $artifact = tempnam(sys_get_temp_dir(), 'foundation-app-runtime-');
    if ($artifact === false) {
        throw new RuntimeException('Unable to allocate a temporary InterMix artifact path.');
    }

    try {
        $builder->validate(strict: true);
        $builder->compile($artifact);
        $runtime = $builder->production($artifact);
        $config = $runtime->get(ConfigRepository::class);
        if (!$config instanceof ConfigRepository) {
            throw new RuntimeException('Generated runtime did not resolve ConfigRepository.');
        }

        $app = new Application(
            config: $config,
            container: $runtime,
            providers: new ServiceRegistry(),
            bootstrapper: new Bootstrapper(),
            runtimeMode: RuntimeMode::Cli,
        );

        expect($app->runtime())->toBe($runtime)
            ->and($app->make(RuntimeMode::class))->toBe(RuntimeMode::Cli)
            ->and($app->has(RuntimeMode::class))->toBeTrue();

        expect(fn() => $app->container())
            ->toThrow(LogicException::class, 'mutable InterMix development container is unavailable');
    } finally {
        foreach ([$artifact, $artifact . '.meta.json'] as $path) {
            if (is_file($path) && !unlink($path)) {
                throw new RuntimeException('Unable to remove a temporary InterMix artifact file.');
            }
        }
    }
});

it('coordinates through the PSR container contract without requiring an InterMix runtime type', function (): void {
    $service = new stdClass();
    $runtime = new class ($service) implements ContainerInterface {
        public function __construct(private readonly object $service) {}
        /**
         * @throws \RuntimeException
         */

        #[\Override]
        public function get(string $id): mixed
        {
            if ($id === $this->service::class) {
                return $this->service;
            }

            throw new RuntimeException(sprintf('Unknown service "%s".', $id));
        }

        #[\Override]
        public function has(string $id): bool
        {
            return $id === $this->service::class;
        }
    };
    $config = new ConfigRepository(['app' => ['env' => 'testing']]);
    $app = new Application(
        config: $config,
        container: $runtime,
        providers: new ServiceRegistry(),
        bootstrapper: new Bootstrapper(),
        runtimeMode: RuntimeMode::Cli,
    );

    expect($app->runtime())->toBe($runtime)
        ->and($app->make($service::class))->toBe($service)
        ->and($app->has($service::class))->toBeTrue();

    expect(fn() => $app->container())
        ->toThrow(LogicException::class, 'mutable InterMix development container is unavailable');
});

it('registers development identities before materialization and attaches the application once', function (): void {
    $context = FoundationBuildContext::fromConfig(
        new ConfigRepository(['app' => ['env' => 'testing']]),
        RuntimeMode::Cli,
    );
    $builder = FoundationGraph::compose($context);
    $bindings = DevelopmentRuntimeBindings::register($builder);

    expect($builder->definitionGraph()->hasDefinition(Application::class))->toBeTrue()
        ->and($builder->definitionGraph()->hasDefinition(Container::class))->toBeTrue();

    $container = $builder->build();
    $config = $container->get(ConfigRepository::class);
    if (!$config instanceof ConfigRepository) {
        throw new RuntimeException('Development graph did not resolve ConfigRepository.');
    }

    $app = new Application(
        config: $config,
        container: $container,
        providers: new ServiceRegistry(),
        bootstrapper: new Bootstrapper(),
        runtimeMode: RuntimeMode::Cli,
    );
    $bindings->attach($app);

    expect($container->get(Application::class))->toBe($app)
        ->and($container->get(Container::class))->toBe($container)
        ->and(fn() => $bindings->attach($app))
        ->toThrow(LogicException::class, 'already attached');
});

it('rejects associative provider groups rather than treating them as ordered lists', function (): void {
    $root = sys_get_temp_dir() . '/foundation-provider-list-' . bin2hex(random_bytes(8));
    mkdir($root . '/bootstrap', 0700, true);
    try {
        file_put_contents($root . '/bootstrap/providers.php', "<?php return ['common' => ['named' => 'missing']];");
        $loader = new \Infocyph\Foundation\Application\ProviderFileLoader(
            new \Infocyph\Foundation\Filesystem\PathManager($root),
        );
        expect(fn() => $loader->groups())->toThrow(
            \Infocyph\Foundation\Exception\BootstrapException::class,
            'must be a provider list',
        );
    } finally {
        new \Symfony\Component\Filesystem\Filesystem()->remove($root);
    }
});
