<?php

declare(strict_types=1);

use Infocyph\Foundation\Command\CommandDispatcher;
use Infocyph\Foundation\Command\CommandIO;
use Infocyph\Foundation\Command\ExitCode;
use Infocyph\Foundation\Release\FoundationReleaseBootstrap;

final class FoundationOptimizationCommandIO implements CommandIO
{
    /** @var list<string> */
    public array $errors = [];

    /** @var list<array<array-key,mixed>> */
    public array $json = [];

    /**
     * @throws \LogicException
     */
    #[\Override]
    public function choice(string $question, array $choices, ?string $default = null): string
    {
        throw new LogicException('Choice input is not expected in this test IO.');
    }

    #[\Override]
    public function confirm(string $question, bool $default = false): bool
    {
        unset($question, $default);

        return false;
    }

    #[\Override]
    public function error(string $message): void
    {
        $this->errors[] = $message;
    }

    #[\Override]
    public function info(string $message): void {}

    #[\Override]
    public function interactive(): bool
    {
        return false;
    }

    /** @param array<array-key, mixed> $value */
    #[\Override]
    public function json(array $value): void
    {
        $this->json[] = $value;
    }

    #[\Override]
    public function machineReadable(): bool
    {
        return true;
    }

    #[\Override]
    public function note(string $message): void {}

    /**
     * @throws \LogicException
     */
    #[\Override]
    public function password(string $question): string
    {
        throw new LogicException('Password input is not expected in this test IO.');
    }

    #[\Override]
    public function quiet(): bool
    {
        return false;
    }

    /**
     * @throws \LogicException
     */
    #[\Override]
    public function read(string $question, ?string $default = null): string
    {
        throw new LogicException('Text input is not expected in this test IO.');
    }

    #[\Override]
    public function success(string $message): void {}

    #[\Override]
    public function table(array $headers, array $rows): void {}

    #[\Override]
    public function warning(string $message): void {}

    #[\Override]
    public function write(string $message): void {}

    #[\Override]
    public function writeln(string $message = ''): void {}
}

it('keeps optimize and optimize clear idempotent across release generations', function (): void {
    $basePath = sys_get_temp_dir() . '/foundation-optimize-' . bin2hex(random_bytes(6));
    mkdir($basePath . '/routes', 0775, true);
    file_put_contents($basePath . '/routes/web.php', <<<'PHP'
<?php
use Infocyph\Webrick\Router\Facade\Router;
Router::get('/health', static fn(): array => ['ok' => true], ['name' => 'health']);
PHP);

    $dispatcher = foundationOptimizationDispatcher($basePath, []);

    try {
        $first = foundationOptimizationPayload(foundationOptimizationRun($dispatcher, 'optimize'));
        $second = foundationOptimizationPayload(foundationOptimizationRun($dispatcher, 'optimize'));

        expect($first['generation'] ?? null)->toBeString()->not->toBe('')
            ->and($second['generation'] ?? null)->toBeString()->not->toBe('')
            ->and($second['generation'] ?? null)->not->toBe($first['generation'] ?? null)
            ->and($second['manifest_sha256'] ?? null)->toBeString()->toHaveLength(64)
            ->and(is_file(foundationFixtureString($second['manifest'] ?? '')))->toBeTrue()
            ->and(is_file(foundationFixtureString($second['active_pointer'] ?? '')))->toBeTrue();

        $warm = foundationOptimizationPayload(foundationOptimizationRun($dispatcher, 'optimize:report'));
        expect($warm['ready'] ?? null)->toBeTrue()
            ->and($warm['generation'] ?? null)->toBe($second['generation'] ?? null)
            ->and($warm['manifest'] ?? null)->toBe($second['manifest'] ?? null)
            ->and($warm['manifest_sha256'] ?? null)->toBe($second['manifest_sha256'] ?? null);

        $firstClear = foundationOptimizationPayload(foundationOptimizationRun($dispatcher, 'optimize:clear'));
        expect($firstClear['removed'] ?? null)->toBeTrue();

        $secondClear = foundationOptimizationPayload(foundationOptimizationRun($dispatcher, 'optimize:clear'));
        expect($secondClear['removed'] ?? null)->toBeFalse();

        $cold = foundationOptimizationPayload(foundationOptimizationRun($dispatcher, 'optimize:report'));
        expect($cold['ready'] ?? null)->toBeFalse()
            ->and($cold['generation'] ?? null)->toBeNull()
            ->and($cold['manifest'] ?? null)->toBeNull()
            ->and($cold['manifest_sha256'] ?? null)->toBeNull();
    } finally {
        foundationOptimizationRemove($basePath);
    }
});

