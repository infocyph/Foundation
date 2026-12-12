<?php

declare(strict_types=1);

namespace Infocyph;

use Composer\InstalledVersions;
use Infocyph\Foundation\Routing\WebReleaseCompiler;
use Infocyph\Foundation\Routing\WebReleaseRuntime;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;
use Infocyph\Webrick\Router\Build\ReleaseCompiler as WebrickReleaseCompiler;
use Infocyph\Webrick\Router\Definition\Registrar;
use Infocyph\Webrick\Router\Kernel\CompiledRouterKernel;
use Infocyph\Webrick\Router\Matching\FusedMatcher;
use InvalidArgumentException;
use Psr\Log\NullLogger;
use RuntimeException;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * @throws \InvalidArgumentException
 * @throws \RuntimeException
 */
function phase9StandaloneHttpHandler(): Response
{
    return Response::json(['ok' => true]);
}

/**
 * @throws \InvalidArgumentException
 * @throws \RuntimeException
 */
function phase9FoundationHttpHandler(): Response
{
    return Response::json(['ok' => true]);
}
/**
 * @param array{median_ns:float|int, ...} $foundation
 * @param array{median_ns:float|int, ...} $direct
 * @return array{delta_ns:float,percent:float}
 */
function phase9HttpTax(array $foundation, array $direct): array
{
    $directMedian = (float) $direct['median_ns'];
    $delta = (float) $foundation['median_ns'] - $directMedian;

    return [
        'delta_ns' => round($delta, 2),
        'percent' => round(($delta / max(0.000001, $directMedian)) * 100.0, 2),
    ];
}

/** @return array{delta_ns:int,percent:float} */
function phase9HttpScalarTax(int $foundation, int $direct): array
{
    $delta = $foundation - $direct;

    return [
        'delta_ns' => $delta,
        'percent' => round(((float) $delta / (float) max(1, $direct)) * 100.0, 2),
    ];
}

/**
 * @return array<string,mixed>
 * @throws \RuntimeException
 * @throws \UnexpectedValueException
 * @throws \Exception
 * @throws \InvalidArgumentException
 * @throws \LogicException
 * @throws \Psr\Cache\InvalidArgumentException
 * @throws \Throwable
 */
