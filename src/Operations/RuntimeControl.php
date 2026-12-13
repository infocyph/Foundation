<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Operations;

use Infocyph\Foundation\Application\Application;
use Infocyph\Foundation\Cache\CacheLayerFactory;
use Infocyph\Foundation\Cache\CacheManager;
use Infocyph\Foundation\Cache\FoundationCacheKey;
use Infocyph\Foundation\Support\ValueNormalizer;
use Infocyph\UID\Id;

/**
 * Application-facing runtime control and signal contract.
 *
 * @api
 */
final readonly class RuntimeControl
{
    private const int MAX_FILE_BYTES = 1_048_576;

    public function __construct(private Application $application) {}

    /**
     * @throws \InvalidArgumentException
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     */
    public function changed(string $scope, ?string $name, string $baseline): bool
    {
        return !hash_equals($baseline, $this->token($scope, $name));
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws \Throwable
     */
    public function signal(string $scope, ?string $name = null): string
    {
        $scope = $this->key($scope, $name);
        $token = Id::uuid7();

        $this->mutate(static function (array $state) use ($scope, $token): array {
            $state[$scope] = [
                'token' => $token,
                'signaled_at' => gmdate(DATE_ATOM),
            ];

            return $state;
        });

        return $token;
    }

    /**
     * @return array<string,array{token:string,signaled_at:string}>
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function status(): array
    {
        return $this->read();
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     */
    public function token(string $scope, ?string $name = null): string
    {
        return $this->read()[$this->key($scope, $name)]['token'] ?? '';
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     */
    private function cache(): \Infocyph\CacheLayer\Cache\CacheInterface
    {
        return $this->application->make(CacheManager::class)->store($this->cacheStore());
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function cacheKey(): string
    {
        return FoundationCacheKey::fingerprint(
            'runtime-state',
            'runtime-control',
            $this->logicalCacheKey(),
        );
    }

    private function cacheStore(): ?string
    {
        $store = $this->application->config()->get('operations.runtime_control.store');

        return is_string($store) && $store !== '' ? $store : null;
    }

    /**
     * @throws \UnexpectedValueException
     */
    private function driver(): string
    {
        $driver = strtolower(ValueNormalizer::string(
            $this->application->config()->get('operations.runtime_control.driver', 'file'),
            'file',
        ));
        if (!in_array($driver, ['file', 'cache'], true)) {
            throw new \UnexpectedValueException('operations.runtime_control.driver must be file or cache.');
        }

        return $driver;
    }

    /**
     * @throws \RuntimeException
     */
    private function ensureDirectory(string $path): void
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Unable to create runtime-control directory "%s".', $directory));
        }
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function key(string $scope, ?string $name): string
    {
        $scope = strtolower(trim($scope));
        if (!in_array($scope, ['runtime', 'worker', 'schedule'], true)) {
            throw new \InvalidArgumentException('Runtime-control scope must be runtime, worker, or schedule.');
        }
        if ($name === null || $name === '') {
            return $scope;
        }
        if (preg_match('/^[A-Za-z0-9_.:-]{1,191}$/D', $name) !== 1) {
            throw new \InvalidArgumentException('Runtime-control name contains unsupported characters.');
        }

        return $scope . ':' . $name;
    }

    private function logicalCacheKey(): string
    {
        $key = $this->application->config()->get('operations.runtime_control.key', 'foundation:runtime-control');

        return is_string($key) && $key !== '' ? $key : 'foundation:runtime-control';
    }

    /**
     * @param callable(array<string,mixed>):array<string,mixed> $mutation
     * @throws \Throwable
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Psr\SimpleCache\InvalidArgumentException
     */
    private function mutate(callable $mutation): void
    {
        if ($this->driver() === 'cache') {
            $this->mutateCache($mutation);

            return;
        }

        $path = $this->path();
        $this->ensureDirectory($path);
        $lockPath = $path . '.lock';
        if (is_link($lockPath)) {
            throw new \RuntimeException(sprintf('Runtime-control lock path "%s" must not be a symbolic link.', $lockPath));
        }
        $stream = fopen($lockPath, 'c+b');
        if (!is_resource($stream)) {
            throw new \RuntimeException(sprintf('Unable to open runtime-control lock "%s".', $lockPath));
        }

        try {
            if (!flock($stream, LOCK_EX)) {
                throw new \RuntimeException(sprintf('Unable to lock runtime-control state "%s".', $path));
            }
            $this->write($mutation($this->read()));
        } finally {
            flock($stream, LOCK_UN);
            fclose($stream);
        }
    }

    /**
     * @param callable(array<string,mixed>):array<string,mixed> $mutation
     * @throws \Throwable
     */
    private function mutateCache(callable $mutation): void
    {
        $lock = $this->application->make(CacheLayerFactory::class)->lock();
        $handle = $lock->acquire(
            FoundationCacheKey::fingerprint(
                'runtime-lock',
                'runtime-control',
                $this->logicalCacheKey(),
            ),
            5.0,
            15.0,
        );
        if ($handle === null) {
            throw new \RuntimeException('Unable to acquire the runtime-control update lock.');
        }

        $primaryFailure = null;

        try {
            $this->write($mutation($this->read()));
        } catch (\Throwable $exception) {
            $primaryFailure = $exception;

            throw $exception;
        } finally {
            try {
                $lock->release($handle);
            } catch (\Throwable $cleanupFailure) {
                if ($primaryFailure === null) {
                    throw $cleanupFailure;
                }
            }
        }
    }

    private function path(): string
    {
        $configured = $this->application->config()->get(
            'operations.runtime_control.path',
            'storage/framework/runtime-control.json',
        );
        $configured = is_string($configured) && $configured !== ''
            ? $configured
            : 'storage/framework/runtime-control.json';

        return preg_match('/^(?:[A-Z]:[\\\\\/]|\\\\\\\\|\/)/i', $configured) === 1
            ? $configured
            : $this->application->basePath(trim($configured, DIRECTORY_SEPARATOR));
    }

    /**
     * @return array<string,array{token:string,signaled_at:string}>
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function read(): array
    {
        if ($this->driver() === 'cache') {
            return $this->validateState($this->cache()->get($this->cacheKey(), []));
        }

        $path = $this->path();
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new \RuntimeException('Invalid runtime-control state file.');
        }
        if (!is_file($path)) {
            return [];
        }
        $contents = file_get_contents($path, length: self::MAX_FILE_BYTES + 1);
        if (!is_string($contents) || $contents === '') {
            throw new \RuntimeException('Runtime-control state is corrupt or unreadable.');
        }
        if (strlen($contents) > self::MAX_FILE_BYTES) {
            throw new \RuntimeException('Runtime-control state exceeds the file size limit.');
        }

        try {
            $decoded = json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \RuntimeException('Runtime-control state is corrupt.', 0, $exception);
        }

        return $this->validateState($decoded);
    }

    /**
     * @return array<string,array{token:string,signaled_at:string}>
     * @throws \RuntimeException
     */
    private function validateState(mixed $state): array
    {
        if (!is_array($state)) {
            throw new \RuntimeException('Runtime-control state is corrupt.');
        }

        $validated = [];
        foreach ($state as $scope => $entry) {
            if (!is_string($scope) || preg_match('/^(?:runtime|worker|schedule)(?::[A-Za-z0-9_.:-]{1,191})?$/D', $scope) !== 1 || !is_array($entry)) {
                throw new \RuntimeException('Runtime-control state is corrupt.');
            }

            $token = $entry['token'] ?? null;
            $signaledAt = $entry['signaled_at'] ?? null;
            if (!is_string($token) || $token === '' || !is_string($signaledAt) || $signaledAt === '') {
                throw new \RuntimeException('Runtime-control state is corrupt.');
            }

            $validated[$scope] = ['token' => $token, 'signaled_at' => $signaledAt];
        }

        return $validated;
    }

    /**
     * @param array<string,mixed> $state
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function write(array $state): void
    {
        if ($this->driver() === 'cache') {
            if (!$this->cache()->set($this->cacheKey(), $state)) {
                throw new \RuntimeException('Cache backend rejected runtime-control state.');
            }

            return;
        }

        $path = $this->path();
        $this->ensureDirectory($path);
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $payload = json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        if (strlen($payload) > self::MAX_FILE_BYTES) {
            throw new \RuntimeException('Runtime-control state exceeds the file size limit.');
        }

        try {
            if (file_put_contents($temporary, $payload, LOCK_EX) !== strlen($payload)) {
                throw new \RuntimeException(sprintf('Unable to stage runtime-control state "%s".', $temporary));
            }
            if (!rename($temporary, $path)) {
                throw new \RuntimeException(sprintf('Unable to activate runtime-control state "%s".', $path));
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
