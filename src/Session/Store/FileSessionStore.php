<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Session\Store;

use Closure;
use Infocyph\Foundation\Session\SessionPayload;
use Infocyph\Foundation\Session\SessionStoreInterface;

final readonly class FileSessionStore implements SessionStoreInterface
{
    public function __construct(private string $directory) {}

    /**
     * @throws \RuntimeException
     */
    #[\Override]
    public function delete(string $id): void
    {
        $path = $this->path($id);
        if (is_file($path) && !self::filesystem(static fn(): bool => unlink($path))) {
            throw new \RuntimeException(sprintf('Unable to delete session file "%s".', $path));
        }
    }

    /**
     * @throws \RuntimeException
     */
    #[\Override]
    public function load(string $id, int $now): ?SessionPayload
    {
        $path = $this->path($id);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new \RuntimeException('Invalid browser session file.');
        }
        if (!is_file($path)) {
            return null;
        }

        $contents = self::filesystem(static fn(): string|false => file_get_contents($path));
        if (!is_string($contents)) {
            throw new \RuntimeException('Unable to read the browser session file.');
        }

        $payload = SessionPayload::fromJson($contents);
        if ($payload === null || $payload->expiresAt <= $now) {
            $this->delete($id);

            return null;
        }

        return $payload;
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
            if (!$file instanceof \SplFileInfo || !$this->isPrunable($file, $now)) {
                continue;
            }

            if (self::filesystem(static fn(): bool => unlink($file->getPathname())) && ++$pruned >= $limit) {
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
        $temporary = self::filesystem(fn(): string|false => tempnam($this->directory, '.session-'));
        if (!is_string($temporary)) {
            throw new \RuntimeException(sprintf('Unable to create a temporary session file in "%s".', $this->directory));
        }

        try {
            $contents = $payload->toJson();
            $written = self::filesystem(static fn(): int|false => file_put_contents(
                $temporary,
                $contents,
                LOCK_EX,
            ));
            $renamed = $written === strlen($contents)
                && self::filesystem(static fn(): bool => chmod($temporary, 0600))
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

    private function isPrunable(\SplFileInfo $file, int $now): bool
    {
        if ($file->isLink() || !$file->isFile() || !str_ends_with($file->getFilename(), '.json')) {
            return false;
        }

        $contents = self::filesystem(static fn(): string|false => file_get_contents($file->getPathname()));
        if (!is_string($contents)) {
            return false;
        }

        $decoded = json_decode($contents, true);
        $expiresAt = is_array($decoded) ? ($decoded['expires_at'] ?? null) : null;

        return !is_int($expiresAt) || $expiresAt <= $now;
    }

    private function path(string $id): string
    {
        return rtrim($this->directory, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . hash('sha3-256', "foundation.session.file\0" . $id)
            . '.json';
    }
}