function phase9HttpChild(string $variant): array
{
    $operations = max(1_000, phase9HttpEnvironmentInteger('PHASE9_HTTP_OPERATIONS', 100_000));
    $repetitions = max(3, phase9HttpEnvironmentInteger('PHASE9_HTTP_REPETITIONS', 7));
    $warmup = max(100, phase9HttpEnvironmentInteger('PHASE9_HTTP_WARMUP', 1_000));
    $root = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
        . 'foundation-phase9-http-' . $variant . '-' . bin2hex(random_bytes(6));
    mkdir($root . '/bootstrap/cache', 0777, true);

    try {
        $request = Request::fake(
            headers: ['Host' => 'benchmark.test'],
            uri: 'https://benchmark.test/json',
        );

        if ($variant === 'webrick') {
            $intermixPath = $root . '/bootstrap/cache/intermix.php';
            $routerPath = $root . '/bootstrap/cache/router.php';
            $manifestPath = $root . '/bootstrap/cache/release.json';
            $environment = 'production';
            $configFingerprint = hash('sha256', 'foundation-phase9-http-attribution');
            $builder = ContainerBuilder::create('foundation.phase9.webrick');
            $builder->setEnvironment($environment);

            $compileStarted = hrtime(true);
            $release = new WebrickReleaseCompiler()->compile(
                builder: $builder,
                register: static function (Registrar $registrar): void {
                    $registrar->__call('get', ['/json', 'phase9StandaloneHttpHandler']);
                },
                environment: $environment,
                configFingerprint: $configFingerprint,
                intermixPath: $intermixPath,
                routerPath: $routerPath,
                releaseManifestPath: $manifestPath,
                preGlobal: [],
                postGlobal: [],
                preGlobalTags: [],
                postGlobalTags: [],
            );
            $compileNs = hrtime(true) - $compileStarted;
            if (!is_array($release['intermix'] ?? null)) {
                throw new RuntimeException('Phase 9 Webrick compilation must report InterMix islands.');
            }
            $skipped = $release['intermix']['skipped'] ?? null;
            if (!is_array($skipped) || $skipped !== []) {
                throw new RuntimeException('Standalone Webrick attribution graph was not fully compiled.');
            }

            $bootStarted = hrtime(true);
            $container = $builder->productionPrevalidated(
                $intermixPath,
                phase9HttpString($release['intermix']['digest'] ?? null),
            );
            $kernel = CompiledRouterKernel::fromPrevalidatedArtifact(
                log: new NullLogger(),
                matcher: FusedMatcher::make(),
                container: $container,
                artifactPath: $routerPath,
                trustedArtifactFingerprint: phase9HttpString(\Infocyph\Foundation\Benchmarks\Support\BenchmarkSupport::objectMap($release['webrick'] ?? null)['fingerprint'] ?? null),
                environment: $environment,
                configFingerprint: $configFingerprint,
            );
            $bootNs = hrtime(true) - $bootStarted;
        } elseif ($variant === 'foundation') {
            mkdir($root . '/routes', 0777, true);
            file_put_contents($root . '/routes/web.php', <<<'PHP'
<?php

declare(strict_types=1);

use Infocyph\Webrick\Router\Facade\Router;

Router::get('/json', 'phase9FoundationHttpHandler');
PHP);

            $intermixPath = $root . '/bootstrap/cache/intermix.php';
            $routerPath = $root . '/bootstrap/cache/router.php';
            $manifestPath = $root . '/bootstrap/cache/release.json';
            $config = [
                'app' => [
                    'base_path' => $root,
                    'env' => 'production',
                    'debug' => false,
                ],
                '_config_cache' => false,
                'router' => [
                    'files' => ['web.php'],
                    'matcher' => 'fused',
                    'middleware' => [
                        'globals' => [
                            'pre' => [],
                            'post' => [],
                        ],
                    ],
                ],
            ];

            $compileStarted = hrtime(true);
            $release = new WebReleaseCompiler()->compile(
                $config,
                $intermixPath,
                $routerPath,
                $manifestPath,
                [],
            );
            $compileNs = hrtime(true) - $compileStarted;

            $bootStarted = hrtime(true);
            $runtime = WebReleaseRuntime::loadPrevalidated(
                $config,
                $manifestPath,
                $release['release_runtime_manifest_sha256'],
                foundationCapabilities: [],
            );
            $kernel = $runtime->kernel;
            $bootNs = hrtime(true) - $bootStarted;
        } else {
            throw new InvalidArgumentException(sprintf('Unknown Phase 9 HTTP attribution variant "%s".', $variant));
        }

        $warmRequest = \Infocyph\Foundation\Benchmarks\Support\BenchmarkSupport::throughputMeasure(
            static function () use ($kernel, $request): void {
                $response = $kernel->handle($request);
                if ($response->getStatusCode() !== 200 || (string) $response->getBody() !== '{"ok":true}') {
                    throw new RuntimeException('HTTP attribution received an unexpected response.');
                }
            },
            $operations,
            $repetitions,
            $warmup,
        );

        return [
            'variant' => $variant,
            'compile_ns' => $compileNs,
            'runtime_boot_ns' => $bootNs,
            'warm_request' => $warmRequest,
            'memory' => [
                'final_bytes' => memory_get_usage(true),
                'peak_bytes' => memory_get_peak_usage(true),
            ],
        ];
    } finally {
        \Infocyph\Foundation\Benchmarks\Support\BenchmarkSupport::removeDirectory($root);
    }
}

/**
 * @return array{warm_request:array{median_ns:int|float,...<string,mixed>},compile_ns:int,runtime_boot_ns:int,...<string,mixed>}
 * @throws \RuntimeException
 * @throws \InvalidArgumentException
 */
