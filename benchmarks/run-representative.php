<?php

declare(strict_types=1);

namespace Infocyph;

use Infocyph\Foundation\Benchmarks\RepresentativeBenchmark;

require dirname(__DIR__) . '/vendor/autoload.php';

/** @throws \InvalidArgumentException */
$integer = static function (string $name, int $default, int $minimum): int {
    $raw = getenv($name);
    if ($raw === false || $raw === '') {
        return $default;
    }
    $value = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum]]);
    if ($value === false) {
        throw new \InvalidArgumentException(sprintf('%s must be an integer >= %d.', $name, $minimum));
    }

    return $value;
};

$repetitions = $integer('FOUNDATION_BENCHMARK_REPETITIONS', 3, 1);
$warmup = $integer('FOUNDATION_BENCHMARK_WARMUP', 100, 0);
$operations = $integer('FOUNDATION_BENCHMARK_OPERATIONS', 1_000, 1);
$output = getenv('FOUNDATION_BENCHMARK_OUTPUT');
if ($output === false || $output === '') {
    $output = dirname(__DIR__) . '/build/benchmark-result.json';
}

(new RepresentativeBenchmark($repetitions, $warmup, $operations))->run($output);

fwrite(STDOUT, sprintf("Representative benchmark written to %s\n", $output));
