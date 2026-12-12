<?php

declare(strict_types=1);

namespace Infocyph;

use InvalidArgumentException;
use RuntimeException;

require_once __DIR__ . '/../tests/Fixtures/ProbeInput.php';
$argv = \Infocyph\Foundation\Tests\Fixtures\ProbeInput::fromServer($_SERVER);

use Infocyph\Foundation\Benchmarks\Support\FoundationMaintenanceBenchmarkAdapter;
use Infocyph\Foundation\Routing\WebReleaseCompiler;
use Infocyph\Foundation\Routing\WebReleaseRuntime;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * @return array<string,mixed>
 * @throws \Exception
 * @throws \InvalidArgumentException
 * @throws \LogicException
 * @throws \Psr\Cache\InvalidArgumentException
 * @throws \RuntimeException
 * @throws \UnexpectedValueException
 * @throws \Throwable
 */
function foundationMaintenanceBenchmarkMode(string $mode): array
{
    $enabled = $mode === 'enabled';
    if (!$enabled && $mode !== 'disabled') {
        throw new InvalidArgumentException('Benchmark mode must be enabled or disabled.');
    }

    $operations = max(1, (int) ((($__foundation154_27 = getenv('FOUNDATION_MAINTENANCE_BENCHMARK_OPERATIONS')) !== false && $__foundation154_27 !== '' && $__foundation154_27 !== '0' ? $__foundation154_27 : 25_000)));
    $warmup = max(0, (int) ((($__foundation154_28 = getenv('FOUNDATION_MAINTENANCE_BENCHMARK_WARMUP')) !== false && $__foundation154_28 !== '' && $__foundation154_28 !== '0' ? $__foundation154_28 : 2_500)));
    $repetitions = max(1, (int) ((($__foundation154_29 = getenv('FOUNDATION_MAINTENANCE_BENCHMARK_REPETITIONS')) !== false && $__foundation154_29 !== '' && $__foundation154_29 !== '0' ? $__foundation154_29 : 5)));
    $project = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
        . 'foundation-maintenance-benchmark-' . $mode . '-' . bin2hex(random_bytes(5));
    mkdir($project . '/routes', 0777, true);
    mkdir($project . '/bootstrap/cache', 0777, true);
    file_put_contents($project . '/routes/web.php', <<<'PHP'
<?php

declare(strict_types=1);

use Infocyph\Webrick\Router\Facade\Router;

Router::get('/benchmark', \Infocyph\Foundation\Benchmarks\Support\FoundationMaintenanceBenchmarkHandler::class);
PHP);

    $config = [
        'app' => [
            'base_path' => $project,
            'env' => 'production',
            'debug' => false,
        ],
        '_config_cache' => false,
        'operations' => [
            'maintenance' => [
                'driver' => 'file',
                'path' => 'storage/framework/maintenance.json',
                'refresh_milliseconds' => 1_000,
                'web' => ['enabled' => $enabled],
            ],
        ],
        'router' => [
            'files' => ['web.php'],
            'matcher' => 'fused',
            'middleware' => ['globals' => ['pre' => [], 'post' => []]],
        ],
    ];
    $manifest = $project . '/bootstrap/cache/release.json';
    $release = new WebReleaseCompiler()->compile(
        $config,
        $project . '/bootstrap/cache/intermix.php',
        $project . '/bootstrap/cache/router.php',
        $manifest,
        capabilities: [],
    );
    $trustedSha256 = $release['release_runtime_manifest_sha256'];

    $adapter = new FoundationMaintenanceBenchmarkAdapter();
    $runtime = WebReleaseRuntime::loadPrevalidated(
        $config,
        $manifest,
        $trustedSha256,
        $adapter,
        foundationCapabilities: [],
    );
    $samples = [];

    try {
        for ($i = 0; $i < $warmup; ++$i) {
            $runtime->server->handle();
        }

        for ($sample = 0; $sample < $repetitions; ++$sample) {
            $started = hrtime(true);
            for ($i = 0; $i < $operations; ++$i) {
                $runtime->server->handle();
            }
            $samples[] = (float) max(1, hrtime(true) - $started) / (float) $operations;
        }
    } finally {
        \Infocyph\Foundation\Benchmarks\Support\BenchmarkSupport::removeDirectory($project);
    }

    sort($samples);
    $middle = intdiv(count($samples), 2);
    $medianNs = count($samples) % 2 === 0
        ? ($samples[$middle - 1] + $samples[$middle]) / 2.0
        : $samples[$middle];

    return [
        'mode' => $mode,
        'operations_per_sample' => $operations,
        'warmup_operations' => $warmup,
        'repetitions' => $repetitions,
        'median_ns_per_operation' => $medianNs,
        'median_rpm' => 60_000_000_000.0 / $medianNs,
        'request_materializations' => $adapter->requestMaterializations,
        'samples_ns_per_operation' => $samples,
    ];
}

