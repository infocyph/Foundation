<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Release;

final class ActiveGeneration
{
    private const int FORMAT = 1;

    private const int MAX_POINTER_BYTES = 16_384;

    private const string POINTER = 'active.json';

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function activate(string $releaseRoot, string $generation): string
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $generation) !== 1) {
            throw new \InvalidArgumentException('Foundation generation identifier is invalid.');
        }

        $releaseRoot = ReleasePath::root($releaseRoot);
        $relativeManifest = 'generations/' . $generation . '/foundation.php';
        $manifestPath = $this->manifestPath($releaseRoot, $generation);
        $manifest = FoundationReleaseManifest::load($manifestPath);
        if (($manifest['generation'] ?? null) !== $generation) {
            throw new \RuntimeException('Foundation generation manifest identity does not match activation target.');
        }

        if (!is_dir($releaseRoot) && !mkdir($releaseRoot, 0775, true) && !is_dir($releaseRoot)) {
            throw new \RuntimeException(sprintf('Unable to create Foundation release root "%s".', $releaseRoot));
        }
        $pointerPath = ReleasePath::rejectLink($releaseRoot . DIRECTORY_SEPARATOR . self::POINTER);
        $contents = json_encode([
            'format' => self::FORMAT,
            'generation' => $generation,
            'manifest' => $relativeManifest,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $temporary = tempnam($releaseRoot, '.foundation-active-');
        if ($temporary === false) {
            throw new \RuntimeException('Unable to stage Foundation active-generation pointer.');
        }

        try {
            if (file_put_contents($temporary, $contents, LOCK_EX) !== strlen($contents)
                || !chmod($temporary, 0644)
                || !rename($temporary, $pointerPath)
            ) {
                throw new \RuntimeException('Unable to atomically activate Foundation release generation.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }

        return $pointerPath;
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function clear(string $releaseRoot): bool
    {
        $pointerPath = ReleasePath::rejectLink(ReleasePath::root($releaseRoot) . DIRECTORY_SEPARATOR . self::POINTER);
        if (!$this->exists($releaseRoot)) {
            return false;
        }
        if (!unlink($pointerPath)) {
            throw new \RuntimeException('Unable to remove Foundation active-generation pointer.');
        }

        return true;
    }

    /**
     * @return array{generation:string,manifest:string}
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    public function current(string $releaseRoot): array
    {
        $current = $this->currentPointer($releaseRoot);
        $release = FoundationReleaseManifest::load($current['manifest']);
        if (($release['generation'] ?? null) !== $current['generation']) {
            throw new \RuntimeException('Foundation active-generation pointer does not match its release manifest.');
        }

        return $current;
    }

    /**
     * Return the validated pointer without executing the generation PHP manifest.
     *
     * @return array{generation:string,manifest:string}
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    public function currentPointer(string $releaseRoot): array
    {
        $releaseRoot = ReleasePath::root($releaseRoot);
        $pointer = $this->pointer($releaseRoot);

        return [
            'generation' => $pointer['generation'],
            'manifest' => $this->manifestPath($releaseRoot, $pointer['generation']),
        ];
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function exists(string $releaseRoot): bool
    {
        $path = ReleasePath::rejectLink(ReleasePath::root($releaseRoot) . DIRECTORY_SEPARATOR . self::POINTER);
        if (file_exists($path) && !is_file($path)) {
            throw new \RuntimeException('Foundation active-generation pointer must be a regular file.');
        }

        return is_file($path);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    public function replacementRequired(string $releaseRoot, string $loadedGeneration): bool
    {
        $pointer = $this->pointer(ReleasePath::root($releaseRoot));

        return !hash_equals($loadedGeneration, $pointer['generation']);
    }

    /**
     * @throws \RuntimeException
     */
    private function manifestPath(string $releaseRoot, string $generation): string
    {
        $directory = ReleasePath::rejectLink(ReleasePath::generationsDirectory($releaseRoot) . DIRECTORY_SEPARATOR . $generation);

        return ReleasePath::rejectLink($directory . DIRECTORY_SEPARATOR . 'foundation.php');
    }

    /**
     * @return array{generation:string,manifest:string}
     * @throws \RuntimeException
     * @throws \UnexpectedValueException
     */
    private function pointer(string $releaseRoot): array
    {
        $pointerPath = ReleasePath::rejectLink($releaseRoot . DIRECTORY_SEPARATOR . self::POINTER);
        if (!is_file($pointerPath) || !is_readable($pointerPath)) {
            throw new \RuntimeException('Foundation active-generation pointer is unavailable.');
        }

        $contents = file_get_contents($pointerPath, length: self::MAX_POINTER_BYTES + 1);
        if (!is_string($contents)) {
            throw new \RuntimeException('Unable to read Foundation active-generation pointer.');
        }
        if (strlen($contents) > self::MAX_POINTER_BYTES) {
            throw new \UnexpectedValueException('Foundation active-generation pointer exceeds the supported size.');
        }
        $pointer = json_decode($contents, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($pointer) || ($pointer['format'] ?? null) !== self::FORMAT) {
            throw new \UnexpectedValueException('Foundation active-generation pointer is invalid.');
        }
        $generation = $pointer['generation'] ?? null;
        $manifest = $pointer['manifest'] ?? null;
        if (!is_string($generation)
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $generation) !== 1
            || !is_string($manifest)
            || $manifest !== 'generations/' . $generation . '/foundation.php'
        ) {
            throw new \UnexpectedValueException('Foundation active-generation pointer identity is invalid.');
        }

        return ['generation' => $generation, 'manifest' => $manifest];
    }
}
