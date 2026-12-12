<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Benchmarks\Support;

final class BenchmarkSupport
{
    public static function iniValue(string $name, string $default): string
    {
        $value = ini_get($name);

        return $value !== false && $value !== '' && $value !== '0' ? $value : $default;
    }

    /**
     * @return array{median_ns:float,min_ns:float,max_ns:float,spread_percent:float}
     * @throws \InvalidArgumentException
     */
    public static function measure(
        callable $operation,
        int $operations,
        int $repetitions,
        int $warmup,
    ): array {
        if ($operations < 1 || $repetitions < 1 || $warmup < 0) {
            throw new \InvalidArgumentException('Benchmark operations and repetitions must be positive and warmup non-negative.');
        }

        $samples = [];

        $repeat = 0;
        do {
            for ($iteration = 0; $iteration < $warmup; ++$iteration) {
                $operation();
            }

            $started = hrtime(true);
            for ($iteration = 0; $iteration < $operations; ++$iteration) {
                $operation();
            }
            $samples[] = (float) max(1, hrtime(true) - $started) / (float) $operations;
            ++$repeat;
        } while ($repeat < $repetitions);

        sort($samples, SORT_NUMERIC);
        $median = self::sortedMedian($samples);
        $minimum = $samples[0];
        $maximum = $samples[count($samples) - 1];

        return [
            'median_ns' => round($median, 2),
            'min_ns' => round($minimum, 2),
            'max_ns' => round($maximum, 2),
            'spread_percent' => round((($maximum - $minimum) / max(1.0, $median)) * 100.0, 2),
        ];
    }

    /**
     * @return array<string,mixed>
     * @throws \InvalidArgumentException
     */
    public static function objectMap(mixed $input): array
    {
        if (!is_array($input)) {
            throw new \InvalidArgumentException('Benchmark evidence must be an object map.');
        }
        $map = [];
        foreach ($input as $key => $value) {
            if (!is_string($key)) {
                throw new \InvalidArgumentException('Benchmark object maps require string keys.');
            }
            $map[$key] = $value;
        }

        return $map;
    }

    public static function ratio(float $numerator, float $denominator): float
    {
        return round($numerator / max(1.0, $denominator), 4);
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function removeDirectory(string $directory): void
    {
        $directory = \Infocyph\Foundation\Tests\Fixtures\ProbeInput::path($directory);
        if (!is_dir($directory)) {
            return;
        }

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            /** @var \SplFileInfo $file */
            $path = $file->getPathname();
            if ($file->isDir() && !$file->isLink()) {
                rmdir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($directory);
    }

    /**
     * Calculate the median of numerically sorted samples.
     *
     * @param list<float> $samples
     * @throws \InvalidArgumentException
     */
    public static function sortedMedian(array $samples): float
    {
        if ($samples === []) {
            throw new \InvalidArgumentException('Benchmark median requires at least one sample.');
        }

        $count = count($samples);
        $middle = intdiv($count, 2);

        return $count % 2 === 0
            ? ($samples[$middle - 1] + $samples[$middle]) / 2.0
            : $samples[$middle];
    }

    /**
     * @return array{median_ns:float,ops_per_second:float,min_ns:float,max_ns:float,samples_ns:list<float>}
     * @throws \InvalidArgumentException
     */
    public static function throughputMeasure(
        callable $operation,
        int $operations,
        int $repetitions,
        int $warmup,
    ): array {
        if ($operations < 1 || $repetitions < 1 || $warmup < 0) {
            throw new \InvalidArgumentException('Benchmark operations and repetitions must be positive and warmup non-negative.');
        }

        $samples = [];

        $repeat = 0;
        do {
            for ($iteration = 0; $iteration < $warmup; ++$iteration) {
                $operation();
            }

            $started = hrtime(true);
            for ($iteration = 0; $iteration < $operations; ++$iteration) {
                $operation();
            }
            $samples[] = (float) max(1, hrtime(true) - $started) / (float) $operations;
            ++$repeat;
        } while ($repeat < $repetitions);

        sort($samples, SORT_NUMERIC);
        $median = self::sortedMedian($samples);

        return [
            'median_ns' => round($median, 2),
            'ops_per_second' => round(1_000_000_000.0 / $median, 2),
            'min_ns' => round($samples[0], 2),
            'max_ns' => round($samples[count($samples) - 1], 2),
            'samples_ns' => array_map(static fn(float $sample): float => round($sample, 2), $samples),
        ];
    }
}
