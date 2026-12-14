<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Config;

use Infocyph\Foundation\Exception\ConfigurationException;
use Infocyph\Foundation\Support\ValueNormalizer;

/**
 * Classifies Foundation-managed state and coordination backends by visibility.
 *
 * Specialist libraries own storage and atomic/locking mechanics. Foundation
 * only owns deployment policy: whether the configured authority is visible to
 * one process, one host, or the whole deployment.
 */
final readonly class SharedStateTopology
{
    public const string CLUSTER = 'cluster';

    public const string HOST = 'host';

    public const string NONE = 'none';

    public const string PROCESS = 'process';

    public function __construct(private ConfigRepository $config) {}

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     */
    public function assertCacheStore(
        ?string $name,
        string $purpose,
        ?string $requiredScope = null,
        bool $requireAtomic = false,
    ): void {
        $requiredScope ??= $this->requiredSecurityScope();
        $actual = $this->cacheStoreScope($name);
        if (!$this->satisfies($actual, $requiredScope)) {
            throw new ConfigurationException(sprintf(
                '%s requires %s-visible state; cache store "%s" is only %s-visible.',
                $purpose,
                $requiredScope,
                $name ?? ($this->string($this->config->get('cache.default')) ?? 'local'),
                $actual,
            ));
        }

        if (!$requireAtomic) {
            return;
        }

        $atomic = $this->cacheStoreAtomicScope($name);
        if (!$this->satisfies($atomic, $requiredScope)) {
            throw new ConfigurationException(sprintf(
                '%s requires %s-visible atomic cache operations; cache store "%s" provides %s-visible atomicity.',
                $purpose,
                $requiredScope,
                $name ?? ($this->string($this->config->get('cache.default')) ?? 'local'),
                $atomic,
            ));
        }
    }

    public function cacheStoreAtomicScope(?string $name = null): string
    {
        $name ??= $this->string($this->config->get('cache.default')) ?? 'local';
        $store = $this->cacheStore($name);
        $driver = $this->normalizeCacheDriver(
            $this->string($store['driver'] ?? null) ?? $name,
        );

        return match ($driver) {
            'memory' => self::PROCESS,
            'shared_memory' => self::HOST,
            'redis', 'redis_cluster', 'valkey', 'mongodb' => self::CLUSTER,
            default => self::NONE,
        };
    }

    public function cacheStoreCoordinationScope(?string $name = null): string
    {
        $globalLock = ValueNormalizer::associativeArray($this->config->get('cache.lock', []));
        $requestedStore = $name
            ?? $this->string($globalLock['store'] ?? null)
            ?? $this->string($this->config->get('cache.default'))
            ?? 'local';
        $store = $this->cacheStore($requestedStore);
        $localLock = ValueNormalizer::associativeArray($store['lock'] ?? []);
        $lock = array_replace($globalLock, $localLock);
        $driver = strtolower($this->string($lock['driver'] ?? null) ?? '');

        if ($driver !== '') {
            $lockStoreName = $this->string($localLock['store'] ?? null)
                ?? ($localLock === [] ? $this->string($globalLock['store'] ?? null) : null);
            if ($lockStoreName !== null) {
                $stores = ValueNormalizer::associativeArray($this->config->get('cache.stores', []));
                if (!is_array($stores[$lockStoreName] ?? null)) {
                    return self::NONE;
                }
            }
            $lockStore = $lockStoreName === null ? $store : $this->cacheStore($lockStoreName);

            return $this->lockDriverScope($driver, array_replace($lockStore, $lock));
        }

        return $this->nativeCacheLockScope($store, $requestedStore);
    }

    public function cacheStoreScope(?string $name = null): string
    {
        $name ??= $this->string($this->config->get('cache.default')) ?? 'local';
        $store = $this->cacheStore($name);

        return $this->cacheDefinitionScope($store, $name);
    }

    public function databaseConnectionScope(?string $name = null): string
    {
        $name ??= $this->string($this->config->get('database.default')) ?? 'sqlite';
        $definition = ValueNormalizer::associativeArray($this->config->get('database.connections.' . $name, []));
        $driver = $this->normalizeDatabaseDriver(
            $this->string($definition['driver'] ?? null) ?? $name,
        );

        return $driver === 'sqlite' ? self::HOST : match ($driver) {
            'mysql', 'mariadb', 'pgsql', 'mssql' => self::CLUSTER,
            default => self::NONE,
        };
    }

    public function requiredSecurityScope(): string
    {
        return DeploymentTopology::resolve($this->config) === DeploymentTopology::DISTRIBUTED
            ? self::CLUSTER
            : self::HOST;
    }

    public function satisfies(string $actual, string $required): bool
    {
        return $this->rank($actual) >= $this->rank($required);
    }

    /** @param array<string, mixed> $definition */
    private function cacheDefinitionScope(array $definition, string $fallbackDriver): string
    {
        $driver = $this->normalizeCacheDriver(
            $this->string($definition['driver'] ?? null) ?? $fallbackDriver,
        );

        return match ($driver) {
            'memory', 'apcu', 'weak_map', 'local' => self::PROCESS,
            'file', 'php_files', 'sqlite', 'node', 'shared_memory' => self::HOST,
            'redis', 'redis_cluster', 'valkey', 'memcache', 'mongodb', 'scylladb' => self::CLUSTER,
            'pdo' => $this->pdoStateScope($definition),
            'tiered' => $this->tieredScope($definition),
            default => self::NONE,
        };
    }

    /** @return array<string, mixed> */
    private function cacheStore(string $name): array
    {
        $stores = ValueNormalizer::associativeArray($this->config->get('cache.stores', []));
        $definition = $stores[$name] ?? null;
        if (!is_array($definition)) {
            return ['driver' => $name];
        }

        return ValueNormalizer::associativeArray($definition);
    }

    /** @param array<string, mixed> $definition */
    private function lockDriverScope(string $driver, array $definition): string
    {
        return match ($this->normalizeCacheDriver($driver)) {
            'file' => self::HOST,
            'redis', 'valkey', 'memcache' => self::CLUSTER,
            'pdo' => $this->pdoNativeLockScope($definition),
            default => self::NONE,
        };
    }

    /** @param array<string, mixed> $definition */
    private function nativeCacheLockScope(array $definition, string $fallbackDriver): string
    {
        $driver = $this->normalizeCacheDriver(
            $this->string($definition['driver'] ?? null) ?? $fallbackDriver,
        );

        return match ($driver) {
            'memory', 'apcu', 'weak_map', 'local', 'file', 'php_files', 'sqlite', 'node', 'shared_memory' => self::HOST,
            'redis', 'valkey', 'memcache' => self::CLUSTER,
            'pdo' => $this->pdoNativeLockScope($definition),
            default => self::NONE,
        };
    }

    private function normalizeCacheDriver(string $driver): string
    {
        return match (strtolower($driver)) {
            'array' => 'memory',
            'memcached' => 'memcache',
            'null' => 'null_store',
            'scylla' => 'scylladb',
            default => strtolower($driver),
        };
    }

    private function normalizeDatabaseDriver(string $driver): string
    {
        return match (strtolower($driver)) {
            'pdo_mysql', 'mysqli' => 'mysql',
            'postgres', 'postgresql', 'psql', 'pdo_pgsql' => 'pgsql',
            'sqlsrv', 'sqlserver', 'pdo_sqlsrv' => 'mssql',
            'sqlite3', 'pdo_sqlite' => 'sqlite',
            default => strtolower($driver),
        };
    }

    /** @param array<string, mixed> $definition */
    private function pdoDriver(array $definition): string
    {
        $client = $definition['client'] ?? null;
        if ($client instanceof \PDO) {
            $driver = $this->string($client->getAttribute(\PDO::ATTR_DRIVER_NAME));

            return $this->normalizeDatabaseDriver($driver ?? '');
        }

        $connection = $this->string($definition['connection'] ?? null);
        if ($connection !== null) {
            $database = ValueNormalizer::associativeArray($this->config->get('database.connections.' . $connection, []));

            return $this->normalizeDatabaseDriver(
                $this->string($database['driver'] ?? null) ?? $connection,
            );
        }

        $dsn = $this->string($definition['dsn'] ?? null);
        if ($dsn !== null && str_contains($dsn, ':')) {
            $driver = strstr($dsn, ':', true);

            return $this->normalizeDatabaseDriver($driver === false ? '' : $driver);
        }

        return '';
    }

    /** @param array<string, mixed> $definition */
    private function pdoNativeLockScope(array $definition): string
    {
        return match ($this->pdoDriver($definition)) {
            'mysql', 'mariadb', 'pgsql' => self::CLUSTER,
            default => self::NONE,
        };
    }

    /** @param array<string, mixed> $definition */
    private function pdoStateScope(array $definition): string
    {
        return match ($this->pdoDriver($definition)) {
            'sqlite' => self::HOST,
            'mysql', 'mariadb', 'pgsql', 'mssql' => self::CLUSTER,
            default => self::NONE,
        };
    }

    private function rank(string $scope): int
    {
        return match ($scope) {
            self::PROCESS => 1,
            self::HOST => 2,
            self::CLUSTER => 3,
            default => 0,
        };
    }

    private function string(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** @param array<string, mixed> $definition */
    private function tieredScope(array $definition): string
    {
        $tiers = $definition['tiers'] ?? null;
        if (!is_array($tiers) || $tiers === []) {
            return self::NONE;
        }

        $scope = self::CLUSTER;
        foreach ($tiers as $tier) {
            if (!is_array($tier)) {
                return self::NONE;
            }
            $candidate = $this->cacheDefinitionScope(ValueNormalizer::associativeArray($tier), '');
            if ($this->rank($candidate) < $this->rank($scope)) {
                $scope = $candidate;
            }
        }

        return $scope;
    }
}
