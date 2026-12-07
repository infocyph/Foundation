<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Release;

use Infocyph\Foundation\Application\Application;
use Infocyph\Foundation\Application\RuntimeMode;
use Infocyph\Foundation\Routing\WebReleaseRuntime;
use Infocyph\Runwire\Runtime\RuntimeApplicationFactoryInterface;
use Infocyph\Runwire\Runtime\RuntimeApplicationInterface;
use Infocyph\Runwire\RuntimeContext;
use Infocyph\Webrick\Runtime\Http\RuntimeAdapterInterface;

/** External deployment input selecting one trusted active Foundation generation. */
final readonly class FoundationReleaseBootstrap implements RuntimeApplicationFactoryInterface
{
    public const string MANIFEST_SHA256_ENV = 'INFOCYPH_FOUNDATION_RELEASE_MANIFEST_SHA256';

    public const string RELEASE_ROOT_ENV = 'INFOCYPH_FOUNDATION_RELEASE_ROOT';

    /**
     * @throws \InvalidArgumentException
     */
    public function __construct(
        public string $releaseRoot,
        public string $trustedFoundationManifestSha256,
    ) {
        ReleasePath::assertLocal($releaseRoot);
        if (preg_match('/^[a-f0-9]{64}$/D', strtolower(trim($trustedFoundationManifestSha256))) !== 1) {
            throw new \InvalidArgumentException('Trusted Foundation generation manifest SHA-256 is invalid.');
        }
    }

    /**
     * @param array<string,mixed> $config
     * @throws \InvalidArgumentException
     */
    public static function fromEnvironment(array $config = []): ?self
    {
        $trustedSha256 = self::environment(self::MANIFEST_SHA256_ENV);
        if ($trustedSha256 === null) {
            return null;
        }

        return new self(
            self::resolveReleaseRoot($config),
            strtolower(trim($trustedSha256)),
        );
    }

    /**
     * Authorize the release root from trusted bootstrap configuration.
     * The process environment may assert this choice but cannot redirect it.
     *
     * @param array<string,mixed> $config
     * @throws \InvalidArgumentException
     */
    public static function resolveReleaseRoot(array $config = []): string
    {
        $app = is_array($config['app'] ?? null) ? $config['app'] : [];
        $configured = $app['release_root'] ?? 'storage' . DIRECTORY_SEPARATOR . 'releases';
        if (!is_string($configured) || trim($configured) === '') {
            throw new \InvalidArgumentException('Foundation app.release_root must be a non-empty local filesystem path.');
        }
        $basePath = self::basePath($config);
        $authorized = self::resolvePath($configured, $basePath);
        $environment = self::deploymentRoot();
        if ($environment !== null && self::resolvePath($environment, $basePath) !== $authorized) {
            throw new \InvalidArgumentException('Foundation process release root does not match the authorized app.release_root.');
        }

        return $authorized;
    }

    /**
     * @throws \LogicException
     * @throws \Throwable
     */
    #[\Override]
    public function create(RuntimeContext $context): RuntimeApplicationInterface
    {
        return $this->web()->runwireApplication($context);
    }

    /**
     * @param array<string,mixed> $config
     * @throws \InvalidArgumentException
     * @throws \Throwable
     * @throws \UnexpectedValueException
     */
    public function nonWeb(array $config, RuntimeMode $runtime): Application
    {
        return new FoundationReleaseRuntime()->nonWebPrevalidated(
            $config,
            $runtime,
            $this->releaseRoot,
            $this->trustedFoundationManifestSha256,
        )->application;
    }

    /**
     * Load the trusted compiled web generation; its Webrick RuntimeServer owns
     * native request adaptation and response emission.
     *
     * @param array<string,mixed> $config
     * @throws \InvalidArgumentException
     * @throws \Throwable
     * @throws \UnexpectedValueException
     */
    public function web(
        array $config = [],
        ?RuntimeAdapterInterface $adapter = null,
    ): WebReleaseRuntime {
        return new FoundationReleaseRuntime()->webPrevalidated(
            $config,
            $this->releaseRoot,
            $this->trustedFoundationManifestSha256,
            $adapter,
        );
    }

    private static function absolute(string $path): bool
    {
        return preg_match('/^(?:[A-Z]:[\\\\\/]|\\\\\\\\|\/)/i', $path) === 1;
    }

    /** @param array<string,mixed> $config */
    private static function basePath(array $config): string
    {
        $app = is_array($config['app'] ?? null) ? $config['app'] : [];
        $basePath = $app['base_path'] ?? $config['base_path'] ?? null;
        if (!is_string($basePath) || $basePath === '') {
            $basePath = getcwd() ?: dirname(__DIR__, 2);
        }

        return rtrim($basePath, DIRECTORY_SEPARATOR);
    }

    /**
     * Read only the operator's process-local setting and validate before trimming.
     *
     * @throws \InvalidArgumentException
     */
    private static function deploymentRoot(): ?string
    {
        $root = getenv(self::RELEASE_ROOT_ENV, true);
        if (!is_string($root) || $root === '') {
            return null;
        }

        ReleasePath::assertLocal($root);
        $root = trim($root);

        return $root === '' ? null : $root;
    }

    private static function environment(string $name): ?string
    {
        // Release identity is a deployment process setting, never a request-populated
        // PHP superglobal or SAPI-provided request environment. Read only the
        // process-local deployment setting, even under FastCGI.
        $value = getenv($name, true);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function resolvePath(string $path, string $basePath): string
    {
        ReleasePath::assertLocal($path);
        if (!self::absolute($path)) {
            $path = $basePath . DIRECTORY_SEPARATOR . trim($path, DIRECTORY_SEPARATOR);
        }

        return ReleasePath::root($path);
    }
}
