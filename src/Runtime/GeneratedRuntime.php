<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Runtime;

use Infocyph\Foundation\Application\Application;
use Infocyph\Foundation\Application\RuntimeMode;
use Infocyph\Foundation\Application\ServiceProviderInterface;
use Infocyph\Foundation\Application\ServiceRegistry;
use Infocyph\Foundation\Bootstrap\Bootstrapper;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Container\DevelopmentRuntimeBindings;
use Infocyph\Foundation\Container\FoundationGraph;
use Infocyph\InterMix\DI\Build\StaticRuntimeGenerator;
use Infocyph\InterMix\DI\ProductionContainer;

/**
 * One generated CLI, worker, or scheduler runtime reused for its process lifetime.
 *
 * @api
 */
final readonly class GeneratedRuntime
{
    /** @param array<string,mixed> $metadata */
    private function __construct(
        public RuntimeMode $runtimeMode,
        public ProductionContainer $container,
        public Application $application,
        public array $metadata,
    ) {}

    /**
     * @param array<string,mixed> $config
     * @param array<int|string,mixed> $capabilities Must match the compile-time topology.
     * @throws \InvalidArgumentException
     * @throws \Exception
     * @throws \LogicException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     * @throws \Throwable
     */
    public static function load(
        array $config,
        RuntimeMode $runtime,
        string $artifactPath,
        array $capabilities = [],
    ): self {
        return self::bootValidated($config, $runtime, $artifactPath, $capabilities);
    }

    /**
     * Load from an already-normalized compiled release config without source discovery.
     *
     * @param array<int|string,mixed> $capabilities Must match the compile-time topology.
     * @throws \InvalidArgumentException
     * @throws \Exception
     * @throws \LogicException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     * @throws \Throwable
     */
    public static function loadCompiled(
        ConfigRepository $config,
        RuntimeMode $runtime,
        string $artifactPath,
        array $capabilities = [],
    ): self {
        if (!$config->isCompiled()) {
            throw new \InvalidArgumentException('Generated runtime compiled config must be marked compiled.');
        }

        return self::bootValidated($config, $runtime, $artifactPath, $capabilities);
    }

    /**
     * Trusted loading is valid only when both identities originate outside the
     * writable release directory (normally a trusted Foundation generation manifest).
     * This path deliberately does not rebuild the Foundation source graph.
     *
     * @param array<string,mixed> $config Used only to resolve a relative artifact path.
     * @param array<int|string,mixed> $capabilities
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    public static function loadPrevalidated(
        array $config,
        RuntimeMode $runtime,
        string $artifactPath,
        string $trustedMetadataSha256,
        string $trustedIntermixDigest,
        array $capabilities = [],
        ?string $expectedEnvironment = null,
        ?string $expectedConfigFingerprint = null,
    ): self {
        if ($runtime === RuntimeMode::Web) {
            throw new \InvalidArgumentException('Web production runtime must use the coordinated Webrick release loader.');
        }

        $trustedMetadataSha256 = strtolower(trim($trustedMetadataSha256));
        $trustedIntermixDigest = strtolower(trim($trustedIntermixDigest));
        if (preg_match('/^[a-f0-9]{64}$/D', $trustedMetadataSha256) !== 1
            || preg_match('/^[a-f0-9]{32}$/D', $trustedIntermixDigest) !== 1
        ) {
            throw new \InvalidArgumentException('Trusted generated-runtime identity is invalid.');
        }

        $artifactPath = self::resolvePrevalidatedPath($config, $artifactPath);
        $metadata = GeneratedRuntimeMetadata::read($artifactPath, $trustedMetadataSha256);
        self::assertReleaseMetadata($metadata, $expectedEnvironment, $expectedConfigFingerprint);
        GeneratedRuntimeMetadata::assertPrevalidatedIdentity(
            $metadata,
            $runtime,
            $capabilities,
            $trustedIntermixDigest,
        );

        return self::finishBoot(
            $runtime,
            self::loadArtifact($artifactPath, $trustedIntermixDigest),
            self::providerRegistry($metadata),
            new Bootstrapper(),
            $metadata,
        );
    }

    /**
     * Load one immutable Foundation release without rebuilding its source graph.
     * The generated artifact is still fully hash-validated by InterMix.
     *
     * @param array<int|string,mixed> $capabilities
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    public static function loadRelease(
        RuntimeMode $runtime,
        string $artifactPath,
        string $expectedEnvironment,
        string $expectedConfigFingerprint,
        string $expectedIntermixDigest,
        array $capabilities = [],
    ): self {
        if ($runtime === RuntimeMode::Web) {
            throw new \InvalidArgumentException('Web production runtime must use the coordinated Webrick release loader.');
        }

        $metadata = GeneratedRuntimeMetadata::read($artifactPath);
        self::assertReleaseMetadata($metadata, $expectedEnvironment, $expectedConfigFingerprint);
        GeneratedRuntimeMetadata::assertPrevalidatedIdentity(
            $metadata,
            $runtime,
            $capabilities,
            $expectedIntermixDigest,
        );

        return self::finishBoot(
            $runtime,
            new StaticRuntimeGenerator()->load($artifactPath),
            self::providerRegistry($metadata),
            new Bootstrapper(),
            $metadata,
        );
    }

    /**
     * @param array<string,mixed> $metadata
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private static function assertReleaseMetadata(
        array $metadata,
        ?string $expectedEnvironment,
        ?string $expectedConfigFingerprint,
    ): void {
        if ($expectedEnvironment !== null && ($metadata['environment'] ?? null) !== $expectedEnvironment) {
            throw new \RuntimeException('Foundation generated runtime environment does not match the release generation.');
        }
        if ($expectedConfigFingerprint === null) {
            return;
        }

        $expectedConfigFingerprint = strtolower(trim($expectedConfigFingerprint));
        if (preg_match('/^[a-f0-9]{32}$/D', $expectedConfigFingerprint) !== 1) {
            throw new \InvalidArgumentException('Expected generated-runtime config fingerprint is invalid.');
        }
        $actual = $metadata['config_fingerprint'] ?? null;
        if (!is_string($actual) || !hash_equals($expectedConfigFingerprint, $actual)) {
            throw new \RuntimeException('Foundation generated runtime config identity does not match the release generation.');
        }
    }

    /**
     * @param array<string,mixed>|ConfigRepository $config
     * @param array<int|string,mixed> $capabilities
     * @throws \InvalidArgumentException
     * @throws \Exception
     * @throws \LogicException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     * @throws \Throwable
     */
    private static function bootValidated(
        array|ConfigRepository $config,
        RuntimeMode $runtime,
        string $artifactPath,
        array $capabilities,
    ): self {
        if ($runtime === RuntimeMode::Web) {
            throw new \InvalidArgumentException('Web production runtime must use the coordinated Webrick release loader.');
        }

        $graph = new NonWebGraphFactory()->compose($config, $runtime, $capabilities);

        $artifactPath = GeneratedRuntimeMetadata::resolvePath($graph->application, $artifactPath);
        $metadata = GeneratedRuntimeMetadata::read($artifactPath);
        GeneratedRuntimeMetadata::assertMatches($metadata, $graph);

        $builder = FoundationGraph::compose($graph->context);
        $graph->bootstrapper->contribute($builder, $graph->context, $graph->providers);
        DevelopmentRuntimeBindings::remove($builder);
        $container = $builder->production($artifactPath);

        return self::finishBoot(
            $runtime,
            $container,
            $graph->providers,
            $graph->bootstrapper,
            $metadata,
        );
    }

    /**
     * @param array<string,mixed> $metadata
     * @throws \LogicException
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \RuntimeException
     */
    private static function finishBoot(
        RuntimeMode $runtime,
        ProductionContainer $container,
        ServiceRegistry $providers,
        Bootstrapper $bootstrapper,
        array $metadata,
    ): self {
        $runtimeConfig = $container->get(ConfigRepository::class);
        if (!$runtimeConfig instanceof ConfigRepository) {
            throw new \LogicException('Generated Foundation runtime did not produce a ConfigRepository.');
        }

        $application = new Application(
            config: $runtimeConfig,
            container: $container,
            providers: $providers,
            bootstrapper: $bootstrapper,
            runtimeMode: $runtime,
        );
        $application->boot();

        return new self($runtime, $container, $application, $metadata);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    private static function loadArtifact(string $artifactPath, string $trustedIntermixDigest): ProductionContainer
    {
        return new StaticRuntimeGenerator()->loadPrevalidated(
            $artifactPath,
            $trustedIntermixDigest,
        );
    }

    /**
     * @param array<string,mixed> $metadata
     * @throws \UnexpectedValueException
     * @throws \LogicException
     */
    private static function providerRegistry(array $metadata): ServiceRegistry
    {
        $classes = $metadata['provider_boot_order'] ?? null;
        if (!is_array($classes) || !array_is_list($classes)) {
            throw new \UnexpectedValueException(
                'Foundation generated runtime metadata has no deterministic provider boot order.',
            );
        }

        $registry = new ServiceRegistry();
        foreach ($classes as $provider) {
            if (!is_string($provider)
                || $provider === ''
                || !class_exists($provider)
                || !is_a($provider, ServiceProviderInterface::class, true)
            ) {
                throw new \UnexpectedValueException(
                    'Foundation generated runtime metadata contains an invalid service provider.',
                );
            }

            $registry->add(new $provider());
        }

        return $registry;
    }

    /**
     * @param array<string,mixed> $config
     * @throws \InvalidArgumentException
     */
    private static function resolvePrevalidatedPath(array $config, string $path): string
    {
        if ($path === '') {
            throw new \InvalidArgumentException('Generated runtime artifact path must not be empty.');
        }
        if (preg_match('/^(?:[A-Z]:[\\\\\/]|\\\\\\\\|\/)/i', $path) === 1) {
            return $path;
        }

        $app = is_array($config['app'] ?? null) ? $config['app'] : [];
        $basePath = $app['base_path'] ?? $config['base_path'] ?? null;
        if (!is_string($basePath) || $basePath === '') {
            $basePath = getcwd() ?: dirname(__DIR__, 2);
        }

        return rtrim($basePath, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . ltrim($path, DIRECTORY_SEPARATOR);
    }
}
