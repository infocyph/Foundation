<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Operations;

use Infocyph\Foundation\Cache\CacheManager;
use Infocyph\Foundation\Cache\FoundationCacheKey;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Filesystem\PathManager;
use Infocyph\Foundation\Support\ValueNormalizer;
use Psr\Container\ContainerInterface;

final readonly class MaintenanceManager
{
    public function __construct(
        private ConfigRepository $config,
        private PathManager $paths,
        private ContainerInterface $container,
    ) {}

    /**
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    public function disable(): bool
    {
        if ($this->driver() === 'cache') {
            return $this->cache()->delete($this->cacheKey());
        }

        $path = $this->path();
        if (!is_file($path)) {
            return false;
        }
        if (!unlink($path)) {
            throw new \RuntimeException(sprintf('Unable to disable maintenance state at "%s".', $path));
        }

        return true;
    }

    /**
     * @return array{enabled:bool,enabled_at:?string,retry_after:?int,message:?string,driver:string}
     * @throws \InvalidArgumentException
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    public function enable(?int $retryAfter = null, ?string $message = null): array
    {
        if ($retryAfter !== null && $retryAfter < 1) {
            throw new \InvalidArgumentException('Maintenance retry-after must be positive when provided.');
        }

        $state = [
            'enabled' => true,
            'enabled_at' => gmdate(DATE_ATOM),
            'retry_after' => $retryAfter,
            'message' => $message,
        ];
        $this->write($state);

        return [...$state, 'driver' => $this->driver()];
    }

    /**
     * @return array{enabled:bool,enabled_at:?string,retry_after:?int,message:?string,driver:string}
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    public function status(): array
    {
        $state = $this->read();

        return [
            'enabled' => ($state['enabled'] ?? false) === true,
            'enabled_at' => is_string($state['enabled_at'] ?? null) ? $state['enabled_at'] : null,
            'retry_after' => is_int($state['retry_after'] ?? null) ? $state['retry_after'] : null,
            'message' => is_string($state['message'] ?? null) ? $state['message'] : null,
            'driver' => $this->driver(),
        ];
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    private function cache(): \Infocyph\CacheLayer\Cache\CacheInterface
    {
        if (!$this->container->has(CacheManager::class)) {
            throw new \LogicException(
                'Cache-backed maintenance mode requires the Foundation cache capability.',
            );
        }

        $manager = $this->container->get(CacheManager::class);
        if (!$manager instanceof CacheManager) {
            throw new \LogicException('Foundation cache capability did not resolve CacheManager.');
        }

        $store = $this->config->get('operations.maintenance.store');

        return $manager->store(is_string($store) && $store !== '' ? $store : null);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function cacheKey(): string
    {
        $key = $this->config->get('operations.maintenance.key', 'foundation:maintenance');
        $key = is_string($key) && $key !== '' ? $key : 'foundation:maintenance';

        // Preserve previously valid explicit physical keys.
        if (strlen($key) <= 64 && preg_match('/^[A-Za-z0-9_.-]+$/D', $key) === 1) {
            return $key;
        }

        return FoundationCacheKey::security('maintenance', 'foundation.maintenance.v1', $key);
    }

    /**
     * @throws \UnexpectedValueException
     */
    private function driver(): string
    {
        $driver = strtolower(ValueNormalizer::string(
            $this->config->get('operations.maintenance.driver', 'file'),
            'file',
        ));
        if (!in_array($driver, ['file', 'cache'], true)) {
            throw new \UnexpectedValueException('operations.maintenance.driver must be file or cache.');
        }

        return $driver;
    }

    private function path(): string
    {
        $configured = $this->config->get(
            'operations.maintenance.path',
            'storage/framework/maintenance.json',
        );
        $configured = is_string($configured) && $configured !== '' ? $configured : 'storage/framework/maintenance.json';

        return preg_match('/^(?:[A-Z]:[\\\\\/]|\\\\\\\\|\/)/i', $configured) === 1
            ? $configured
            : $this->paths->base(trim($configured, DIRECTORY_SEPARATOR));
    }

    /**
     * @return array<string,mixed>
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    private function read(): array
    {
        if ($this->driver() === 'cache') {
            return ValueNormalizer::associativeArray($this->cache()->get($this->cacheKey(), []));
        }

        $path = $this->path();
        if (!is_file($path)) {
            return [];
        }
        $contents = file_get_contents($path);
        if (!is_string($contents) || $contents === '') {
            throw new \RuntimeException('Unable to read maintenance state.');
        }

        try {
            $decoded = json_decode($contents, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \RuntimeException('Maintenance state is corrupt.', 0, $exception);
        }

        return ValueNormalizer::associativeArray($decoded);
    }

    /**
     * @param array<string,mixed> $state
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    private function write(array $state): void
    {
        if ($this->driver() === 'cache') {
            if (!$this->cache()->set($this->cacheKey(), $state)) {
                throw new \RuntimeException('Cache backend rejected maintenance state.');
            }

            return;
        }

        $path = $this->path();
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Unable to create maintenance directory "%s".', $directory));
        }
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $payload = json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

        try {
            if (file_put_contents($temporary, $payload, LOCK_EX) !== strlen($payload)) {
                throw new \RuntimeException(sprintf('Unable to stage maintenance state "%s".', $temporary));
            }
            if (!rename($temporary, $path)) {
                throw new \RuntimeException(sprintf('Unable to activate maintenance state "%s".', $path));
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
