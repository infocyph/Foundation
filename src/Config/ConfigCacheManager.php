<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Config;

use Infocyph\Foundation\Application\Application;
use Infocyph\Foundation\Application\ProviderFileLoader;
use Infocyph\Foundation\Application\ServiceProviderInterface;
use Infocyph\Foundation\Filesystem\PathManager;

/**
 * Application-owned configuration cache publication and cleanup.
 *
 * @api
 */
final readonly class ConfigCacheManager
{
    public function __construct(private Application $application) {}

    /** @throws \RuntimeException */
    public function clear(string $path = 'bootstrap/cache/config'): bool
    {
        $directory = $this->path($path);
        if (!is_dir($directory) && !is_link($directory)) {
            return false;
        }

        $lock = $this->lock($directory);

        try {
            clearstatcache(true, $directory);
            if (!is_dir($directory) && !is_link($directory)) {
                return false;
            }

            $this->removeDirectory($directory);

            return true;
        } finally {
            fclose($lock);
        }
    }

    public function path(string $path = 'bootstrap/cache/config'): string
    {
        $path = $path !== '' ? $path : 'bootstrap/cache/config';

        return PathManager::isAbsolute($path)
            ? rtrim($path, DIRECTORY_SEPARATOR)
            : $this->application->basePath(trim($path, DIRECTORY_SEPARATOR));
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \Infocyph\Foundation\Exception\BootstrapException
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     */
    public function write(string $path = 'bootstrap/cache/config', ?string $type = null): string
    {
        $directory = $this->path($path);
        if (is_link($directory)) {
            throw new \RuntimeException('Configuration cache publication root cannot be a symbolic link.');
        }

        $loader = new ConfigLoader();
        $config = $loader->load([
            'base_path' => $this->application->basePath(),
            '_config_cache' => false,
        ]);
        $compiled = $config->all();
        $configuredProviders = $compiled['providers'] ?? [];
        if (!is_array($configuredProviders)) {
            throw new \RuntimeException('Configured providers must be a grouped provider array.');
        }
        $compiled['providers'] = $this->compiledProviders(
            $configuredProviders,
            new ProviderFileLoader($this->application->paths())->groups(),
        );
        $staging = $directory . '.building.' . bin2hex(random_bytes(6));
        $backup = $directory . '.previous.' . bin2hex(random_bytes(6));

        try {
            $cacheType = $loader->writeCache(
                new ConfigRepository($compiled),
                $staging,
                $type,
                $this->application->basePath(),
            );
            $lock = $this->lock($directory);

            try {
                clearstatcache(true, $directory);
                $this->publish($directory, $staging, $backup);
                $this->removeDirectory($backup);
            } finally {
                fclose($lock);
            }

            return $cacheType;
        } finally {
            $this->removeDirectory($staging);
        }
    }

    /**
     * @param array<array-key, mixed> $configured
     * @param array{common:list<class-string<ServiceProviderInterface>>,web:list<class-string<ServiceProviderInterface>>,cli:list<class-string<ServiceProviderInterface>>,worker:list<class-string<ServiceProviderInterface>>,scheduler:list<class-string<ServiceProviderInterface>>} $fromFile
     * @return array{common:list<class-string<ServiceProviderInterface>>,web:list<class-string<ServiceProviderInterface>>,cli:list<class-string<ServiceProviderInterface>>,worker:list<class-string<ServiceProviderInterface>>,scheduler:list<class-string<ServiceProviderInterface>>}
     * @throws \RuntimeException
     */
    private function compiledProviders(array $configured, array $fromFile): array
    {
        foreach (array_keys($configured) as $group) {
            if (!array_key_exists($group, $fromFile)) {
                throw new \RuntimeException(sprintf('Configured providers contain unsupported group "%s".', (string) $group));
            }
        }

        $compiled = [];
        foreach (['common', 'web', 'cli', 'worker', 'scheduler'] as $group) {
            $groupProviders = [];
            $providers = array_key_exists($group, $configured) ? $configured[$group] : [];
            if (!is_array($providers)) {
                throw new \RuntimeException(sprintf(
                    'Configuration value "providers.%s" must be an array of service-provider class strings.',
                    $group,
                ));
            }

            foreach ([...$providers, ...$fromFile[$group]] as $index => $provider) {
                $class = $this->providerClass($group, $index, $provider);
                $groupProviders[$class] = $class;
            }
            $compiled[$group] = array_values($groupProviders);
        }

        return $compiled;
    }

    /**
     * Serialize cooperating cache writers and clear operations using a stable sibling inode.
     *
     * @return resource
     * @throws \RuntimeException
     */
    private function lock(string $directory)
    {
        $path = $directory . '.lock';
        if (is_link($path)) {
            throw new \RuntimeException('Configuration cache lock cannot be a symbolic link.');
        }

        $handle = fopen($path, 'c+');
        if (!is_resource($handle)) {
            throw new \RuntimeException('Unable to open the configuration cache lock.');
        }

        $locked = false;

        try {
            $locked = flock($handle, LOCK_EX | LOCK_NB);
            if (!$locked) {
                throw new \RuntimeException('Another configuration cache operation is in progress.');
            }

            return $handle;
        } finally {
            if (!$locked) {
                fclose($handle);
            }
        }
    }

    /**
     * @return class-string<ServiceProviderInterface>
     * @throws \RuntimeException
     */
    private function providerClass(string $group, int|string $index, mixed $provider): string
    {
        $path = sprintf('providers.%s.%s', $group, (string) $index);
        if (!is_string($provider) || trim($provider) === '') {
            throw new \RuntimeException(sprintf(
                'Configuration value "%s" must be a non-empty service-provider class string.',
                $path,
            ));
        }
        if (!class_exists($provider) || !is_subclass_of($provider, ServiceProviderInterface::class)) {
            throw new \RuntimeException(sprintf(
                'Configuration value "%s" must reference a loadable %s implementation; "%s" is invalid.',
                $path,
                ServiceProviderInterface::class,
                $provider,
            ));
        }

        /** @var class-string<ServiceProviderInterface> $provider */
        return $provider;
    }

    /**
     * @throws \RuntimeException
     */
    private function publish(string $directory, string $staging, string $backup): void
    {
        $parent = dirname($directory);
        if (!is_dir($parent) && !mkdir($parent, 0775, true) && !is_dir($parent)) {
            throw new \RuntimeException(sprintf('Unable to create config cache parent "%s".', $parent));
        }

        if (is_link($directory)) {
            throw new \RuntimeException('Configuration cache publication root cannot be a symbolic link.');
        }

        $hadCurrent = is_dir($directory);
        if ($hadCurrent && !rename($directory, $backup)) {
            throw new \RuntimeException(sprintf('Unable to stage current config cache "%s".', $directory));
        }
        $failure = null;

        try {
            if (rename($staging, $directory)) {
                return;
            }
        } catch (\Throwable $exception) {
            // A host error handler may promote a filesystem warning to an exception.
            $failure = $exception;
        }

        if ($hadCurrent) {
            try {
                $restored = rename($backup, $directory);
            } catch (\Throwable $exception) {
                $restored = false;
                $failure ??= $exception;
            }
            if (!$restored) {
                throw new \RuntimeException(
                    sprintf(
                        'Unable to publish or restore config cache "%s"; previous cache retained at "%s".',
                        $directory,
                        $backup,
                    ),
                    previous: $failure,
                );
            }
        }

        throw new \RuntimeException(sprintf('Unable to publish config cache "%s".', $directory), previous: $failure);
    }

    /**
     * @throws \RuntimeException
     */
    private function removeDirectory(string $directory): void
    {
        if (is_link($directory) || is_file($directory)) {
            if (!unlink($directory)) {
                throw new \RuntimeException(sprintf('Unable to remove config cache path "%s".', $directory));
            }

            return;
        }
        if (!is_dir($directory)) {
            return;
        }

        $entries = scandir($directory);
        if ($entries === false) {
            throw new \RuntimeException(sprintf('Unable to read config cache directory "%s".', $directory));
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $this->removeDirectory($directory . DIRECTORY_SEPARATOR . $entry);
        }
        if (!rmdir($directory)) {
            throw new \RuntimeException(sprintf('Unable to remove config cache directory "%s".', $directory));
        }
    }
}
