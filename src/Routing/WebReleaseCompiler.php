<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Routing;

use Infocyph\Foundation\Bootstrap\Bootstrapper;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Container\FoundationGraph;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Router\Build\ReleaseCompiler as WebrickReleaseCompiler;
use Infocyph\Webrick\Router\Build\RouterArtifactLoader;
use Infocyph\Webrick\Router\Definition\Registrar;
use Infocyph\Webrick\Router\Matching\FusedMatcher;
use Infocyph\Webrick\Router\Matching\GeneratedMatcher;
use Infocyph\Webrick\Router\Matching\MatcherInterface;
use Infocyph\Webrick\Router\Matching\ShardedMatcher;

/** Coordinates the Foundation web graph through Webrick's single release compiler. */
final readonly class WebReleaseCompiler
{
    public function __construct(
        private WebGraphFactory $graphs = new WebGraphFactory(),
        private WebrickReleaseCompiler $compiler = new WebrickReleaseCompiler(),
    ) {}

    /**
     * @param array<string, mixed>|ConfigRepository $config
     * @param array<int|string, mixed> $capabilities Explicit production capability topology; [] is minimal.
     * @return array{release_runtime_manifest_sha256:string,foundation_matcher_cache_path:?string,foundation_capabilities:array<string,bool>,foundation_config:array<string,mixed>,...}
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     * @throws \Exception
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    public function compile(
        array|ConfigRepository $config,
        string $intermixPath,
        string $routerPath,
        string $releaseManifestPath,
        array $capabilities = [],
    ): array {
        $graph = $this->graphs->compose($config, $capabilities);
        $builder = FoundationGraph::compose($graph->context);
        new Bootstrapper()->contribute($builder, $graph->context, $graph->providers);
        new WebProductionGraph()->prepare($builder, $graph->context->capabilities);
        // Webrick's native release compiler registers its own scoped Request input.
        // Remove Foundation's development declaration before that single registration.
        $builder->unbind(Request::class);
        $settings = new WebReleaseConfiguration($graph->context, $graph->config, $graph->application->paths());
        $settings->assertArtifactSafeMiddleware();

        $intermixPath = $settings->resolvePath($intermixPath);
        $routerPath = $settings->resolvePath($routerPath);
        $releaseManifestPath = $settings->resolvePath($releaseManifestPath);
        $this->prepareOutputDirectories([$intermixPath, $routerPath, $releaseManifestPath]);

        $release = $this->compiler->compile(
            builder: $builder,
            register: static function (Registrar $registrar) use ($graph): void {
                $graph->application->make(RouteFileLoader::class)->loadForRelease($registrar);
            },
            environment: $settings->environment(),
            configFingerprint: $settings->configFingerprint(),
            intermixPath: $intermixPath,
            routerPath: $routerPath,
            releaseManifestPath: $releaseManifestPath,
            registrarOptions: $settings->registrarOptions(),
            preGlobal: $settings->preGlobal(),
            postGlobal: [],
            preGlobalTags: [],
            postGlobalTags: [],
        );
        $this->assertNoSkippedDefinitions($release);
        // Native validation rejects runtime hooks or services requiring a source graph.
        $intermix = $release['intermix'] ?? null;
        if (!is_array($intermix) || !is_string($intermix['graph'] ?? null)) {
            throw new \UnexpectedValueException('Foundation web release is missing the InterMix graph identity.');
        }
        ContainerBuilder::loadProductionArtifact($intermixPath, $intermix['graph'], $settings->environment());
        $matcherCachePath = $this->compileMatcherCache($settings, $routerPath);

        $runtimeManifestPath = WebrickReleaseCompiler::runtimeManifestPath($releaseManifestPath);
        $runtimeManifestSha256 = hash_file('sha256', $runtimeManifestPath);
        if (!is_string($runtimeManifestSha256)) {
            throw new \RuntimeException('Unable to fingerprint the compiled Foundation web release manifest.');
        }

        // Returned to trusted deployment tooling, never written into the Webrick
        // manifest whose exact runtime representation it authenticates.
        $release['release_runtime_manifest_sha256'] = $runtimeManifestSha256;
        $release['foundation_matcher_cache_path'] = $matcherCachePath;
        $release['foundation_capabilities'] = $graph->context->capabilities;
        $release['foundation_config'] = $graph->context->config;

        return $release;
    }

    /**
     * @param array<string, mixed> $release
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    private function assertNoSkippedDefinitions(array $release): void
    {
        $intermix = $release['intermix'] ?? null;
        $skipped = is_array($intermix) ? ($intermix['skipped'] ?? null) : null;
        if (!is_array($skipped)) {
            throw new \UnexpectedValueException('Foundation web release is missing the InterMix skipped-definition report.');
        }
        $details = [];
        foreach ($skipped as $id => $reason) {
            $details[] = sprintf(
                '%s: %s',
                is_string($id) ? $id : (string) $id,
                is_string($reason) ? $reason : 'unknown static-compilation failure',
            );
        }

        if ($details === []) {
            return;
        }

        throw new \RuntimeException(
            'Foundation web release contains definitions that were not statically compiled: '
            . implode('; ', $details),
        );
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function compileMatcherCache(WebReleaseConfiguration $settings, string $routerPath): ?string
    {
        $cachePath = match ($settings->matcherName()) {
            'generated' => dirname($routerPath) . DIRECTORY_SEPARATOR . 'router-cache' . DIRECTORY_SEPARATOR . 'generated.php',
            'sharded' => dirname($routerPath) . DIRECTORY_SEPARATOR . 'router-shards',
            default => dirname($routerPath) . DIRECTORY_SEPARATOR . 'router-cache' . DIRECTORY_SEPARATOR . 'fused.php',
        };
        $artifact = new RouterArtifactLoader()->load(
            $routerPath,
            $settings->environment(),
            $settings->configFingerprint(),
        );
        $routes = $artifact->routes();
        if ($routes === []) {
            return null;
        }

        $matcher = $this->writableMatcher($settings->matcherName(), $cachePath);

        foreach ($routes as $route) {
            $matcher->add($route);
        }
        $matcher->finalize();

        $reader = $settings->matcher($cachePath);
        if (!$reader->canBootFromCache()) {
            throw new \RuntimeException(sprintf(
                'Webrick %s route cache was not published atomically.',
                $settings->matcherName(),
            ));
        }
        $reader->finalize();
        $reader->middlewareRequirements();

        return $cachePath;
    }

    /**
     * @param list<string> $paths
     * @throws \RuntimeException
     */
    private function prepareOutputDirectories(array $paths): void
    {
        foreach ($paths as $path) {
            $directory = dirname($path);
            if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
                throw new \RuntimeException(sprintf('Unable to create private web release directory "%s".', $directory));
            }
        }
    }

    private function writableMatcher(string $name, string $cachePath): MatcherInterface
    {
        return match ($name) {
            'generated' => GeneratedMatcher::make()
                ->enableCache($cachePath)
                ->enableCacheWrite()
                ->verifyCacheOnLoad(),
            'sharded' => ShardedMatcher::make()
                ->enableCache($cachePath)
                ->enableCacheWrite()
                ->verifyCacheOnLoad(),
            default => FusedMatcher::make()
                ->enableCache($cachePath)
                ->enableCacheWrite()
                ->verifyCacheOnLoad(),
        };
    }
}
