<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Session\Store;

use Closure;
use Infocyph\Foundation\Session\SessionPayload;
use Infocyph\Foundation\Session\SessionStoreInterface;

final readonly class FileSessionStore implements SessionStoreInterface
{
    /** @throws \InvalidArgumentException */
    public function __construct(private string $directory, private int $maxPayloadBytes = 65_536)
    {
        if ($maxPayloadBytes <= 0) {
            throw new \InvalidArgumentException('Browser session payload limit must be positive.');
        }
    }

    /**
     * @throws \RuntimeException
     */
    #[\Override]
    public function delete(string $id): void
    {
        $path = $this->path($id);
        if (!is_dir($this->directory)) {
            return;
        }
        $lock = $this->lock($path);

        try {
            $this->deletePath($path);
        } finally {
            fclose($lock);
        }
    }

    /**
     * @throws \RuntimeException
     */
    #[\Override]
    public function load(string $id, int $now): ?SessionPayload
    {
        $path = $this->path($id);
        if (!is_dir($this->directory)) {
            return null;
        }
        $lock = $this->lock($path);

        try {
            return $this->loadPath($path, $now);
        } finally {
            fclose($lock);
        }
    }

    #[\Override]
    public function prune(int $now, int $limit = 1_000): int
    {
        if ($limit <= 0 || !is_dir($this->directory)) {
            return 0;
        }

        $iterator = new \FilesystemIterator($this->directory, \FilesystemIterator::SKIP_DOTS);
        $pruned = 0;
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !preg_match('/^[a-f0-9]{64}\.json$/D', $file->getFilename())) {
                continue;
            }

            if ($this->prunePath($file->getPathname(), $now) && ++$pruned >= $limit) {
                break;
            }
        }

        return $pruned;
    }

    /**
     * @throws \RuntimeException
     */
    #[\Override]
    public function save(string $id, SessionPayload $payload): void
    {
        $this->ensureDirectory();
        $path = $this->path($id);
        $lock = $this->lock($path);

        try {
            $this->savePath($path, $payload);
        } finally {
            fclose($lock);
        }
    }

    /**
     * @template TResult
     * @param Closure $operation Filesystem operation guarded by the session lock.
     * @phpstan-param Closure():TResult $operation
     * @psalm-param Closure():TResult $operation
     * @return mixed Filesystem operation result.
     * @phpstan-return TResult
     * @psalm-return TResult
     */
    private static function filesystem(Closure $operation): mixed
    {
        set_error_handler(static fn(): bool => true);

        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    /** @throws \RuntimeException */
    private function deletePath(string $path): void
    {
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new \RuntimeException('Invalid browser session file.');
        }
        if (is_file($path) && !self::filesystem(static fn(): bool => unlink($path))) {
            throw new \RuntimeException(sprintf('Unable to delete session file "%s".', $path));
        }
    }

    /**
     * @throws \RuntimeException
     */
    private function ensureDirectory(): void
    {
        if (is_dir($this->directory)) {
            return;
        }

        $created = self::filesystem(fn(): bool => mkdir($this->directory, 0700, true));
        if ($created || is_dir($this->directory)) {
            return;
        }

        throw new \RuntimeException(sprintf('Unable to create session directory "%s".', $this->directory));
    }

    /** @throws \RuntimeException */
    private function loadPath(string $path, int $now): ?SessionPayload
    {
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new \RuntimeException('Invalid browser session file.');
        }
        if (!is_file($path)) {
            return null;
        }

        $contents = $this->readPath($path);
        if (!is_string($contents)) {
            throw new \RuntimeException('Unable to read the browser session file.');
        }

        if (strlen($contents) > $this->maxPayloadBytes) {
            throw new \RuntimeException('Browser session file exceeds the payload limit.');
        }

        $payload = SessionPayload::fromJson($contents);
        if ($payload === null || $payload->expiresAt <= $now) {
            $this->deletePath($path);

            return null;
        }

        return $payload;
    }

    /**
     * A bounded set of stable, local lock inodes prevents stale read/delete
     * races with cooperating writers. Never remove these while serving traffic.
     *
     * @return resource
     * @throws \RuntimeException
     */
    private function lock(string $path)
    {
        $lockPath = $this->directory . DIRECTORY_SEPARATOR . '.session-lock-' . substr(basename($path), 0, 2);
        if (is_link($lockPath) || (file_exists($lockPath) && !is_file($lockPath))) {
            throw new \RuntimeException('Invalid browser session file lock.');
        }

        $handle = self::filesystem(static fn() => fopen($lockPath, 'c'));
        if (!is_resource($handle)) {
            throw new \RuntimeException('Unable to open browser session file lock.');
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            throw new \RuntimeException('Browser session file lock is busy.');
        }

        return $handle;
    }

    private function path(string $id): string
    {
        return rtrim($this->directory, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . hash('sha3-256', "foundation.session.file\0" . $id)
            . '.json';
    }

    private function prunePath(string $path, int $now): bool
    {
        try {
            $lock = $this->lock($path);
        } catch (\RuntimeException) {
            return false;
        }

        try {
            clearstatcache(true, $path);
            if (is_link($path) || !is_file($path)) {
                return false;
            }
            $contents = $this->readPath($path);
            if (!is_string($contents) || strlen($contents) > $this->maxPayloadBytes) {
                return false;
            }
            $payload = SessionPayload::fromJson($contents);

            return ($payload === null || $payload->expiresAt <= $now)
                && self::filesystem(static fn(): bool => unlink($path));
        } finally {
            fclose($lock);
        }
    }

    private function readPath(string $path): string|false
    {
        $limit = max(1, min($this->maxPayloadBytes, PHP_INT_MAX - 1)) + 1;

        return self::filesystem(static fn(): string|false => file_get_contents($path, length: $limit));
    }

    /**
     * @throws \RuntimeException
     */
    private function savePath(string $path, SessionPayload $payload): void
    {
        $temporary = self::filesystem(fn(): string|false => tempnam($this->directory, '.session-'));
        if (!is_string($temporary)) {
            throw new \RuntimeException(sprintf('Unable to create a temporary session file in "%s".', $this->directory));
        }

        try {
            if (realpath(dirname($temporary)) !== realpath($this->directory) || !self::filesystem(static fn(): bool => chmod($temporary, 0600))) {
                throw new \RuntimeException('Unable to secure browser session staging file.');
            }
            $contents = $payload->toJson();
            if (strlen($contents) > $this->maxPayloadBytes) {
                throw new \RuntimeException('Browser session file exceeds the payload limit.');
            }
            $written = self::filesystem(static fn(): int|false => file_put_contents(
                $temporary,
                $contents,
                LOCK_EX,
            ));
            $renamed = $written === strlen($contents)
                && self::filesystem(static fn(): bool => rename($temporary, $path));
            if (!$renamed) {
                throw new \RuntimeException(sprintf('Unable to write session file "%s".', $path));
            }
        } finally {
            if (is_file($temporary)) {
                self::filesystem(static fn(): bool => unlink($temporary));
            }
        }
    }
}
