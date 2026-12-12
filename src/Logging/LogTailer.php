<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Logging;

/**
 * Application-facing log reading and following utility.
 *
 * @api
 */
final readonly class LogTailer
{
    private const int MAX_READ_BYTES = 8 * 1024 * 1024;

    /**
     * @param callable(string):void $consumer
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function follow(string $path, callable $consumer, int $sleepMicros = 250_000): void
    {
        if ($sleepMicros < 10_000 || $sleepMicros > 5_000_000) {
            throw new \InvalidArgumentException('Log follow sleep must be between 10000 and 5000000 microseconds.');
        }
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException(sprintf('Log file "%s" is not readable.', $path));
        }

        $stream = $this->open($path);

        try {
            if (fseek($stream, 0, SEEK_END) !== 0) {
                throw new \RuntimeException(sprintf('Unable to seek log file "%s".', $path));
            }

            for (;;) {
                if ($this->consumeAvailableLine($stream, $consumer)) {
                    continue;
                }

                $stream = $this->refreshStream($stream, $path);
                usleep($sleepMicros);
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * @return list<string>
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function tail(string $path, int $lines = 100): array
    {
        if ($lines < 1 || $lines > 10_000) {
            throw new \InvalidArgumentException('Log tail line count must be between 1 and 10000.');
        }
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException(sprintf('Log file "%s" is not readable.', $path));
        }

        $stream = fopen($path, 'rb');
        if (!is_resource($stream)) {
            throw new \RuntimeException(sprintf('Unable to open log file "%s".', $path));
        }

        try {
            if (fseek($stream, 0, SEEK_END) !== 0) {
                throw new \RuntimeException(sprintf('Unable to seek log file "%s".', $path));
            }
            $position = ftell($stream);
            if (!is_int($position) || $position === 0) {
                return [];
            }

            $buffer = $this->readTailBuffer($stream, $position, $lines);
            $rows = preg_split('/\R/', rtrim($buffer, "\r\n"));
            if (!is_array($rows)) {
                return [];
            }

            return array_slice($rows, -$lines);
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param resource $stream
     * @param callable(string):void $consumer
     * @throws \RuntimeException
     */
    private function consumeAvailableLine($stream, callable $consumer): bool
    {
        $line = fgets($stream, self::MAX_READ_BYTES + 1);
        if ($line === false) {
            return false;
        }
        if (strlen($line) === self::MAX_READ_BYTES && !str_ends_with($line, "\n") && !feof($stream)) {
            throw new \RuntimeException('Log line exceeds the maximum readable size of 8 MiB.');
        }

        $consumer(rtrim($line, "\r\n"));

        return true;
    }

    /**
     * @param array<int|string, mixed> $streamStat
     * @param array<int|string, mixed> $pathStat
     */
    private function identityChanged(array $streamStat, array $pathStat): bool
    {
        $streamInode = $streamStat['ino'] ?? null;
        $pathInode = $pathStat['ino'] ?? null;
        $streamDevice = $streamStat['dev'] ?? null;
        $pathDevice = $pathStat['dev'] ?? null;

        return is_int($streamInode)
            && is_int($pathInode)
            && $streamInode !== 0
            && $pathInode !== 0
            && ($streamInode !== $pathInode || $streamDevice !== $pathDevice);
    }

    /**
     * @return resource
     * @throws \RuntimeException
     */
    private function open(string $path)
    {
        $stream = fopen($path, 'rb');
        if (!is_resource($stream)) {
            throw new \RuntimeException(sprintf('Unable to open log file "%s".', $path));
        }

        return $stream;
    }

    /**
     * @param resource $stream
     * @throws \RuntimeException
     */
    private function readTailBuffer($stream, int $position, int $lines): string
    {
        $chunks = [];
        $newlines = 0;
        $remaining = self::MAX_READ_BYTES;
        while ($position > 0 && $newlines <= $lines) {
            if ($remaining === 0) {
                throw new \RuntimeException('Requested log tail exceeds the maximum readable size of 8 MiB.');
            }

            $read = min(8192, $position, $remaining);
            $position -= $read;
            if (fseek($stream, $position) !== 0) {
                throw new \RuntimeException('Unable to seek while reading log tail.');
            }
            $chunk = fread($stream, $read);
            if (!is_string($chunk) || strlen($chunk) !== $read) {
                throw new \RuntimeException('Unable to read the complete log tail chunk.');
            }
            $chunks[] = $chunk;
            $remaining -= $read;
            $newlines += substr_count($chunk, "\n");
        }

        return implode('', array_reverse($chunks));
    }

    /**
     * @param resource $stream
     * @return resource
     * @throws \RuntimeException
     */
    private function refreshStream($stream, string $path)
    {
        clearstatcache(true, $path);
        $position = ftell($stream);
        $streamStat = fstat($stream);
        $pathStat = is_file($path) ? $this->statPath($path) : false;
        if (!is_int($position) || !is_array($streamStat) || !is_array($pathStat)) {
            return $stream;
        }

        if ($this->identityChanged($streamStat, $pathStat)) {
            // Retain the current stream if the rotated replacement cannot be opened.
            $replacement = $this->open($path);
            fclose($stream);

            return $replacement;
        }

        $size = $pathStat['size'] ?? null;
        if (is_int($size) && $size < $position) {
            rewind($stream);
        }

        return $stream;
    }

    /** @return array<int|string, mixed>|false */
    private function statPath(string $path): array|false
    {
        set_error_handler(static fn(int $severity): bool => $severity === E_WARNING);

        try {
            return stat($path);
        } finally {
            restore_error_handler();
        }
    }
}
