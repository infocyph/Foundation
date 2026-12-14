<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Operations\Internal;

use Infocyph\Foundation\Support\ValueNormalizer;

final readonly class ExecutionHistoryStorage
{
    public function __construct(
        private string $path,
        private int $retainedFiles,
    ) {}

    /** @return iterable<array<string,mixed>> */
    public function allRecords(): iterable
    {
        foreach ($this->filesOldestFirst() as $path) {
            yield from $this->records($path);
        }
    }

    /** @return list<string> */
    public function filesOldestFirst(): array
    {
        $path = $this->path;
        $files = [];
        for ($index = $this->retainedFiles; $index >= 1; --$index) {
            $rotated = $path . '.' . $index;
            if (is_file($rotated) && is_readable($rotated)) {
                $files[] = $rotated;
            }
        }
        if (is_file($path) && is_readable($path)) {
            $files[] = $path;
        }

        return $files;
    }

    /** @return iterable<array<string,mixed>> */
    public function records(string $path): iterable
    {
        $stream = fopen($path, 'rb');
        if (!is_resource($stream)) {
            return;
        }

        try {
            while (($line = fgets($stream)) !== false) {
                try {
                    $record = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    continue;
                }
                if (is_array($record)) {
                    yield ValueNormalizer::associativeArray($record);
                }
            }
        } finally {
            fclose($stream);
        }
    }
}
