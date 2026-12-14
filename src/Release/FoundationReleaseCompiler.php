<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Release;

use Infocyph\Foundation\Application\RuntimeMode;
use Infocyph\Foundation\Config\ConfigLoader;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Routing\WebReleaseCompiler;
use Infocyph\Foundation\Runtime\GeneratedRuntimeCompiler;
use Infocyph\Foundation\Runtime\GeneratedRuntimeMetadata;
use Infocyph\Foundation\Runtime\ReleaseGenerationLease;
use Infocyph\Foundation\Worker\WorkerTopology;
use Infocyph\Webrick\Router\Build\ReleaseCompiler as WebrickReleaseCompiler;

/**
 * Coordinates immutable Foundation release generations across all runtimes.
 *
 * @api
 */
final readonly class FoundationReleaseCompiler
{
    public function __construct(
        private WebReleaseCompiler $web = new WebReleaseCompiler(),
        private GeneratedRuntimeCompiler $nonWeb = new GeneratedRuntimeCompiler(),
        private ActiveGeneration $active = new ActiveGeneration(),
        private WorkerTopology $workerTopology = new WorkerTopology(),
    ) {}

    /**
     * Capability topology is explicit for every generated runtime. Omitted runtime
     * entries therefore mean a deliberately minimal optional-capability graph.
     *
     * @param array<string,mixed> $config
     * @param array<string,array<int|string,mixed>> $capabilities
     * @return array{
     *   generation:string,
     *   manifest:string,
     *   manifest_sha256:string,
     *   active_pointer:string,
     *   release:array<string,mixed>
     * }
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \Exception
     * @throws \LogicException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    public function buildAndActivate(
        array $config,
        string $releaseRoot,
        array $capabilities = [],
        ?string $generation = null,
    ): array {
        $releaseRoot = ReleasePath::root($releaseRoot);
        $generation ??= gmdate('YmdHis') . '-' . bin2hex(random_bytes(8));
        $this->assertGeneration($generation);
        $lock = FoundationReleaseBuildLock::acquire($releaseRoot);

        try {
            // Keep the release lock even if the generation directory cannot be prepared.
            [$stage, $final] = $this->generationPaths($releaseRoot, $generation);

            try {
                $manifest = $this->compileGeneration($config, $stage, $final, $generation, $capabilities);
                FoundationReleaseManifest::write($stage . '/foundation.php', $manifest);
                $this->verifyStage($stage, $manifest);
                $this->publishStage($stage, $final, $generation);
                $manifestPath = $final . '/foundation.php';
                $manifestSha256 = $this->sha256($manifestPath, 'Foundation release manifest');
                $activePointer = $this->active->activate($releaseRoot, $generation);

                return [
                    'generation' => $generation,
                    'manifest' => $manifestPath,
                    'manifest_sha256' => $manifestSha256,
                    'active_pointer' => $activePointer,
                    'release' => $manifest,
                ];
            } finally {
                // Publication moves the stage out of this path; failures leave it here.
                if (is_dir($stage)) {
                    $this->removeDirectory($stage);
                }
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Explicitly remove Foundation-owned release generations and the active pointer.
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function clear(string $releaseRoot): bool
    {
        $releaseRoot = ReleasePath::root($releaseRoot);
        $lock = FoundationReleaseBuildLock::acquire($releaseRoot);

        $leases = [];

        try {
            $generations = ReleasePath::generationsDirectory($releaseRoot);
            if (is_dir($generations)) {
                $this->acquireClearLeases($releaseRoot, $generations, $leases);
            }

            $removed = $this->active->clear($releaseRoot);
            if (is_dir($generations)) {
                $this->removeDirectory($generations);
                $removed = true;
            }

            return $removed;
        } finally {
            foreach ($leases as $lease) {
                $lease->release();
            }
            $lock->release();
        }
    }

    /**
     * Explicit housekeeping; never called from request/job hot paths.
     *
     * @return list<string>
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function prune(string $releaseRoot, int $keep = 2): array
    {
        if ($keep < 1) {
            throw new \InvalidArgumentException('Foundation release pruning must keep at least one generation.');
        }
        $releaseRoot = ReleasePath::root($releaseRoot);
        $lock = FoundationReleaseBuildLock::acquire($releaseRoot);

        try {
            $generations = ReleasePath::generationsDirectory($releaseRoot);
            if (!is_dir($generations)) {
                return [];
            }

            $active = $this->activeGenerationOrNull($releaseRoot);
            $entries = $this->generationTimes($generations);
            $retain = array_fill_keys(array_slice(array_keys($entries), 0, $keep), true);
            if ($active !== null) {
                $retain[$active] = true;
            }

            $removed = [];
            foreach (array_keys($entries) as $generation) {
                if (isset($retain[$generation])) {
                    continue;
                }
                $lease = ReleaseGenerationLease::tryExclusive($releaseRoot, $generation);
                if (!$lease instanceof ReleaseGenerationLease) {
                    continue;
                }

                try {
                    $this->removeDirectory($generations . DIRECTORY_SEPARATOR . $generation);
                    $removed[] = $generation;
                } finally {
                    $lease->release();
                }
            }

            return $removed;
        } finally {
            $lock->release();
        }
    }

    /**
     * Build-plane diagnostic only. Corrupt active metadata raises instead of
     * being flattened into a false "not ready" status.
     *
     * @return array{
     *   ready:bool,
     *   release_root:string,
     *   generation:?string,
     *   manifest:?string,
     *   manifest_sha256:?string
     * }
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function status(string $releaseRoot): array
    {
        $releaseRoot = ReleasePath::root($releaseRoot);
        if (!$this->active->exists($releaseRoot)) {
            return [
                'ready' => false,
                'release_root' => $releaseRoot,
                'generation' => null,
                'manifest' => null,
                'manifest_sha256' => null,
            ];
        }

        $active = $this->active->current($releaseRoot);

        return [
            'ready' => true,
            'release_root' => $releaseRoot,
            'generation' => $active['generation'],
            'manifest' => $active['manifest'],
            'manifest_sha256' => $this->sha256($active['manifest'], 'Foundation active release manifest'),
        ];
    }

    /**
     * @param list<ReleaseGenerationLease> $leases
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function acquireClearLeases(string $releaseRoot, string $generations, array &$leases): void
    {
        foreach (array_keys($this->generationTimes($generations)) as $generation) {
            $lease = ReleaseGenerationLease::tryExclusive($releaseRoot, $generation);
            if ($lease === null) {
                throw new \RuntimeException(sprintf('Cannot clear while Foundation generation "%s" is in use.', $generation));
            }

            $leases[] = $lease;
        }
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function activeGenerationOrNull(string $releaseRoot): ?string
    {
        return $this->active->exists($releaseRoot)
            ? $this->active->current($releaseRoot)['generation']
            : null;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function assertGeneration(string $generation): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $generation) !== 1) {
            throw new \InvalidArgumentException('Foundation release generation identifier is invalid.');
        }
    }

    /**
     * @param array<string,mixed> $config
     * @param array<string,array<int|string,mixed>> $capabilities
     * @return array<string,mixed>
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     * @throws \Exception
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    private function compileGeneration(
        array $config,
        string $stage,
        string $final,
        string $generation,
        array $capabilities,
    ): array {
        ReleaseGenerationLease::initialize($stage);
        $this->mkdir($stage . '/web');
        // The deployed release uses an immutable, compiled ConfigRepository.
        // Compile against that exact graph identity, not the development-only
        // ConfigRepository(compiled: false) definition.
        $normalizedConfig = new ConfigLoader()->load($config);
        $compiledConfig = new ConfigRepository($normalizedConfig->all(), compiled: true);
        $web = $this->web->compile(
            $compiledConfig,
            $stage . '/web/container.php',
            $stage . '/web/router.php',
            $stage . '/web/release.json',
            $capabilities['web'] ?? [],
        );
        $runtimeManifestSha256 = $this->rebaseWebReleaseManifest($stage, $final);
        $environment = $this->stringField($web, 'environment');
        $configFingerprint = $this->digestField($web, 'config_fingerprint', 32);
        $webCapabilities = FoundationReleaseManifest::capabilities(
            $web['foundation_capabilities'],
            'web.capabilities',
        );
        $releaseConfig = $this->releaseConfig($web, $stage);

        $runtimeSections = [];
        foreach ([RuntimeMode::Cli, RuntimeMode::Worker, RuntimeMode::Scheduler] as $runtime) {
            $runtimeSections[$runtime->value] = $this->compileNonWebSection(
                $config,
                $stage,
                $runtime,
                $capabilities[$runtime->value] ?? [],
                $environment,
                $configFingerprint,
            );
        }

        $topology = $this->workerTopology->compile($config, $stage . '/worker/providers.php');
        $runtimeSections['worker']['provider_topology'] = 'worker/providers.php';
        $runtimeSections['worker']['provider_topology_sha256'] = $topology['sha256'];

        return [
            'format' => FoundationReleaseManifest::FORMAT,
            'generation' => $generation,
            'environment' => $environment,
            'config_fingerprint' => $configFingerprint,
            'dependency_fingerprint' => FoundationReleaseManifest::dependencyFingerprint(),
            'config_path' => $releaseConfig['path'],
            'config_sha256' => $releaseConfig['sha256'],
            'web' => array_filter([
                'release_manifest' => 'web/release.json',
                'runtime_manifest_sha256' => $runtimeManifestSha256,
                'matcher_cache_path' => $this->matcherCacheRelativePath($web, $stage),
                'capabilities' => $webCapabilities,
            ], static fn(mixed $value): bool => $value !== null),
            'cli' => $runtimeSections['cli'],
            'worker' => $runtimeSections['worker'],
            'scheduler' => $runtimeSections['scheduler'],
        ];
    }

    /**
     * @param array<string,mixed> $config
     * @param array<int|string,mixed> $capabilities
     * @return array<string,mixed>
     * @throws \RuntimeException
     * @throws \Exception
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    private function compileNonWebSection(
        array $config,
        string $stage,
        RuntimeMode $runtime,
        array $capabilities,
        string $environment,
        string $configFingerprint,
    ): array {
        $name = $runtime->value;
        $this->mkdir($stage . '/' . $name);
        $report = $this->nonWeb->compile(
            $config,
            $runtime,
            $stage . '/' . $name . '/container.php',
            $capabilities,
        );
        $metadata = GeneratedRuntimeMetadata::read($report['path']);
        if (($metadata['environment'] ?? null) !== $environment
            || ($metadata['config_fingerprint'] ?? null) !== $configFingerprint
        ) {
            throw new \RuntimeException(sprintf(
                'Foundation %s runtime identity does not match the web release generation.',
                $name,
            ));
        }
        // GeneratedRuntimeCompiler already rejects every skipped definition
        // except an explicitly declared native InterMix scoped input.

        return [
            'intermix_path' => $name . '/container.php',
            'digest' => $report['digest'],
            'metadata_path' => $name . '/container.php.foundation.json',
            'metadata_sha256' => $report['metadata_sha256'],
            'capabilities' => $report['capabilities'],
        ];
    }

    /**
     * @param array<string,mixed> $source
     * @throws \UnexpectedValueException
     */
    private function digestField(array $source, string $field, int $length): string
    {
        return FoundationReleaseManifest::digest($source[$field] ?? null, $length, $field);
    }

    /**
     * @return array{0:string,1:string}
     * @throws \RuntimeException
     */
    private function generationPaths(string $releaseRoot, string $generation): array
    {
        $generations = ReleasePath::generationsDirectory($releaseRoot);
        $this->mkdir($generations);
        $stage = $generations . DIRECTORY_SEPARATOR . '.staging-' . $generation . '-' . bin2hex(random_bytes(4));
        $final = $generations . DIRECTORY_SEPARATOR . $generation;
        if (is_link($final) || file_exists($final)) {
            throw new \RuntimeException(sprintf('Foundation release generation "%s" already exists.', $generation));
        }
        $this->mkdir($stage, 0700);

        return [$stage, $final];
    }

    /** @return array<string,int> */
    private function generationTimes(string $generations): array
    {
        $entries = [];
        foreach (new \DirectoryIterator($generations) as $entry) {
            if ($entry->isLink() || !$entry->isDir() || $entry->isDot() || str_starts_with($entry->getFilename(), '.staging-')) {
                continue;
            }
            $entries[$entry->getFilename()] = $entry->getMTime();
        }
        arsort($entries, SORT_NUMERIC);

        return $entries;
    }

    /**
     * @param array<string,mixed> $web
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    private function matcherCacheRelativePath(array $web, string $stage): ?string
    {
        $path = $web['foundation_matcher_cache_path'] ?? null;
        if ($path === null) {
            return null;
        }
        if (!is_string($path) || $path === '') {
            throw new \UnexpectedValueException('Foundation matcher cache path is invalid.');
        }

        $prefix = rtrim($stage, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (!str_starts_with($path, $prefix)) {
            throw new \RuntimeException('Foundation matcher cache escaped the release generation.');
        }

        return str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen($prefix)));
    }

    /**
     * @throws \RuntimeException
     */
    private function mkdir(string $directory, int $mode = 0775): void
    {
        if (!is_dir($directory) && !mkdir($directory, $mode, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Unable to create Foundation release directory "%s".', $directory));
        }
    }

    /**
     * @throws \RuntimeException
     */
    private function publishStage(string $stage, string $final, string $generation): void
    {
        // InterMix publishes absolute activation symlinks. The Foundation-owned
        // generation move must make them relative to their immutable build,
        // otherwise the symlinks retain the removed staging directory path.
        foreach (['web', 'cli', 'worker', 'scheduler'] as $mode) {
            $pointer = $stage . '/' . $mode . '/container.php';
            $directory = realpath(dirname($pointer));
            $builds = realpath($pointer . '.builds');
            $target = realpath($pointer);
            if (!is_link($pointer)
                || !is_string($directory)
                || !is_string($builds)
                || !is_string($target)
                || $builds !== $directory . DIRECTORY_SEPARATOR . 'container.php.builds'
                || dirname($target, 2) !== $builds
                || basename($target) !== 'runtime.php'
                || !is_file(dirname($target) . '/manifest.json')
            ) {
                throw new \RuntimeException(sprintf('Foundation %s runtime activation pointer is invalid.', $mode));
            }

            $relativeTarget = substr($target, strlen($directory) + 1);
            $temporary = $pointer . '.relative-' . bin2hex(random_bytes(8));

            try {
                if (!symlink($relativeTarget, $temporary) || !rename($temporary, $pointer)) {
                    throw new \RuntimeException(sprintf('Unable to publish portable %s runtime pointer.', $mode));
                }
            } finally {
                if (is_link($temporary)) {
                    unlink($temporary);
                }
            }
        }

        if (!chmod($stage, 0750) || !rename($stage, $final)) {
            throw new \RuntimeException(sprintf('Unable to publish Foundation release generation "%s".', $generation));
        }
    }

    /**
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     * @throws \InvalidArgumentException
     */
    private function rebaseWebReleaseManifest(string $stage, string $final): string
    {
        $releasePath = $stage . '/web/release.json';
        $json = file_get_contents($releasePath);
        if (!is_string($json)) {
            throw new \RuntimeException('Unable to read staged Webrick release manifest.');
        }
        $manifest = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($manifest)) {
            throw new \UnexpectedValueException('Staged Webrick release manifest is malformed.');
        }

        $intermix = $manifest['intermix'] ?? null;
        $webrick = $manifest['webrick'] ?? null;
        if (!is_array($intermix) || !is_array($webrick)) {
            throw new \UnexpectedValueException('Staged Webrick release manifest is incomplete.');
        }
        $intermix['path'] = $final . '/web/container.php';
        $webrick['path'] = $final . '/web/router.php';
        $webrick['meta'] = $final . '/web/router.php.meta.json';
        $manifest['intermix'] = $intermix;
        $manifest['webrick'] = $webrick;

        $this->writeAtomic(
            $releasePath,
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );
        $runtimePath = WebrickReleaseCompiler::runtimeManifestPath($releasePath);
        $this->writeAtomic(
            $runtimePath,
            "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($manifest, true) . ";\n",
        );
        $sha256 = hash_file('sha256', $runtimePath);
        if (!is_string($sha256)) {
            throw new \RuntimeException('Unable to fingerprint staged Webrick runtime manifest.');
        }

        return $sha256;
    }

    /**
     * @param array<string,mixed> $web
     * @return array{path:string,sha256:string}
     * @throws \UnexpectedValueException
     * @throws \RuntimeException
     */
    private function releaseConfig(array $web, string $stage): array
    {
        $config = $web['foundation_config'] ?? null;
        if (!is_array($config)) {
            throw new \UnexpectedValueException('Foundation web compilation did not return normalized release config.');
        }

        $normalized = [];
        foreach ($config as $key => $value) {
            if (!is_string($key)) {
                throw new \UnexpectedValueException('Foundation normalized release config must use string keys.');
            }
            $normalized[$key] = $value;
        }

        $path = 'config.php';

        return [
            'path' => $path,
            'sha256' => FoundationReleaseConfig::write($stage . '/' . $path, $normalized),
        ];
    }

    /**
     * @throws \RuntimeException
     */
    private function removeDirectory(string $directory): void
    {
        if (is_link($directory)) {
            throw new \RuntimeException('Refusing to recursively remove a linked Foundation generation directory.');
        }
        if (!is_dir($directory)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            /** @var \SplFileInfo $file */
            $removed = $file->isLink() || !$file->isDir()
                ? unlink($file->getPathname())
                : rmdir($file->getPathname());
            if (!$removed) {
                throw new \RuntimeException('Unable to remove a Foundation release entry.');
            }
        }
        if (!rmdir($directory)) {
            throw new \RuntimeException('Unable to remove a Foundation release directory.');
        }
    }

    /**
     * @throws \RuntimeException
     */
    private function sha256(string $path, string $artifact): string
    {
        $sha256 = hash_file('sha256', $path);
        if (!is_string($sha256)) {
            throw new \RuntimeException(sprintf('Unable to fingerprint %s.', $artifact));
        }

        return $sha256;
    }

    /**
     * @param array<string,mixed> $source
     * @throws \UnexpectedValueException
     */
    private function stringField(array $source, string $field): string
    {
        return FoundationReleaseManifest::nonEmptyString($source[$field] ?? null, $field);
    }

    /**
     * @param array<string,mixed> $manifest
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function verifyStage(string $stage, array $manifest): void
    {
        FoundationReleaseManifest::assertValid($manifest);
        $configPath = FoundationReleaseManifest::relativePath($manifest['config_path'] ?? null, 'config_path');
        $configSha256 = FoundationReleaseManifest::digest($manifest['config_sha256'] ?? null, 64, 'config_sha256');
        $web = FoundationReleaseManifest::section($manifest, 'web');
        $webRelease = FoundationReleaseManifest::relativePath(
            $web['release_manifest'] ?? null,
            'web.release_manifest',
        );
        $paths = ['foundation.php', $configPath, $webRelease];
        $matcherCachePath = $web['matcher_cache_path'] ?? null;
        if (is_string($matcherCachePath)) {
            $matcherCache = $stage . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, $matcherCachePath);
            if (!file_exists($matcherCache)) {
                throw new \RuntimeException('Foundation staged Webrick matcher cache is missing.');
            }
        }
        foreach (['cli', 'worker', 'scheduler'] as $runtime) {
            $section = FoundationReleaseManifest::section($manifest, $runtime);
            $paths[] = FoundationReleaseManifest::relativePath(
                $section['intermix_path'] ?? null,
                $runtime . '.intermix_path',
            );
            $paths[] = FoundationReleaseManifest::relativePath(
                $section['metadata_path'] ?? null,
                $runtime . '.metadata_path',
            );
        }

        $worker = FoundationReleaseManifest::section($manifest, 'worker');
        $workerTopology = FoundationReleaseManifest::relativePath(
            $worker['provider_topology'] ?? null,
            'worker.provider_topology',
        );
        $workerTopologySha256 = FoundationReleaseManifest::digest(
            $worker['provider_topology_sha256'] ?? null,
            64,
            'worker.provider_topology_sha256',
        );
        $paths[] = $workerTopology;

        foreach ($paths as $relative) {
            $path = $stage . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            if (!is_file($path)) {
                throw new \RuntimeException(sprintf('Foundation release generation is incomplete at "%s".', $relative));
            }
        }

        FoundationReleaseConfig::load(
            $stage . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $configPath),
            $configSha256,
        );
        $this->workerTopology->load(
            $stage . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $workerTopology),
            $workerTopologySha256,
        );

        $webReleasePath = $stage . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $webRelease);
        $webRuntimePath = WebrickReleaseCompiler::runtimeManifestPath($webReleasePath);
        $actualWebRuntimeSha256 = is_file($webRuntimePath) ? hash_file('sha256', $webRuntimePath) : false;
        $expectedWebRuntimeSha256 = $this->digestField($web, 'runtime_manifest_sha256', 64);
        if (!is_string($actualWebRuntimeSha256)
            || !hash_equals($expectedWebRuntimeSha256, $actualWebRuntimeSha256)
        ) {
            throw new \RuntimeException('Foundation staged Webrick runtime manifest trust identity mismatch.');
        }
        if (FoundationReleaseManifest::load($stage . '/foundation.php') !== $manifest) {
            throw new \RuntimeException('Foundation release manifest did not round-trip exactly before publication.');
        }
    }

    /**
     * @throws \RuntimeException
     */
    private function writeAtomic(string $path, string $contents): void
    {
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($temporary, $contents, LOCK_EX) !== strlen($contents) || !rename($temporary, $path)) {
            if (is_file($temporary)) {
                unlink($temporary);
            }

            throw new \RuntimeException(sprintf('Unable to publish Foundation release metadata "%s".', $path));
        }
    }
}