it('authorizes custom optimize roots independently of the process environment', function (): void {
    $basePath = sys_get_temp_dir() . '/foundation-optimize-authority-' . bin2hex(random_bytes(6));
    $authorized = $basePath . '/deployment/releases';
    $unrelated = $basePath . '/unrelated';
    mkdir($basePath . '/routes', 0775, true);
    mkdir($unrelated . '/generations', 0700, true);
    file_put_contents($unrelated . '/generations/sentinel', 'retain');
    file_put_contents($basePath . '/routes/web.php', <<<'PHP'
<?php
use Infocyph\Webrick\Router\Facade\Router;
Router::get('/health', static fn(): array => ['ok' => true], ['name' => 'health']);
PHP);

    $rootName = FoundationReleaseBootstrap::RELEASE_ROOT_ENV;
    $digestName = FoundationReleaseBootstrap::MANIFEST_SHA256_ENV;
    $previousRoot = getenv($rootName, true);
    $previousDigest = getenv($digestName, true);

    try {
        putenv($digestName);
        putenv($rootName . '=' . $unrelated);
        $dispatcher = foundationOptimizationDispatcher($basePath, [], 'deployment/releases');

        foreach (['optimize', 'optimize:report', 'optimize:clear'] as $command) {
            $io = new FoundationOptimizationCommandIO();
            expect($dispatcher->run(['infbyte', $command], $io))->toBe(ExitCode::FAILURE)
                ->and(implode('; ', $io->errors))->toContain('does not match the authorized app.release_root');
        }
        expect(file_get_contents($unrelated . '/generations/sentinel'))->toBe('retain')
            ->and(is_file($unrelated . '/.foundation-build.lock'))->toBeFalse()
            ->and(is_dir($authorized))->toBeFalse();

        putenv($rootName . '=' . $authorized);
        $built = foundationOptimizationPayload(foundationOptimizationRun($dispatcher, 'optimize'));
        expect($built['release_root'] ?? null)->toBe($authorized)
            ->and($built['manifest_sha256'] ?? null)->toBeString()->toHaveLength(64);

        $report = foundationOptimizationPayload(foundationOptimizationRun($dispatcher, 'optimize:report'));
        expect($report['ready'] ?? null)->toBeTrue()
            ->and($report['generation'] ?? null)->toBe($built['generation'] ?? null);

        $digest = foundationFixtureString($built['manifest_sha256'] ?? null);
        putenv($digestName . '=' . $digest);
        expect(fn() => CommandDispatcher::project(['base_path' => $basePath]))
            ->toThrow(InvalidArgumentException::class, 'does not match the authorized app.release_root');

        $bootstrap = FoundationReleaseBootstrap::fromEnvironment([
            'app' => ['base_path' => $basePath, 'release_root' => 'deployment/releases'],
        ]);
        \PHPUnit\Framework\Assert::assertInstanceOf(FoundationReleaseBootstrap::class, $bootstrap);
        expect($bootstrap->releaseRoot)->toBe($authorized)
            ->and($bootstrap->trustedFoundationManifestSha256)->toBe($digest);

        putenv($digestName);
        $cleared = foundationOptimizationPayload(foundationOptimizationRun($dispatcher, 'optimize:clear'));
        expect($cleared['removed'] ?? null)->toBeTrue()
            ->and(file_get_contents($unrelated . '/generations/sentinel'))->toBe('retain');
    } finally {
        putenv($previousRoot === false ? $rootName : $rootName . '=' . $previousRoot);
        putenv($previousDigest === false ? $digestName : $digestName . '=' . $previousDigest);
        foundationOptimizationRemove($basePath);
    }
});

