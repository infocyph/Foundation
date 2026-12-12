<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Cache;

use Closure;
use Infocyph\CacheLayer\Cache\CacheInterface;
use Infocyph\CacheLayer\Cache\Lock\LockProviderInterface;
use Infocyph\CacheLayer\Cluster\Outbox\ClusterOutbox;
use Infocyph\DBLayer\Connection\Connection;

/**
 * Foundation application topology for named CacheLayer stores.
 *
 * Generic cache, locking, counter, node and cluster operations remain native
 * CacheLayer APIs. Foundation owns application/generation identity for named
 * stores and lock providers so consumers selecting the same resource share one
 * configured instance without introducing process-static cache state.
 *
 * @api
 */
final class CacheManager
{
    /** @var array<string, LockProviderInterface> */
    private array $locks = [];

    /** @var array<string, CacheInterface> */
    private array $stores = [];

    public function __construct(
        private readonly CacheLayerFactory $factory,
        /** @var Closure(?string):Connection */
        private readonly Closure $database,
        private readonly ?CacheLayerFactory $transactionalFactory = null,
    ) {}

    public function lock(?string $storeName = null): LockProviderInterface
    {
        $key = $this->factory->lockStoreName($storeName);

        return $this->locks[$key] ??= $this->factory->lock($key, fn(): CacheInterface => $this->store($key));
    }

    public function store(?string $name = null): CacheInterface
    {
        $key = $this->factory->storeName($name);

        return $this->stores[$key] ??= $this->factory->make($key);
    }

    /**
     * Couple a DB transaction with CacheLayer's cluster invalidation outbox.
     *
     * The ordinary factory is infrastructure-owned because its products may
     * retain native clients beyond one execution. Transactional invalidation is
     * different: CacheLayer's PDO outbox must bind to the exact PDO that owns
     * the application transaction, so this path uses the execution-bound
     * factory supplied by CacheServiceProvider.
     *
     * @param callable(Connection, ClusterOutbox):mixed $callback
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\CacheLayer\Cluster\Exception\ClusterConfigurationException
     * @throws \Infocyph\CacheLayer\Node\Exception\NodeCacheConfigurationException
     * @throws \RuntimeException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\CacheLayer\Cluster\Exception\ClusterCacheException
     * @throws \Throwable
     */
    public function transactionalInvalidation(
        string $cluster,
        callable $callback,
        ?string $connection = null,
        int $attempts = 1,
    ): mixed {
        $database = ($this->database)($connection);
        $runtime = ($this->transactionalFactory ?? $this->factory)->cluster($cluster);

        return $database->transaction(
            function (Connection $connection) use ($callback, $runtime): mixed {
                $outbox = $runtime->outbox($connection->getPdo());
                $result = $callback($connection, $outbox);
                $connection->afterCommit($outbox->applyLocally(...));

                return $result;
            },
            $attempts,
        );
    }

    public function useStore(CacheInterface $store, ?string $name = null): CacheInterface
    {
        $key = $this->factory->storeName($name);
        $this->stores[$key] = $store;
        unset($this->locks[$key]);

        return $store;
    }
}
