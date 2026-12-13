<?php

declare(strict_types=1);

use Infocyph\Foundation\Worker\WorkerProvider;
use Infocyph\Foundation\Worker\WorkerRuntime;
use Infocyph\Foundation\Worker\WorkerTopology;

/**
 * Runtime entry point discovered through native provider, route or benchmark metadata.
 *
 * @api
 */
final class FoundationWorkerTopologyTrustProvider implements WorkerProvider
{
    #[\Override]
    public function run(WorkerRuntime $runtime): int
    {
        unset($runtime);

        return 0;
    }
}

it('rejects missing or tampered generated worker topology artifacts', function (): void {
    $project = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
        . 'foundation-worker-topology-trust-' . bin2hex(random_bytes(5));
    $routes = $project . '/routes';
    $artifact = $project . '/generation/worker/providers.php';
    mkdir($routes, 0777, true);
    file_put_contents(
        $routes . '/workers.php',
        "<?php\n\ndeclare(strict_types=1);\n\nreturn ['trusted' => FoundationWorkerTopologyTrustProvider::class];\n",
    );

    try {
        $topology = new WorkerTopology();
        $compiled = $topology->compile(
            ['app' => ['base_path' => $project]],
            $artifact,
        );

        expect($topology->load($artifact, $compiled['sha256']))
            ->toHaveKey('trusted');

        file_put_contents($artifact, "<?php\n\nreturn ['format' => 1, 'providers' => []];\n");
        expect(fn() => $topology->load($artifact, $compiled['sha256']))
            ->toThrow(RuntimeException::class, 'Foundation release artifact trust identity mismatch.');

        unlink($artifact);
        expect(fn() => $topology->load($artifact, $compiled['sha256']))
            ->toThrow(RuntimeException::class, 'Foundation worker topology is not readable');
    } finally {
        foundationWorkerTopologyTrustRemove($project);
    }
});

function foundationWorkerTopologyTrustRemove(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }

    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($files as $file) {
        \PHPUnit\Framework\Assert::assertInstanceOf(\SplFileInfo::class, $file);
        $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($directory);
}

it('rejects malformed singleton worker configuration before publishing a topology', function (string $literal): void {
    $project = sys_get_temp_dir() . '/foundation-worker-singleton-' . bin2hex(random_bytes(5));
    mkdir($project, 0777, true);
    $routes = $project . '/workers.php';

    try {
        file_put_contents($routes, "<?php return ['trusted' => ['provider' => FoundationWorkerTopologyTrustProvider::class, 'singleton' => " . $literal . "]];");
        expect(fn() => (new WorkerTopology())->source($routes))->toThrow(UnexpectedValueException::class, 'Worker singleton must be a boolean.');
    } finally {
        foundationWorkerTopologyTrustRemove($project);
    }
})->with(['0', '1', "'false'", "'invalid'", '[]']);