function phase9HttpSpawn(string $variant): array
{
    $process = proc_open(
        [PHP_BINARY, __FILE__, '--child', $variant],
        [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes,
    );
    if (!is_resource($process)) {
        throw new RuntimeException(sprintf('Unable to start Phase 9 HTTP "%s" benchmark process.', $variant));
    }

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    if ($exit !== 0) {
        throw new RuntimeException(sprintf(
            'Phase 9 HTTP "%s" benchmark failed with exit %d: %s',
            $variant,
            $exit,
            trim((string) $stderr),
        ));
    }

    $decoded = json_decode((string) $stdout, true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
        throw new RuntimeException(sprintf('Phase 9 HTTP "%s" benchmark returned invalid JSON.', $variant));
    }

    return phase9HttpReport($decoded);
}

if (($argv[1] ?? null) === '--child') {
    $variant = match ($argv[2] ?? '') {
        'webrick' => 'webrick', 'foundation' => 'foundation',
        default => throw new InvalidArgumentException('Unknown HTTP benchmark variant.'),
    };
    $result = phase9HttpChild($variant);
    fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

    return;
}

$direct = phase9HttpSpawn('webrick');
$foundation = phase9HttpSpawn('foundation');
$result = [
    'schema' => 1,
    'captured_at_utc' => gmdate(DATE_ATOM),
    'runtime' => [
        'php' => PHP_VERSION,
        'php_sapi' => PHP_SAPI,
        'os' => PHP_OS_FAMILY,
        'opcache_cli' => filter_var(ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOL),
    ],
    'source' => [
        'foundation_commit' => (($__foundation154_264 = getenv('GITHUB_SHA')) !== false && $__foundation154_264 !== '' && $__foundation154_264 !== '0' ? $__foundation154_264 : 'working-tree'),
        'webrick_version' => InstalledVersions::getPrettyVersion('infocyph/webrick'),
        'webrick_reference' => InstalledVersions::getReference('infocyph/webrick'),
        'intermix_version' => InstalledVersions::getPrettyVersion('infocyph/intermix'),
        'intermix_reference' => InstalledVersions::getReference('infocyph/intermix'),
    ],
    'configuration' => [
        'operations' => max(1_000, phase9HttpEnvironmentInteger('PHASE9_HTTP_OPERATIONS', 100_000)),
        'repetitions' => max(3, phase9HttpEnvironmentInteger('PHASE9_HTTP_REPETITIONS', 7)),
        'warmup' => max(100, phase9HttpEnvironmentInteger('PHASE9_HTTP_WARMUP', 1_000)),
        'matcher' => 'fused',
        'route' => 'GET /json -> {"ok":true}',
        'isolation' => 'standalone Webrick and Foundation execute in separate PHP processes',
    ],
    'standalone_webrick' => $direct,
    'foundation' => $foundation,
    'attribution' => [
        'warm_request_tax' => phase9HttpTax($foundation['warm_request'], $direct['warm_request']),
        'compile_tax' => phase9HttpScalarTax($foundation['compile_ns'], $direct['compile_ns']),
        'runtime_boot_tax' => phase9HttpScalarTax($foundation['runtime_boot_ns'], $direct['runtime_boot_ns']),
    ],
];

$output = (($__foundation157_287 = getenv('PHASE9_HTTP_OUTPUT')) !== false && $__foundation157_287 !== '' && $__foundation157_287 !== '0') ? $__foundation157_287 : dirname(__DIR__) . '/build/phase9-http-attribution.json';
$output = \Infocyph\Foundation\Tests\Fixtures\ProbeInput::path($output);
$directory = dirname($output);
if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
    throw new RuntimeException(sprintf('Unable to create benchmark output directory "%s".', $directory));
}
file_put_contents(
    $output,
    json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL,
    LOCK_EX,
);
fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL);

function phase9HttpEnvironmentInteger(string $name, int $default): int
{
    $value = getenv($name);

    return $value !== false && $value !== '' && $value !== '0' ? (int) $value : $default;
}

/** @throws RuntimeException */
function phase9HttpString(mixed $value): string
{
    if (!is_string($value)) {
        throw new RuntimeException('HTTP attribution identity must be a string.');
    }

    return $value;
}

/**
 * @return array{warm_request:array{median_ns:int|float,...<string,mixed>},compile_ns:int,runtime_boot_ns:int,...<string,mixed>}
 * @throws RuntimeException
 * @throws InvalidArgumentException
 */
function phase9HttpReport(mixed $input): array
{
    $report = \Infocyph\Foundation\Benchmarks\Support\BenchmarkSupport::objectMap($input);
    $warm = \Infocyph\Foundation\Benchmarks\Support\BenchmarkSupport::objectMap($report['warm_request'] ?? null);
    if ((!is_int($warm['median_ns'] ?? null) && !is_float($warm['median_ns'] ?? null))
        || !is_int($report['compile_ns'] ?? null) || !is_int($report['runtime_boot_ns'] ?? null)
    ) {
        throw new RuntimeException('HTTP attribution report is missing measured timings.');
    }

    return [
        'warm_request' => ['median_ns' => $warm['median_ns']] + $warm,
        'compile_ns' => $report['compile_ns'], 'runtime_boot_ns' => $report['runtime_boot_ns'],
    ] + $report;
}
