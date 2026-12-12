<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Routing;

use Infocyph\Foundation\Application\FoundationBuildContext;
use Infocyph\Foundation\Config\ConfigExportValidator;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Exception\ConfigurationException;
use Infocyph\Foundation\Filesystem\PathManager;
use Infocyph\Foundation\Support\ValueNormalizer;
use Infocyph\Webrick\Router\Dispatch\RuntimeMiddlewareDescriptor;
use Infocyph\Webrick\Router\Matching\FusedMatcher;
use Infocyph\Webrick\Router\Matching\GeneratedMatcher;
use Infocyph\Webrick\Router\Matching\MatcherInterface;
use Infocyph\Webrick\Router\Matching\ShardedMatcher;
use Infocyph\Webrick\Router\Url\SignedUrlConfig;

/** Immutable release/runtime settings derived from normalized Foundation config. */
final readonly class WebReleaseConfiguration
{
    private const array BUILT_IN_ALIASES = [
        'signed' => 'verify_signed_url',
        'throttle' => 'throttle',
    ];

    private const array MAINTENANCE_RESOLVER = [RouteMiddlewareRuntimeResolver::class, 'maintenance'];

    public function __construct(
        private FoundationBuildContext $context,
        private ConfigRepository $repository,
        private ?PathManager $paths = null,
    ) {}

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     */
    public function assertArtifactSafeMiddleware(): void
    {
        $aliases = $this->config()->get('router.middleware.aliases', []);
        $pre = $this->config()->get('router.middleware.globals.pre', []);
        $post = $this->config()->get('router.middleware.globals.post', []);

        if (!$this->artifactSafeAliases($aliases)
            || !is_array($pre)
            || $pre !== []
            || !is_array($post)
            || $post !== []
        ) {
            throw new ConfigurationException(
                'Configured Webrick aliases/global middleware are not yet eligible for Foundation compiled releases; '
                . 'use Foundation built-in route aliases until their artifact-safe resolver bridge is enabled.',
            );
        }
    }

    /**
     * @throws \RuntimeException
     */
    public function configFingerprint(): string
    {
        $config = $this->context->config;
        ConfigExportValidator::assertExportable($config);

        return hash('xxh128', serialize($this->canonicalize($config)));
    }

    public function debug(): bool
    {
        return ValueNormalizer::bool($this->config()->get('app.debug'), false);
    }

    public function environment(): string
    {
        return $this->context->environment ?? 'production';
    }

    public function maintenanceMiddlewareEnabled(): bool
    {
        return ValueNormalizer::bool(
            $this->config()->get('operations.maintenance.web.enabled', false),
            false,
        );
    }

    public function matcher(?string $cacheLocation = null): MatcherInterface
    {
        $matcher = match ($this->matcherName()) {
            'generated' => GeneratedMatcher::make(),
            'sharded' => ShardedMatcher::make(),
            default => FusedMatcher::make(),
        };

        if ($cacheLocation !== null) {
            $matcher->enableCache($cacheLocation)->verifyCacheOnLoad();
        }

        return $matcher;
    }

    public function matcherName(): string
    {
        return match (strtolower($this->string('router.matcher', 'fused'))) {
            'generated' => 'generated',
            'sharded' => 'sharded',
            default => 'fused',
        };
    }

    /** @return list<mixed> */
    public function preGlobal(): array
    {
        return $this->maintenanceMiddlewareEnabled()
            ? [new RuntimeMiddlewareDescriptor(self::MAINTENANCE_RESOLVER)]
            : [];
    }

    /** @return array<string, mixed> */
    public function registrarOptions(): array
    {
        return [
            'autoSlashRedirect' => ValueNormalizer::bool($this->config()->get('router.auto_slash_redirect'), false),
            'exposeUrlServices' => ValueNormalizer::bool($this->config()->get('router.expose_url_services'), false),
            // Signing material is runtime-only. Webrick still receives its native
            // SignedUrlConfig when the compiled kernel boots, never in artifacts.
            'signKey' => null,
            'signedDefaultTtl' => $this->signedDefaultTtl(),
            'signedUrlConfig' => new SignedUrlKeyResolver($this->config())->artifactOptions(),
            'urlBaseUri' => $this->urlBaseUri(),
        ];
    }

    /**
     * @throws \InvalidArgumentException
     */
    public function resolvePath(string $path): string
    {
        if ($path === '') {
            throw new \InvalidArgumentException('Web release artifact path must not be empty.');
        }
        if (preg_match('/^(?:[A-Z]:[\\\\\\/]|\\\\\\\\|\/)/i', $path) === 1) {
            return $path;
        }

        $basePath = $this->config()->get('app.base_path');
        $basePath = is_string($basePath) && $basePath !== ''
            ? rtrim($basePath, DIRECTORY_SEPARATOR)
            : (getcwd() ?: dirname(__DIR__, 2));

        return ($this->paths ?? new PathManager($basePath))->base($path);
    }

    public function signedDefaultTtl(): ?int
    {
        $value = $this->config()->get('router.signed_urls.default_ttl');

        return is_int($value) ? $value : (is_string($value) && $value !== '' ? (int) $value : null);
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    public function signedUrlConfig(): ?SignedUrlConfig
    {
        return new SignedUrlKeyResolver($this->config())->resolve();
    }

    public function signKey(): null
    {
        return null;
    }

    public function urlBaseUri(): string
    {
        return $this->string('router.url_base_uri');
    }

    private function artifactSafeAliases(mixed $aliases): bool
    {
        if (!is_array($aliases) || $aliases === []) {
            return is_array($aliases);
        }

        $expected = self::BUILT_IN_ALIASES;
        ksort($aliases, SORT_STRING);
        ksort($expected, SORT_STRING);

        return $aliases === $expected;
    }

    private function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map($this->canonicalize(...), $value);
        }

        ksort($value, SORT_STRING);
        foreach ($value as $key => $entry) {
            $value[$key] = $this->canonicalize($entry);
        }

        return $value;
    }

    private function config(): ConfigRepository
    {
        return $this->repository;
    }

    private function string(string $key, string $default = ''): string
    {
        $value = $this->config()->get($key, $default);

        return is_string($value) ? $value : $default;
    }
}