/**
 * @return array{median_ns_per_operation:float, ...}
 * @throws \RuntimeException
 */
function foundationMaintenanceBenchmarkChild(string $mode): array
{
    $command = [PHP_BINARY, __FILE__, '--mode=' . $mode];
    $descriptor = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($command, $descriptor, $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start maintenance benchmark child process.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    if ($status !== 0 || !is_string($stdout)) {
        throw new RuntimeException(sprintf(
            'Maintenance benchmark %s child failed: %s',
            $mode,
            is_string($stderr) ? trim($stderr) : '',
        ));
    }

    $result = json_decode(trim($stdout), true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($result)
        || (!is_int($result['median_ns_per_operation'] ?? null)
            && !is_float($result['median_ns_per_operation'] ?? null))
    ) {
        throw new RuntimeException('Maintenance benchmark child returned invalid latency measurements.');
    }
    $result['median_ns_per_operation'] = (float) $result['median_ns_per_operation'];

    return $result;
}

$mode = null;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--mode=')) {
        $mode = match (substr($argument, strlen('--mode='))) {
            'enabled' => 'enabled',
            'disabled' => 'disabled',
            default => throw new InvalidArgumentException('Unsupported maintenance benchmark mode.'),
        };
    }
}

if ($mode !== null) {
    fwrite(STDOUT, json_encode(foundationMaintenanceBenchmarkMode($mode), JSON_THROW_ON_ERROR) . "\n");

    return;
}

$disabled = foundationMaintenanceBenchmarkChild('disabled');
$enabled = foundationMaintenanceBenchmarkChild('enabled');
$disabledNs = $disabled['median_ns_per_operation'];
$enabledNs = $enabled['median_ns_per_operation'];
if ($disabledNs <= 0.0 || $enabledNs <= 0.0) {
    throw new RuntimeException('Maintenance benchmark did not produce positive timings.');
}
$overhead = (($enabledNs / $disabledNs) - 1.0) * 100.0;
$threshold = 5.0;
$document = [
    'schema_version' => 1,
    'generated_at' => gmdate(DATE_ATOM),
    'php_version' => PHP_VERSION,
    'disabled' => $disabled,
    'enabled' => $enabled,
    'enabled_overhead_percent' => $overhead,
    'wb5_review_threshold_percent' => $threshold,
    'wb5_decision' => $overhead > $threshold
        ? 'pre-routing-gate-justified'
        : 'retain-compiled-middleware-gate',
];
$output = (($__foundation157_190 = getenv('FOUNDATION_MAINTENANCE_BENCHMARK_OUTPUT')) !== false && $__foundation157_190 !== '' && $__foundation157_190 !== '0') ? $__foundation157_190 : dirname(__DIR__) . '/build/maintenance-overhead.json';
$output = \Infocyph\Foundation\Tests\Fixtures\ProbeInput::path($output);
$directory = dirname($output);
if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
    throw new RuntimeException(sprintf('Unable to create benchmark output directory "%s".', $directory));
}
$encoded = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
if (file_put_contents($output, $encoded) !== strlen($encoded)) {
    throw new RuntimeException('Unable to persist maintenance benchmark evidence.');
}

fwrite(STDOUT, sprintf(
    "Maintenance gate: disabled %.1f ns/op, enabled %.1f ns/op, overhead %.2f%%, decision %s\n",
    $disabledNs,
    $enabledNs,
    $overhead,
    $document['wb5_decision'],
));
