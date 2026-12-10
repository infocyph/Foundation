<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Config;

use Infocyph\ArrayKit\Config\Config;
use Infocyph\ArrayKit\Config\ConfigMerge;
use Infocyph\ArrayKit\Config\Support\Environment;
use Infocyph\Foundation\Filesystem\PathManager;

/** @api */
final class ConfigLoader
{
    public const string MANIFEST_FILE = '__manifest.php';

    public const string TYPE_SHARDED = 'sharded';

    public const string TYPE_SINGLE = 'single';

    private const int CACHE_FORMAT = 7;

    /**
     * @param array<string, mixed> $inline
     * @throws \UnexpectedValueException
     * @throws \InvalidArgumentException
     */
    public function load(array $inline = []): ConfigRepository
    {
        $normalized = $this->normalizeInput($inline);
        $preset = $this->map($normalized['_preset'] ?? null);
        $cacheControl = $normalized['_config_cache'] ?? null;
        unset($normalized['_config_cache'], $normalized['_preset']);

        $basePath = $this->basePath($normalized);

        // Environment hydration is a bootstrap concern and must not depend on whether
        // a compiled config cache happens to exist.
        new EnvironmentLoader()->load($basePath, $normalized);

        $configDirectory = $this->configPath($basePath, $normalized);
        $cacheDirectory = $this->configCacheEnabled($cacheControl)
            ? $this->configuredCachePath($cacheControl, $basePath)
            : null;
        $overrides = $this->mergeConfigLayers([$preset, $normalized]);

        $cached = $cacheDirectory === null
            ? null
            : $this->loadCacheManifest($cacheDirectory);
        if ($cacheDirectory !== null && $cached !== null && $cached['type'] === self::TYPE_SINGLE) {
            $single = $this->loadSingleCache(
                $cacheDirectory . DIRECTORY_SEPARATOR . $cached['file'],
                $overrides,
            );
            if ($single !== null) {
                return $single;
            }
        }

        if ($cacheDirectory !== null && $cached !== null && $cached['type'] === self::TYPE_SHARDED) {
            /** @psalm-var array{type:'sharded',namespaces:list<string>,complete:bool,root:array<string,mixed>} $cached */
            return ConfigRepository::fromLazyFiles(
                directory: $cacheDirectory,
                cacheDirectory: $cacheDirectory,
                fallback: $cached['complete'] ? [] : $this->defaults(),
                overrides: $this->mergeConfigLayers([$cached['root'], $overrides]),
                namespaces: $cached['namespaces'],
                compiled: true,
            );
        }

        return ConfigRepository::fromLazyFiles(
            directory: $configDirectory,
            cacheDirectory: $cacheDirectory,
            fallback: $this->defaults(),
            overrides: $overrides,
            namespaces: $this->configNamespaces($configDirectory),
        );
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function writeCache(
        ConfigRepository $config,
        string $cacheDirectory,
        ?string $type = null,
        ?string $basePath = null,
    ): string {
        $items = $config->all();
        ConfigExportValidator::assertCacheable($items);
        $this->ensureCacheDirectory($cacheDirectory);
        $cacheType = $this->cacheType($config, $type);
        $sourceBasePath = $basePath ?? $this->basePath($items);
        $sourceFingerprint = $this->sourceFingerprint(
            $this->configPath($sourceBasePath, $items),
            $sourceBasePath,
        );
        $payload = $cacheType === self::TYPE_SINGLE
            ? $this->singleCachePayload($items, $cacheDirectory, $sourceFingerprint)
            : $this->shardedCachePayload($items, $cacheDirectory, $sourceFingerprint);

        $this->writeManifest($cacheDirectory, $payload);

        return $cacheType;
    }

    /** @param array<string, mixed> $input */
    private function basePath(array $input): string
    {
        $app = $this->map($input['app'] ?? null);
        $basePath = $app['base_path'] ?? null;

        return is_string($basePath) && $basePath !== ''
            ? rtrim($basePath, DIRECTORY_SEPARATOR)
            : (getcwd() ?: dirname(__DIR__, 2));
    }

    private function cachePath(string $basePath, string $path): string
    {
        return PathManager::isAbsolute($path)
            ? rtrim($path, DIRECTORY_SEPARATOR)
            : $basePath . DIRECTORY_SEPARATOR . trim($path, DIRECTORY_SEPARATOR);
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function cacheType(ConfigRepository $config, ?string $type): string
    {
        $configured = $type ?? $config->getString('app.config_cache.type', self::TYPE_SHARDED);
        $normalized = strtolower(trim($configured ?? self::TYPE_SHARDED));
        if (!in_array($normalized, [self::TYPE_SHARDED, self::TYPE_SINGLE], true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported config cache type "%s".', $normalized));
        }

        return $normalized;
    }

    private function configCacheEnabled(mixed $control): bool
    {
        return $control !== false && $control !== '0' && $control !== 'false';
    }

    /** @return list<string> */
    private function configNamespaces(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $namespaces = [];
        $files = glob($directory . DIRECTORY_SEPARATOR . '*.php');
        foreach ($files === false ? [] : $files as $file) {
            $namespace = pathinfo($file, PATHINFO_FILENAME);
            if ($namespace !== '' && $namespace[0] !== '_') {
                $namespaces[] = $namespace;
            }
        }
        sort($namespaces);

        return $namespaces;
    }

    /** @param array<string, mixed> $inline */
    private function configPath(string $basePath, array $inline): string
    {
        $paths = $this->map($inline['paths'] ?? null);
        $configured = $paths['config'] ?? null;
        if (!is_string($configured) || $configured === '') {
            return $basePath . DIRECTORY_SEPARATOR . 'config';
        }

        return PathManager::isAbsolute($configured)
            ? rtrim($configured, DIRECTORY_SEPARATOR)
            : $basePath . DIRECTORY_SEPARATOR . trim($configured, DIRECTORY_SEPARATOR);
    }

    private function configuredCachePath(mixed $control, string $basePath): string
    {
        if (is_string($control) && $this->configCacheEnabled($control) && $control !== '') {
            return $this->cachePath($basePath, $control);
        }

        $configured = Environment::get('APP_CONFIG_CACHE');

        return is_string($configured) && $this->configCacheEnabled($configured) && $configured !== ''
            ? $this->cachePath($basePath, $configured)
            : $basePath . DIRECTORY_SEPARATOR . 'bootstrap/cache/config';
    }

    /**
     * @return array<string, mixed>
     * @throws \UnexpectedValueException
     */
    private function defaults(): array
    {
        return $this->mergeConfigLayers([FoundationDefaults::all(), AuthDefaults::all()]);
    }

    /**
     * @throws \RuntimeException
     */
    private function ensureCacheDirectory(string $directory): void
    {
        if (is_link($directory)) {
            throw new \RuntimeException('Configuration cache publication root cannot be a symbolic link.');
        }

        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Unable to create config cache directory "%s".', $directory));
        }
    }

    /**
     * @return array{type:'single',file:string}|array{type:'sharded',namespaces:list<string>,complete:bool,root:array<string,mixed>}|null
     */
    private function loadCacheManifest(string $directory): ?array
    {
        $file = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . self::MANIFEST_FILE;
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }

        try {
            $payload = require $file;
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($payload) || !$this->validManifestHeader($payload)) {
            return null;
        }

        if (($payload['_type'] ?? null) === self::TYPE_SINGLE) {
            $cacheFile = $payload['_file'] ?? null;
            if ($cacheFile !== ArrayKitConfigCache::SINGLE_FILE) {
                return null;
            }

            return ['type' => self::TYPE_SINGLE, 'file' => $cacheFile];
        }
        if (($payload['_type'] ?? null) !== self::TYPE_SHARDED || !is_array($payload['_namespaces'] ?? null)) {
            return null;
        }

        $namespaces = $this->validatedNamespaces($payload['_namespaces']);
        $root = $payload['_root'] ?? null;
        if ($namespaces === null || !is_array($root)) {
            return null;
        }
        $root = $this->map($root);
        if (!ConfigExportValidator::isExportable($root)) {
            return null;
        }

        return [
            'type' => self::TYPE_SHARDED,
            'namespaces' => $namespaces,
            'complete' => ($payload['_complete'] ?? false) === true,
            'root' => $root,
        ];
    }

    /** @param array<string,mixed> $overrides */
    private function loadSingleCache(string $path, array $overrides): ?ConfigRepository
    {
        $cached = new ArrayKitConfigCache()->loadSingle($path);
        if ($cached === null) {
            return null;
        }

        return new ConfigRepository(
            $this->mergeConfigLayers([$cached, $overrides]),
            compiled: true,
        );
    }

    /**
     * @return array<string, mixed>
     * @psalm-taint-specialize
     */
    private function map(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $map = [];
        foreach ($value as $key => $entry) {
            if (is_string($key)) {
                $map[$key] = $entry;
            }
        }

        return $map;
    }

    /**
     * @param iterable<array<array-key, mixed>> $layers
     * @return array<string, mixed>
     * @psalm-taint-specialize
     */
    private function mergeConfigLayers(iterable $layers): array
    {
        return $this->map(ConfigMerge::mergeMany($layers));
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     * @psalm-taint-specialize
     */
    private function normalizeInput(array $input): array
    {
        $app = $this->map($input['app'] ?? null);
        if (array_key_exists('base_path', $input) && !array_key_exists('base_path', $app)) {
            $app['base_path'] = $input['base_path'];
        }
        if (array_key_exists('env', $input) && !array_key_exists('env', $app)) {
            $app['env'] = $input['env'];
        }
        if (array_key_exists('debug', $input) && !array_key_exists('debug', $app)) {
            $app['debug'] = $input['debug'];
        }
        if ($app !== []) {
            $input['app'] = $app;
        }

        return $input;
    }

    /** @throws \UnexpectedValueException */
    private function schemaFingerprint(): string
    {
        $defaults = $this->defaults();
        $app = $this->map($defaults['app'] ?? null);
        $app['base_path'] = '<application-base>';
        $defaults['app'] = $app;

        return hash('xxh128', serialize($defaults));
    }

    /**
     * @param array<string, mixed> $items
     * @return array{_format:int,_schema:string,_source:string,_type:string,_namespaces:list<string>,_complete:bool,_root:array<string,mixed>}
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function shardedCachePayload(
        array $items,
        string $directory,
        string $sourceFingerprint,
    ): array {
        $namespaces = new ArrayKitConfigCache()->writeSharded($items, $directory);

        return [
            '_format' => self::CACHE_FORMAT,
            '_schema' => $this->schemaFingerprint(),
            '_source' => $sourceFingerprint,
            '_type' => self::TYPE_SHARDED,
            '_namespaces' => $namespaces,
            '_complete' => true,
            '_root' => array_diff_key($items, array_fill_keys($namespaces, true)),
        ];
    }

    /**
     * @param array<string, mixed> $items
     * @return array{_format:int,_schema:string,_source:string,_type:string,_file:string}
     * @throws \RuntimeException
     */
    private function singleCachePayload(
        array $items,
        string $directory,
        string $sourceFingerprint,
    ): array {
        new ArrayKitConfigCache()->writeSingle($items, $directory);

        return [
            '_format' => self::CACHE_FORMAT,
            '_schema' => $this->schemaFingerprint(),
            '_source' => $sourceFingerprint,
            '_type' => self::TYPE_SINGLE,
            '_file' => ArrayKitConfigCache::SINGLE_FILE,
        ];
    }

    private function sourceFingerprint(string $directory, string $basePath): string
    {
        $files = is_dir($directory)
            ? glob(rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*.php')
            : false;
        $files = $files === false ? [] : $files;
        $providers = rtrim($basePath, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'bootstrap'
            . DIRECTORY_SEPARATOR . 'providers.php';
        if (is_file($providers)) {
            $files[] = $providers;
        }
        sort($files, SORT_STRING);

        $metadata = [is_dir($directory) ? 'config:present' : 'config:missing'];
        foreach ($files as $file) {
            $stat = stat($file);
            if ($stat === false) {
                return hash('xxh128', 'unreadable:' . $file);
            }
            $metadata[] = implode(':', [
                str_starts_with($file, rtrim($basePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
                    ? substr($file, strlen(rtrim($basePath, DIRECTORY_SEPARATOR)) + 1)
                    : $file,
                (string) $stat['size'],
                (string) $stat['mtime'],
                (string) $stat['ctime'],
            ]);
        }

        return hash('xxh128', implode('|', $metadata));
    }

    /**
     * @param array<array-key,mixed> $values
     * @return list<string>|null
     */
    private function validatedNamespaces(array $values): ?array
    {
        $namespaces = [];
        foreach ($values as $namespace) {
            if (!is_string($namespace) || preg_match('/^[A-Za-z0-9_-]+$/D', $namespace) !== 1 || in_array($namespace, ['__manifest', '__flat'], true)) {
                return null;
            }
            $namespaces[$namespace] = true;
        }

        return array_map(static fn(int|string $namespace): string => (string) $namespace, array_keys($namespaces));
    }

    /** @param array<array-key,mixed> $payload */
    private function validManifestHeader(array $payload): bool
    {
        if (($payload['_format'] ?? null) !== self::CACHE_FORMAT) {
            return false;
        }

        $schema = $payload['_schema'] ?? null;

        return is_string($schema) && hash_equals($this->schemaFingerprint(), $schema);
    }

    /**
     * @param array<string,mixed> $payload
     * @throws \RuntimeException
     */
    private function writeManifest(string $directory, array $payload): void
    {
        $target = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . self::MANIFEST_FILE;
        $temporary = tempnam($directory, '.manifest-');
        if ($temporary === false) {
            throw new \RuntimeException('Unable to create temporary config manifest.');
        }

        try {
            $native = new Config();
            if (!$native->loadArray($payload) || !$native->exportCache($temporary)) {
                throw new \RuntimeException('Unable to materialize config cache manifest.');
            }
            $materialized = new ArrayKitConfigCache()->loadSingle($temporary);
            if ($materialized === null) {
                throw new \RuntimeException('Unable to validate config cache manifest.');
            }
            ConfigExportValidator::assertExportable($materialized);
            if (!chmod($temporary, 0640) || !rename($temporary, $target)) {
                throw new \RuntimeException(sprintf('Unable to publish config cache manifest "%s".', $target));
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
