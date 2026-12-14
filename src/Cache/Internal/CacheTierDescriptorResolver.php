<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Cache\Internal;

use Closure;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Foundation\Cache\CacheNamespace;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Exception\ConfigurationException;
use Infocyph\Foundation\Filesystem\PathManager;
use Infocyph\Foundation\Support\ValueNormalizer;

final readonly class CacheTierDescriptorResolver
{
    public function __construct(
        private ConfigRepository $config,
        /** @var Closure(?string):Connection */
        private Closure $database,
    ) {}

    /**
     * @param array<string,mixed> $definition
     * @return array{client:?\Redis,dsn:string}
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     */
    public static function redisConnection(ConfigRepository $config, array $definition, string $driver): array
    {
        $name = ValueNormalizer::nullableString($definition['connection'] ?? null);
        $configured = [];
        if ($name !== null) {
            $connections = ValueNormalizer::namedArrays($config->get('cache.connections', []));
            if (!isset($connections[$name]) || $connections[$name] === []) {
                throw new ConfigurationException(sprintf('Cache connection "%s" is not configured.', $name));
            }
            $configured = $connections[$name];
        }
        $resolved = array_replace($configured, $definition);
        $client = ($resolved['client'] ?? null) instanceof \Redis ? $resolved['client'] : null;
        $resolvedDriver = strtolower(ValueNormalizer::string($resolved['driver'] ?? null, $driver));

        return [
            'client' => $client,
            'dsn' => ValueNormalizer::string(
                $resolved['dsn'] ?? null,
                $resolvedDriver === 'valkey' ? 'valkey://127.0.0.1:6379' : 'redis://127.0.0.1:6379',
            ),
        ];
    }

    public static function resolvePath(ConfigRepository $config, string $path): string
    {
        if ($path === '' || PathManager::isAbsolute($path)) {
            return $path;
        }

        $default = getcwd() ?: '.';

        return ($config->getString('app.base_path', $default) ?? $default)
            . DIRECTORY_SEPARATOR
            . ltrim($path, DIRECTORY_SEPARATOR);
    }

    /** @param array<string,mixed> $store */
    public static function sqliteFile(ConfigRepository $config, array $store): ?string
    {
        $path = ValueNormalizer::nullableString(
            $store['sqlite_file'] ?? $store['file'] ?? $store['path'] ?? $store['database'] ?? null,
        );

        return $path === null ? null : self::resolvePath($config, $path);
    }

    /**
     * @param array<string,mixed> $store
     * @return list<array<string,mixed>>
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     */
    public function resolve(string $name, array $store): array
    {
        $tiers = $store['tiers'] ?? null;
        if (!is_array($tiers) || $tiers === []) {
            throw new ConfigurationException(sprintf(
                'Tiered cache store "%s" must define CacheLayer-native tier descriptors.',
                $name,
            ));
        }

        $resolved = [];
        foreach ($tiers as $index => $tier) {
            $resolved[] = $this->resolveTier($name, $index, $tier);
        }

        return $resolved;
    }

    /**
     * @param array<string,mixed> $descriptor
     * @return array<string,mixed>
     */
    private function fileDescriptor(array $descriptor): array
    {
        foreach (['dir', 'base_dir'] as $key) {
            $path = $descriptor[$key] ?? null;
            if (is_string($path)) {
                $descriptor[$key] = self::resolvePath($this->config, $path);
            }
        }

        return $descriptor;
    }

    /**
     * @param array<string,mixed> $descriptor
     * @return array<string,mixed>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     */
    private function pdoDescriptor(array $descriptor): array
    {
        $connection = $descriptor['connection'] ?? null;
        if (!is_string($connection) || $connection === '') {
            return $descriptor;
        }

        $descriptor['client'] = ($this->database)($connection)->getPdo();
        unset($descriptor['connection']);

        return $descriptor;
    }

    /**
     * @param array<string,mixed> $descriptor
     * @return array<string,mixed>
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     */
    private function redisDescriptor(array $descriptor, string $driver): array
    {
        $connection = self::redisConnection($this->config, $descriptor, $driver);
        $descriptor['dsn'] = $connection['dsn'];
        if ($connection['client'] instanceof \Redis) {
            $descriptor['client'] = $connection['client'];
        }
        unset($descriptor['connection']);

        return $descriptor;
    }

    /**
     * @return array<string,mixed>
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     */
    private function resolveTier(string $name, int|string $index, mixed $tier): array
    {
        if (!is_array($tier)) {
            throw new ConfigurationException(sprintf(
                'Tiered cache store "%s" tier %s must be a CacheLayer descriptor array.',
                $name,
                (string) $index,
            ));
        }

        $descriptor = ValueNormalizer::associativeArray($tier);
        if (count($descriptor) !== count($tier)) {
            throw new ConfigurationException(sprintf(
                'Tiered cache store "%s" tier %s descriptor keys must be strings.',
                $name,
                (string) $index,
            ));
        }
        $driver = strtolower(ValueNormalizer::string($descriptor['driver'] ?? $descriptor['type'] ?? null));
        if ($driver === '') {
            throw new ConfigurationException(sprintf(
                'Tiered cache store "%s" tier %s requires driver.',
                $name,
                (string) $index,
            ));
        }

        $descriptor['namespace'] = ValueNormalizer::nullableString($descriptor['namespace'] ?? null) ?? CacheNamespace::derive(
            $this->config->getString('cache.prefix', 'foundation:') ?? 'foundation:',
            $name . '.tier.' . $index,
        );

        return match (true) {
            in_array($driver, ['file', 'php_files'], true) => $this->fileDescriptor($descriptor),
            $driver === 'sqlite' => $this->sqliteDescriptor($descriptor),
            in_array($driver, ['redis', 'valkey'], true) => $this->redisDescriptor($descriptor, $driver),
            $driver === 'pdo' => $this->pdoDescriptor($descriptor),
            default => $descriptor,
        };
    }

    /**
     * @param array<string,mixed> $descriptor
     * @return array<string,mixed>
     */
    private function sqliteDescriptor(array $descriptor): array
    {
        $file = $descriptor['file'] ?? null;
        if (is_string($file)) {
            $descriptor['file'] = self::resolvePath($this->config, $file);
        }

        return $descriptor;
    }
}