it('keeps disabled optional capabilities cold across diagnostics readiness and production compilation', function (): void {
    $basePath = sys_get_temp_dir() . '/foundation-readiness-agreement-' . bin2hex(random_bytes(6));
    mkdir($basePath . '/routes', 0775, true);
    mkdir($basePath . '/storage', 0775, true);
    file_put_contents($basePath . '/composer.json', json_encode([
        'name' => 'example/foundation-readiness-agreement',
        'require' => ['infocyph/foundation' => '*'],
    ], JSON_THROW_ON_ERROR));
    file_put_contents($basePath . '/routes/web.php', <<<'PHP'
<?php
use Infocyph\Webrick\Router\Facade\Router;
Router::get('/health', static fn(): array => ['ok' => true], ['name' => 'health']);
PHP);

    $dispatcher = CommandDispatcher::project(
        [
            'base_path' => $basePath,
            '_config_cache' => false,
            'app' => [
                'base_path' => $basePath,
                'env' => 'production',
                'debug' => false,
                'topology' => 'single_node',
                'capabilities' => [],
            ],
            'router' => ['files' => ['web.php']],
        ],
        manifestPath: $basePath . '/bootstrap/cache/commands.php',
        routesPath: $basePath . '/routes/console.php',
    );

    try {
        $show = new FoundationOptimizationCommandIO();
        $doctor = new FoundationOptimizationCommandIO();
        $plan = new FoundationOptimizationCommandIO();
        $validation = new FoundationOptimizationCommandIO();
        $readiness = new FoundationOptimizationCommandIO();
        $optimize = new FoundationOptimizationCommandIO();

        expect($dispatcher->run(['infbyte', 'module:show', 'data.database'], $show))->toBe(ExitCode::SUCCESS)
            ->and($dispatcher->run(['infbyte', 'module:doctor', 'data.database'], $doctor))->toBe(ExitCode::SUCCESS)
            ->and($dispatcher->run(['infbyte', 'module:plan', 'data.database'], $plan))->toBe(ExitCode::SUCCESS)
            ->and($dispatcher->run(['infbyte', 'config:validate', '--production'], $validation))->toBe(ExitCode::SUCCESS)
            ->and($dispatcher->run(['infbyte', 'app:ready'], $readiness))->toBe(ExitCode::SUCCESS)
            ->and($dispatcher->run(['infbyte', 'optimize'], $optimize))->toBe(ExitCode::SUCCESS);

        $showPayload = $show->json[0] ?? null;
        $doctorPayload = $doctor->json[0] ?? null;
        $planPayload = $plan->json[0] ?? null;
        $validationPayload = $validation->json[0] ?? null;
        $readinessPayload = $readiness->json[0] ?? null;
        $optimizePayload = $optimize->json[0] ?? null;

        if (!is_array($showPayload) || !is_array($showPayload['states'] ?? null)
            || !is_array($showPayload['states']['data.database'] ?? null)) {
            throw new \UnexpectedValueException('Optimized module status must contain a database state.');
        }
        \PHPUnit\Framework\Assert::assertIsArray(($doctorPayload['states'] ?? null));
        \PHPUnit\Framework\Assert::assertIsArray(($doctorPayload['states']['data.database'] ?? null));

        \PHPUnit\Framework\Assert::assertIsArray(($doctorPayload['states']['data.database']['packages'] ?? null));
        \PHPUnit\Framework\Assert::assertIsArray(($doctorPayload['states']['data.database']['packages']['infocyph/dblayer'] ?? null));

        expect($planPayload)->toBeArray()
            ->and($validationPayload)->toBeArray()
            ->and($readinessPayload)->toBeArray()
            ->and($optimizePayload)->toBeArray()
            ->and($showPayload['states']['data.database']['enabled'] ?? true)->toBeFalse()
            ->and($doctorPayload['states']['data.database']['enabled'] ?? true)->toBeFalse()
            ->and($doctorPayload['states']['data.database']['packages']['infocyph/dblayer']['version'] ?? null)->toBeNull()
            ->and($planPayload['schema_version'] ?? null)->toBe(2)
            ->and($planPayload['requested'] ?? null)->toBe(['data.database'])
            ->and($validationPayload['valid'] ?? false)->toBeTrue()
            ->and($readinessPayload['schema_version'] ?? null)->toBe(1)
            ->and($readinessPayload['ready'] ?? false)->toBeTrue()
            ->and(array_keys(foundationStringMap($readinessPayload['checks'] ?? [])))->not->toContain('module:database');

        $manifestPath = $optimizePayload['manifest'] ?? null;
        \PHPUnit\Framework\Assert::assertIsString($manifestPath);
        expect($manifestPath)->toBeFile();
        $manifest = \Infocyph\foundationReadPhpFixtureArray($manifestPath);

        foreach (['web', 'cli', 'worker', 'scheduler'] as $runtime) {
            \PHPUnit\Framework\Assert::assertIsArray(($manifest[$runtime] ?? null));

            expect($manifest[$runtime]['capabilities'] ?? null)->toBe([]);
        }
    } finally {
        foundationOptimizationRemove($basePath);
    }
});

