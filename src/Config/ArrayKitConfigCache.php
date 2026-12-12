<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Config;

use Infocyph\ArrayKit\Config\Config;
use Infocyph\ArrayKit\Config\LazyFileConfig;

final class ArrayKitConfigCache
{
    public const string SINGLE_FILE = 'config.php';

    /** @return array<string,mixed>|null */
    public function loadSingle(string $path): ?array
    {
        $config = new Config();

        try {
            if (!$config->loadCache($path)) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        $items = [];
        foreach ($config->all() as $key => $value) {
            if (is_string($key)) {
                $items[$key] = $value;
            }
        }

        return $items;
    }

    /**
     * @param array<string,mixed> $config
     * @return list<string>
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function writeSharded(array $config, string $directory): array
    {
        $this->assertPublicationRoot($directory);
        $this->assertNativeGenerationsSafe($directory);
        $namespaces = [];
        foreach ($config as $namespace => $value) {
            if (preg_match('/^[A-Za-z0-9_-]+$/D', $namespace) !== 1 || in_array($namespace, ['__manifest', '__flat'], true)) {
                throw new \InvalidArgumentException(sprintf('Configuration namespace "%s" is not supported by the sharded cache; use single mode.', $namespace));
            }
            if (is_array($value)) {
                $namespaces[] = $namespace;
            }
        }
        sort($namespaces);

        $native = new LazyFileConfig(
            directory: $directory,
            items: array_intersect_key($config, array_fill_keys($namespaces, true)),
            namespaceCacheDirectory: $directory,
        );
        $native->warmNamespaceCache($namespaces);

        $active = $this->activeCacheDirectory($directory);
        $files = glob($active . DIRECTORY_SEPARATOR . '*.php');
        if ($files === false) {
            throw new \RuntimeException('Unable to enumerate the compiled configuration generation.');
        }
        $stale = [];
        foreach ($files as $file) {
            $namespace = pathinfo($file, PATHINFO_FILENAME);
            if (!in_array($namespace, $namespaces, true)) {
                $stale[] = $namespace;
            }
        }
        if ($stale !== []) {
            // Native warming is incremental; a complete Foundation cache must
            // not retain namespaces removed from its new manifest.
            $native->flushNamespaceCache($stale);
            $active = $this->activeCacheDirectory($directory);
        }

        foreach ($namespaces as $namespace) {
            $this->validateNamespace($active, $namespace);
        }
        $this->removeStaleFiles($directory, $namespaces);

        return $namespaces;
    }

    /**
     * @param array<string,mixed> $config
     * @throws \RuntimeException
     */
    public function writeSingle(array $config, string $directory): void
    {
        $this->assertPublicationRoot($directory);
        $this->assertNativeGenerationsSafe($directory);

        $native = new Config();
        if (!$native->loadArray($config)) {
            throw new \RuntimeException('Unable to materialize ArrayKit single config cache payload.');
        }

        $path = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . self::SINGLE_FILE;
        if (!$native->exportCache($path) || !is_file($path) || !chmod($path, 0640)) {
            throw new \RuntimeException(sprintf(
                'Unable to publish ArrayKit single config cache "%s".',
                $path,
            ));
        }

        $materialized = $this->loadSingle($path);
        if ($materialized === null) {
            throw new \RuntimeException(sprintf(
                'Unable to validate ArrayKit single config cache "%s".',
                $path,
            ));
        }

        ConfigExportValidator::assertExportable($materialized);

        // Once the single cache is valid, remove only verified native artifacts.
        $this->removeStaleFiles($directory, [pathinfo(self::SINGLE_FILE, PATHINFO_FILENAME)]);
        $this->retireNativeGenerationPointer($directory);
    }

    /**
     * @throws \RuntimeException
     */
    private function activeCacheDirectory(string $directory): string
    {
        $root = rtrim($directory, DIRECTORY_SEPARATOR);
        $pointer = $root . DIRECTORY_SEPARATOR . '.arraykit-generation';
        if (!is_file($pointer)) {
            return $root;
        }

        $generation = trim((string) file_get_contents($pointer));
        if (preg_match('/^\\.arraykit-gen-[a-f0-9]+$/', $generation) !== 1) {
            throw new \RuntimeException('ArrayKit namespace cache generation pointer is invalid.');
        }

        $active = $root . DIRECTORY_SEPARATOR . $generation;
        if (!is_dir($active) || is_link($active)) {
            throw new \RuntimeException('ArrayKit namespace cache generation is not a trusted directory.');
        }

        return $active;
    }

    /**
     * @throws \RuntimeException
     */
    private function assertNativeGenerationDirectory(string $generation): void
    {
        if (is_link($generation) || !is_dir($generation)) {
            throw new \RuntimeException('ArrayKit cache generation cannot be a symbolic link or non-directory.');
        }

        $entries = scandir($generation);
        if ($entries === false) {
            throw new \RuntimeException('Unable to inspect ArrayKit namespace cache generation.');
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $generation . DIRECTORY_SEPARATOR . $entry;
            if (is_link($path) || !is_file($path) || !str_ends_with($entry, '.php')) {
                throw new \RuntimeException('ArrayKit generation contains an unsafe file or symbolic link.');
            }
        }
    }

    /**
     * @throws \RuntimeException
     */
    private function assertNativeGenerationPointer(string $root): void
    {
        $pointer = $root . DIRECTORY_SEPARATOR . '.arraykit-generation';
        if (is_link($pointer)) {
            throw new \RuntimeException('ArrayKit generation pointer cannot be a symbolic link.');
        }
        if (file_exists($pointer)) {
            if (!is_file($pointer)) {
                throw new \RuntimeException('ArrayKit generation pointer must be a regular file.');
            }
            $this->activeCacheDirectory($root);
        }
    }

    /** @throws \RuntimeException */
    private function assertNativeGenerationsSafe(string $directory): void
    {
        $root = rtrim($directory, DIRECTORY_SEPARATOR);
        $this->assertNativeGenerationPointer($root);

        $generations = glob($root . DIRECTORY_SEPARATOR . '.arraykit-gen-*');
        if ($generations === false) {
            throw new \RuntimeException('Unable to enumerate ArrayKit cache generations.');
        }

        foreach ($generations as $generation) {
            $this->assertNativeGenerationDirectory($generation);
        }
    }

    /**
     * @throws \RuntimeException
     */
    private function assertPublicationRoot(string $directory): void
    {
        if (is_link($directory)) {
            throw new \RuntimeException('ArrayKit configuration cache publication root cannot be a symbolic link.');
        }
    }

    /**
     * @param list<string> $namespaces
     * @throws \RuntimeException
     */
    private function removeStaleFiles(string $directory, array $namespaces): void
    {
        $keep = array_fill_keys([
            ...$namespaces,
            '__manifest',
        ], true);

        $files = glob(rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*.php');
        if ($files === false) {
            throw new \RuntimeException('Unable to enumerate stale configuration cache artifacts.');
        }

        foreach ($files as $file) {
            if (!isset($keep[pathinfo($file, PATHINFO_FILENAME)]) && !unlink($file)) {
                throw new \RuntimeException(sprintf(
                    'Unable to remove stale config cache artifact "%s".',
                    $file,
                ));
            }
        }
    }

    /**
     * Existing readers may be pinned to an older ArrayKit generation. Never
     * delete those directories during an in-place cache mode transition.
     * Release-owned generation garbage collection follows the host's lease.
     * @throws \RuntimeException
     */
    private function retireNativeGenerationPointer(string $directory): void
    {
        $pointer = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.arraykit-generation';
        if (is_file($pointer) && !unlink($pointer)) {
            throw new \RuntimeException('Unable to retire obsolete ArrayKit generation pointer.');
        }
    }

    /**
     * @throws \RuntimeException
     */
    private function validateNamespace(string $directory, string $namespace): void
    {
        $file = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $namespace . '.php';
        if (!is_file($file) || !chmod($file, 0640)) {
            throw new \RuntimeException(sprintf(
                'Unable to finalize ArrayKit namespace config cache "%s".',
                $file,
            ));
        }

        try {
            $materialized = require $file;
        } catch (\Throwable $exception) {
            throw new \RuntimeException(sprintf(
                'Unable to validate ArrayKit namespace config cache "%s".',
                $file,
            ), previous: $exception);
        }
        if (!is_array($materialized)) {
            throw new \RuntimeException(sprintf(
                'ArrayKit namespace config cache "%s" did not return an array.',
                $file,
            ));
        }

        ConfigExportValidator::assertExportable([$namespace => $materialized]);
    }
}
