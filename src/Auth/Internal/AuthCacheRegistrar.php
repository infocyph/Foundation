<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Internal;

use Infocyph\CacheLayer\Cache\CacheInterface;
use Infocyph\Foundation\Auth\Adapter\CacheLayer\CacheLayerTtlStore;
use Infocyph\Foundation\Auth\Contract\Cache\TtlStoreInterface;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Driver\AuthCacheDriver;
use Infocyph\Foundation\Auth\Driver\AuthDriverResolver;
use Infocyph\Foundation\Auth\Support\ArrayTtlStore;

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
            $this->recipe(TtlStoreInterface::class, CacheLayerTtlStore::class, [
                $this->ref(CacheInterface::class),
            ]);

            return;
        }

        $this->recipe(TtlStoreInterface::class, ArrayTtlStore::class, [
            $this->ref(ClockInterface::class),
        ]);
    }
}
