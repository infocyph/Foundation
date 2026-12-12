<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Security;

use Infocyph\ArrayKit\Config\EnvParser;
use Infocyph\Foundation\Application\Application;
use Infocyph\Foundation\Config\ConfigCacheManager;

final readonly class EnvironmentSecretManager
{
    private const string VARIABLE = 'AUTH_TOKEN_SECRET';

    public function __construct(
        private Application $application,
        private ConfigCacheManager $configCache,
    ) {}

    /**
     * @throws \LogicException
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    public function generate(bool $force = false): string
    {
        return $this->update(false, $force);
    }

    /**
     * @throws \LogicException
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    public function install(): string
    {
        return $this->update(true, false);
    }

    /**
     * @return resource
     * @throws \RuntimeException
     */
    private function lock(string $path)
    {
        $lockPath = $path . '.lock';
        if (is_link($lockPath) || (file_exists($lockPath) && !is_file($lockPath))) {
            throw new \RuntimeException('Environment secret lock must be a regular file.');
        }

        $handle = fopen($lockPath, 'c');
        if (!is_resource($handle)) {
            throw new \RuntimeException('Unable to open the environment secret lock.');
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            throw new \RuntimeException('Another environment secret operation is in progress.');
        }

        return $handle;
    }

    /**
     * @throws \RuntimeException
     */
    private function publish(string $path, string $contents): void
    {
        $this->write($path, $contents);

        try {
            $this->configCache->clear();
        } catch (\RuntimeException $exception) {
            throw new \RuntimeException(
                'Environment secret was published, but configuration cache invalidation failed. Clear the cache before resuming service.',
                previous: $exception,
            );
        }
    }

    /**
     * @throws \RuntimeException
     */
    private function read(string $path, string $label): string
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException(sprintf('Unable to read %s file "%s".', $label, $path));
        }
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new \RuntimeException(sprintf('Unable to read %s file "%s".', $label, $path));
        }

        return $contents;
    }

    /**
     * @throws \LogicException
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    private function update(bool $install, bool $force): string
    {
        $path = $this->application->basePath('.env');
        $lock = $this->lock($path);

        try {
            clearstatcache(true, $path);
            if (is_link($path)) {
                throw new \RuntimeException(sprintf('Environment file "%s" must not be a symbolic link.', $path));
            }

            $this->updateLocked($path, $install, $force);

            return $path;
        } finally {
            fclose($lock);
        }
    }

    /**
     * @throws \LogicException
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    private function updateLocked(string $path, bool $install, bool $force): void
    {
        $exists = is_file($path);
        $contents = $install && !$exists
            ? $this->read($this->application->basePath('.env.example'), 'environment example')
            : $this->read($path, 'environment');
        $updated = $this->withGeneratedSecret($contents, $force || ($install && !$exists), $install && $exists);
        if (is_string($updated)) {
            $this->publish($path, $updated);

            return;
        }
        if (!$install) {
            throw new \LogicException('Secret rotation must produce updated environment contents.');
        }
        if (!chmod($path, 0600)) {
            throw new \RuntimeException(sprintf('Unable to secure environment file "%s".', $path));
        }
    }

    /**
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    private function withGeneratedSecret(string $contents, bool $force, bool $preserveExisting): ?string
    {
        $parsed = EnvParser::parseRaw($contents);
        $pattern = '/(?:^|(?<=[\r\n]))[ \t]*(?:export[ \t]+)?' . self::VARIABLE . '(?:=[^\r\n]*)?(?=[\r\n]|$)/';
        $occurrences = preg_match_all($pattern, $contents);
        if ($occurrences === false) {
            throw new \RuntimeException('Unable to inspect the authentication token secret.');
        }
        $exists = array_key_exists(self::VARIABLE, $parsed);
        if ($occurrences > 1 || $exists !== ($occurrences === 1)) {
            throw new \RuntimeException(self::VARIABLE . ' must be declared only once in .env.');
        }

        $current = $parsed[self::VARIABLE] ?? '';
        if ($current !== '' && $preserveExisting) {
            return null;
        }
        if ($current !== '' && !$force) {
            throw new \RuntimeException(self::VARIABLE . ' already exists; use --force to rotate it.');
        }

        $secret = bin2hex(random_bytes(32));
        $line = self::VARIABLE . '=' . $secret;
        $updated = $exists
            ? preg_replace($pattern, $line, $contents, 1)
            : rtrim($contents, "\r\n") . PHP_EOL . $line . PHP_EOL;
        if (!is_string($updated)) {
            throw new \RuntimeException('Unable to replace the authentication token secret.');
        }

        $parsed[self::VARIABLE] = $secret;
        if (EnvParser::parseRaw($updated) !== $parsed) {
            throw new \RuntimeException('Secret rotation would change unrelated environment declarations.');
        }

        return $updated;
    }

    /**
     * @throws \RuntimeException
     */
    private function write(string $path, string $contents): void
    {
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $handle = fopen($temporary, 'x');
        if (!is_resource($handle)) {
            throw new \RuntimeException(sprintf('Unable to create temporary environment file "%s".', $temporary));
        }

        try {
            // Exclusive creation protects the name; restrict its mode before
            // any secret byte reaches the file, regardless of process umask.
            if (!chmod($temporary, 0600)) {
                throw new \RuntimeException('Unable to secure the generated environment file.');
            }
            $permissions = fstat($handle);
            if (!is_array($permissions) || ($permissions['mode'] & 0777) !== 0600) {
                throw new \RuntimeException('Generated environment staging permissions are unsafe.');
            }

            $length = strlen($contents);
            $written = 0;
            while ($written < $length) {
                $bytes = fwrite($handle, substr($contents, $written));
                if ($bytes === false || $bytes === 0) {
                    throw new \RuntimeException('Unable to write the complete environment file.');
                }
                $written += $bytes;
            }
            if (!fflush($handle)) {
                throw new \RuntimeException('Unable to secure the generated environment file.');
            }
            fclose($handle);
            $handle = null;
            if (!rename($temporary, $path)) {
                throw new \RuntimeException(sprintf('Unable to activate environment file "%s".', $path));
            }
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
