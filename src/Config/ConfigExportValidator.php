<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Config;

use Infocyph\ArrayKit\Config\Support\EnvReference;

final class ConfigExportValidator
{
    private const int MAX_DEPTH = 64;

    /**
     * @param array<string, mixed> $config
     * @throws \RuntimeException
     */
    public static function assertCacheable(array $config): void
    {
        self::walk($config, '', 0, allowDelayed: true);
    }

    /**
     * @param array<string, mixed> $config
     * @throws \RuntimeException
     */
    public static function assertExportable(array $config): void
    {
        self::walk($config, '', 0, allowDelayed: false);
    }

    /**
     * Locate the first configuration value that cannot safely cross a fork.
     *
     * @return array{path:string,type:string}|null
     */
    public static function forkUnsafe(mixed $value, string $path = 'config', int $depth = 0): ?array
    {
        if ($depth > self::MAX_DEPTH) {
            return ['path' => $path, 'type' => 'excessive nesting'];
        }
        if (self::allowedLeaf($value, false)) {
            return null;
        }
        if (!is_array($value)) {
            return ['path' => $path, 'type' => get_debug_type($value)];
        }

        foreach ($value as $key => $entry) {
            $unsafe = self::forkUnsafe($entry, $path . '.' . $key, $depth + 1);
            if ($unsafe !== null) {
                return $unsafe;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function isExportable(array $config): bool
    {
        try {
            self::assertExportable($config);
        } catch (\RuntimeException) {
            return false;
        }

        return true;
    }

    /**
     * @return list<string>|null
     */
    public static function validatedNamespaces(mixed $values): ?array
    {
        if (!is_array($values) || !array_is_list($values)) {
            return null;
        }

        $namespaces = [];
        foreach ($values as $namespace) {
            if (!is_string($namespace) || preg_match('/^[A-Za-z0-9_-]+$/D', $namespace) !== 1 || in_array($namespace, ['__manifest', '__flat'], true)) {
                return null;
            }
            $namespaces[] = $namespace;
        }

        return count(array_unique($namespaces)) === count($namespaces) ? $namespaces : null;
    }

    private static function allowedLeaf(mixed $value, bool $allowDelayed): bool
    {
        return $value === null
            || is_scalar($value)
            || ($allowDelayed && ($value instanceof EnvReference || $value instanceof \Closure));
    }

    /**
     * @throws \RuntimeException
     */
    private static function walk(
        mixed $value,
        string $path,
        int $depth,
        bool $allowDelayed,
    ): void {
        if ($depth > self::MAX_DEPTH) {
            throw new \RuntimeException(sprintf(
                'Configuration value "%s" exceeds the maximum cacheable nesting depth of %d.',
                $path !== '' ? $path : '<root>',
                self::MAX_DEPTH,
            ));
        }

        if (self::allowedLeaf($value, $allowDelayed)) {
            return;
        }

        if (!is_array($value)) {
            throw new \RuntimeException(sprintf(
                'Configuration value "%s" cannot be cached because %s values are not exportable. Use scalar data, arrays, or class-string descriptors instead.',
                $path !== '' ? $path : '<root>',
                get_debug_type($value),
            ));
        }

        foreach ($value as $key => $entry) {
            $segment = is_int($key) ? (string) $key : $key;
            self::walk(
                $entry,
                $path === '' ? $segment : $path . '.' . $segment,
                $depth + 1,
                $allowDelayed,
            );
        }
    }
}
