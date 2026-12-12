<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Release;

/** Local filesystem syntax shared by independently callable deployment boundaries. */
final class ReleasePath
{
    /**
     * Reject non-local path syntax without granting include or shell authority.
     *
     * @throws \InvalidArgumentException
     */
    public static function assertLocal(string $root): void
    {
        if ($root === '') {
            throw new \InvalidArgumentException('Foundation release root must not be empty.');
        }

        $normalized = str_replace('\\', '/', trim($root, ' '));
        if (
            preg_match('/[\x00-\x1f\x7f]/', $root) === 1
            || str_starts_with($normalized, '//')
            || str_contains($normalized, '://')
            || (preg_match('/^[a-z][a-z0-9+.-]*:/i', $normalized) === 1
                && preg_match('/^[a-z]:\//i', $normalized) !== 1)
        ) {
            throw new \InvalidArgumentException('Foundation release root must be a local filesystem path.');
        }
    }

    /**
     * @throws \RuntimeException
     */
    public static function generationsDirectory(string $releaseRoot): string
    {
        $directory = $releaseRoot . DIRECTORY_SEPARATOR . 'generations';
        if (is_link($directory)) {
            throw new \RuntimeException('Foundation generations directory must not be a symbolic link.');
        }

        return $directory;
    }

    /**
     * @throws \RuntimeException
     */
    public static function rejectLink(string $path): string
    {
        if (is_link($path)) {
            throw new \RuntimeException('Foundation release-owned path must not be a symbolic link.');
        }

        return $path;
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function root(string $path): string
    {
        self::assertLocal($path);
        $path = rtrim($path, DIRECTORY_SEPARATOR);
        if ($path === '') {
            throw new \InvalidArgumentException('Foundation release root must not be empty.');
        }

        return $path;
    }
}