it('requires explicit production capability topology for optimize', function (): void {
    $basePath = sys_get_temp_dir() . '/foundation-optimize-capabilities-' . bin2hex(random_bytes(6));
    $dispatcher = foundationOptimizationDispatcher($basePath, null);

    try {
        $io = new FoundationOptimizationCommandIO();
        $exit = $dispatcher->run(['infbyte', 'optimize'], $io);

        expect($exit)->toBe(ExitCode::FAILURE)
            ->and($io->errors)->toContain('Production optimization requires an explicit app.capabilities list or map.');
    } finally {
        foundationOptimizationRemove($basePath);
    }
});

/**
 * @param list<string>|null $capabilities
 * @throws \InvalidArgumentException
 * @throws \LogicException
 * @throws \UnexpectedValueException
 */
function foundationOptimizationDispatcher(string $basePath, ?array $capabilities, ?string $releaseRoot = null): CommandDispatcher
{
    $app = [
        'base_path' => $basePath,
        'env' => 'testing',
        'container' => [
            'compiled_activation' => 'off',
        ],
    ];
    if ($capabilities !== null) {
        $app['capabilities'] = $capabilities;
    }
    if ($releaseRoot !== null) {
        $app['release_root'] = $releaseRoot;
    }

    return CommandDispatcher::project(
        [
            'base_path' => $basePath,
            'app' => $app,
        ],
        manifestPath: $basePath . '/bootstrap/cache/commands.php',
        routesPath: $basePath . '/routes/console.php',
    );
}

/**
 * @return array<string, mixed>
 * @throws \RuntimeException
 */
function foundationOptimizationPayload(FoundationOptimizationCommandIO $io): array
{
    $payload = $io->json[0] ?? null;
    if (!is_array($payload)) {
        throw new RuntimeException('Optimization command did not emit a machine-readable payload.');
    }

    return foundationStringMap($payload);
}

/**
 * @throws \InvalidArgumentException
 * @throws \LogicException
 * @throws \RuntimeException
 */
function foundationOptimizationRun(CommandDispatcher $dispatcher, string $command): FoundationOptimizationCommandIO
{
    $io = new FoundationOptimizationCommandIO();
    $exit = $dispatcher->run(['infbyte', $command], $io);
    if ($exit !== ExitCode::SUCCESS) {
        throw new RuntimeException(sprintf(
            '%s failed with exit %d: %s',
            $command,
            $exit,
            implode('; ', $io->errors),
        ));
    }

    return $io;
}

/** @throws \UnexpectedValueException */
function foundationOptimizationRemove(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }

    foreach (((array) scandir($directory)) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        if (!is_string($entry)) {
            throw new \UnexpectedValueException('Directory listing contains an invalid entry.');
        }

        $path = $directory . DIRECTORY_SEPARATOR . $entry;
        if (is_dir($path) && !is_link($path)) {
            foundationOptimizationRemove($path);
        } else {
            unlink($path);
        }
    }

    rmdir($directory);
}
