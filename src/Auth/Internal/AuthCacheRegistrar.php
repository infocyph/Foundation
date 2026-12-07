<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Internal;

use Infocyph\CacheLayer\Cache\CacheInterface;
use Infocyph\CacheLayer\Counter\AtomicCounterStoreInterface;
use Infocyph\Foundation\Auth\Adapter\CacheLayer\AtomicCounterStore;
use Infocyph\Foundation\Auth\Adapter\CacheLayer\CacheLayerTtlStore;
use Infocyph\Foundation\Auth\Contract\Cache\CounterStoreInterface;
use Infocyph\Foundation\Auth\Contract\Cache\TtlStoreInterface;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Driver\AuthCacheDriver;
use Infocyph\Foundation\Auth\Driver\AuthDriverResolver;
use Infocyph\Foundation\Auth\Support\ArrayTtlStore;
use Infocyph\Foundation\Auth\Support\InMemoryCounterStore;
use Infocyph\Foundation\Config\SharedStateTopology;

final readonly class AuthCacheRegistrar extends AbstractAuthRegistrar
{
    /**
     * @throws \LogicException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    public function register(AuthDriverResolver $drivers): void
    {
        if ($drivers->cache() === AuthCacheDriver::CACHE) {
            $topology = new SharedStateTopology($this->config);
            $scope = $topology->cacheStoreScope();
            if (in_array($scope, [SharedStateTopology::HOST, SharedStateTopology::CLUSTER], true)) {
                $counter = $this->stringConfig('cache.default_counter', '');
                if ($counter === '') {
                    throw new \LogicException(
                        'Shared cache-backed authentication requires cache.default_counter to select an atomic counter resource.',
                    );
                }

                $this->recipe(
                    CounterStoreInterface::class,
                    AtomicCounterStore::class,
                    [$this->ref(AtomicCounterStoreInterface::class)],
                );
            } else {
                $this->recipe(CounterStoreInterface::class, InMemoryCounterStore::class, [
                    $this->ref(ClockInterface::class),
                ]);
            }

            $this->recipe(TtlStoreInterface::class, CacheLayerTtlStore::class, [
                $this->ref(CacheInterface::class),
            ]);

            return;
        }

        $this->recipe(CounterStoreInterface::class, InMemoryCounterStore::class, [
            $this->ref(ClockInterface::class),
        ]);
        $this->recipe(TtlStoreInterface::class, ArrayTtlStore::class, [
            $this->ref(ClockInterface::class),
        ]);
    }
}
