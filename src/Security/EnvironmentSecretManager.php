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
        $path = $this->application->basePath('.env');
        if (is_link($path)) {
            throw new \RuntimeException(sprintf('Environment file "%s" must not be a symbolic link.', $path));
        }

        $contents = $this->read($path, 'environment');
        $updated = $this->withGeneratedSecret($contents, $force, false);
        if (!is_string($updated)) {
            throw new \LogicException('Secret rotation must produce updated environment contents.');
        }

        $this->write($path, $updated);
        $this->configCache->clear();

        return $path;
    }

    /**
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    public function install(): string
    {
        $path = $this->application->basePath('.env');
        if (is_link($path)) {
            throw new \RuntimeException(sprintf('Environment file "%s" must not be a symbolic link.', $path));
        }

        $exists = is_file($path);
        $contents = $exists
            ? $this->read($path, 'environment')
            : $this->read($this->application->basePath('.env.example'), 'environment example');
        $updated = $this->withGeneratedSecret($contents, !$exists, $exists);
        if (is_string($updated)) {
            $this->write($path, $updated);
            $this->configCache->clear();
        } elseif (!chmod($path, 0600)) {
            throw new \RuntimeException(sprintf('Unable to secure environment file "%s".', $path));
        }

        return $path;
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
