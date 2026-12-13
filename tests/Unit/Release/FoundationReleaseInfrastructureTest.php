<?php

declare(strict_types=1);

namespace Infocyph;

use FilesystemIterator;
use Infocyph\Foundation\Release\ActiveGeneration;
use Infocyph\Foundation\Release\FoundationReleaseBuildLock;
use Infocyph\Foundation\Release\FoundationReleaseCompiler;
use Infocyph\Foundation\Release\FoundationReleaseManifest;
use Infocyph\Foundation\Release\FoundationReleaseRuntime;
use Infocyph\Foundation\Runtime\ReleaseGenerationLease;
use Infocyph\Foundation\Tests\Fixtures\ProbeInput;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use UnexpectedValueException;

it('rejects non-local deployment paths at independently callable release boundaries', function (string $path): void {
    $compiler = new FoundationReleaseCompiler();
    $active = new ActiveGeneration();

    expect(fn() => $compiler->status($path))->toThrow(\InvalidArgumentException::class)
        ->and(fn() => $compiler->clear($path))->toThrow(\InvalidArgumentException::class)
        ->and(fn() => $compiler->prune($path))->toThrow(\InvalidArgumentException::class)
        ->and(fn() => $active->currentPointer($path))->toThrow(\InvalidArgumentException::class)
        ->and(fn() => $active->activate($path, 'generation'))->toThrow(\InvalidArgumentException::class)
        ->and(fn() => FoundationReleaseBuildLock::acquire($path))->toThrow(\InvalidArgumentException::class)
        ->and(fn() => ReleaseGenerationLease::initialize($path))->toThrow(\InvalidArgumentException::class)
        ->and(fn() => ReleaseGenerationLease::acquireShared($path, 'generation'))->toThrow(\InvalidArgumentException::class);
})->with([
    'stream wrapper' => 'php://memory',
    'padded wrapper' => ' php://memory ',
    'network root' => '//deployment/releases',
    'control byte' => "release\0root",
    'empty' => '',
]);

it('publishes and switches only complete immutable Foundation generations', function (): void {
    $root = foundationReleaseInfrastructureRoot();
    $active = new ActiveGeneration();

    try {
        foundationReleaseInfrastructureGeneration($root, 'gen-one');
        $active->activate($root, 'gen-one');
        expect($active->current($root)['generation'])->toBe('gen-one')
            ->and($active->replacementRequired($root, 'gen-one'))->toBeFalse();

        expect(fn() => $active->activate($root, 'missing-generation'))
            ->toThrow(RuntimeException::class);
        expect($active->current($root)['generation'])->toBe('gen-one');

        foundationReleaseInfrastructureGeneration($root, 'gen-two');
        $active->activate($root, 'gen-two');
        expect($active->current($root)['generation'])->toBe('gen-two')
            ->and($active->replacementRequired($root, 'gen-one'))->toBeTrue();

        $active->activate($root, 'gen-one');
        expect($active->current($root)['generation'])->toBe('gen-one')
            ->and($active->replacementRequired($root, 'gen-two'))->toBeTrue();
    } finally {
        foundationReleaseInfrastructureRemove($root);
    }
});

it('serializes release build-plane mutations without changing the active generation', function (): void {
    $root = foundationReleaseInfrastructureRoot();
    $active = new ActiveGeneration();

    try {
        foundationReleaseInfrastructureGeneration($root, 'stable');
        $active->activate($root, 'stable');

        $lock = FoundationReleaseBuildLock::acquire($root);

        try {
            expect(fn() => FoundationReleaseBuildLock::acquire($root))
                ->toThrow(RuntimeException::class, 'already in progress')
                ->and(fn() => new FoundationReleaseCompiler()->prune($root))
                ->toThrow(RuntimeException::class, 'already in progress')
                ->and($active->current($root)['generation'])->toBe('stable');
        } finally {
            $lock->release();
        }

        $reacquired = FoundationReleaseBuildLock::acquire($root);
        $reacquired->release();
        $reacquired->release();
        expect($active->current($root)['generation'])->toBe('stable');
    } finally {
        foundationReleaseInfrastructureRemove($root);
    }
});

it('requires external trust for prevalidated Foundation generation loading', function (): void {
    $root = foundationReleaseInfrastructureRoot();

    try {
        $manifestPath = foundationReleaseInfrastructureGeneration($root, 'trusted');
        new ActiveGeneration()->activate($root, 'trusted');
        $sha = hash_file('sha256', ProbeInput::path($manifestPath));
        if (!is_string($sha)) {
            throw new RuntimeException('Unable to hash release fixture.');
        }

        $runtime = new FoundationReleaseRuntime();
        $trusted = $runtime->trustedActiveManifest($root, $sha);
        expect($trusted[0])->toBe('trusted')
            ->and($trusted[1]['generation'])->toBe('trusted');

        expect(fn() => $runtime->trustedActiveManifest($root, str_repeat('0', 64)))
            ->toThrow(RuntimeException::class, 'trust identity mismatch');
    } finally {
        foundationReleaseInfrastructureRemove($root);
    }
});

it('rejects a trusted release when its dependency identity no longer matches', function (): void {
    $root = foundationReleaseInfrastructureRoot();

    try {
        $manifestPath = foundationReleaseInfrastructureGeneration($root, 'dependency-mismatch');
        $manifest = \Infocyph\foundationReadPhpFixtureArray($manifestPath);
        $manifest['dependency_fingerprint'] = str_repeat('0', 32);
        FoundationReleaseManifest::write($manifestPath, $manifest);
        new ActiveGeneration()->activate($root, 'dependency-mismatch');
        $sha = hash_file('sha256', ProbeInput::path($manifestPath));
        \PHPUnit\Framework\Assert::assertIsString($sha);

        expect(fn() => new FoundationReleaseRuntime()->trustedActiveManifest($root, $sha))
            ->toThrow(RuntimeException::class, 'dependency identity does not match');
    } finally {
        foundationReleaseInfrastructureRemove($root);
    }
});

it('rejects traversal paths in the Foundation generation manifest', function (): void {
    $manifest = foundationReleaseInfrastructureManifest('bad');
    \PHPUnit\Framework\Assert::assertIsArray(($manifest['worker'] ?? null));
    $manifest['worker']['intermix_path'] = '../worker.php';

    expect(fn() => FoundationReleaseManifest::assertValid($manifest))
        ->toThrow(UnexpectedValueException::class, 'generation-relative');
});

it('rejects nonrelative release manifest path syntax across platforms', function (string $path): void {
    expect(fn() => FoundationReleaseManifest::relativePath($path, 'artifact'))
        ->toThrow(UnexpectedValueException::class, 'generation-relative');
})->with([
    '/worker.php',
    '\\worker.php',
    '\\\\server\\share\\worker.php',
    'C:worker.php',
    'C:/worker.php',
    'file://worker.php',
    'runtime/../worker.php',
    "runtime/\nworker.php",
]);

it('normalizes valid generation-relative path separators', function (): void {
    expect(FoundationReleaseManifest::relativePath('runtime\\worker.php', 'artifact'))
        ->toBe('runtime/worker.php');
});

it('rejects a linked generations directory before clearing or pruning external data', function (): void {
    $root = foundationReleaseInfrastructureRoot();
    $external = foundationReleaseInfrastructureRoot();
    $generations = $root . '/generations';
    $sentinel = $external . '/generations/retained.txt';
    $pointer = $root . '/active.json';

    try {
        file_put_contents($sentinel, 'retain');
        file_put_contents($pointer, 'unchanged');
        expect(rmdir($generations))->toBeTrue()
            ->and(symlink($external . '/generations', $generations))->toBeTrue();

        $compiler = new FoundationReleaseCompiler();
        expect(fn() => $compiler->clear($root))->toThrow(RuntimeException::class, 'must not be a symbolic link')
            ->and(fn() => $compiler->prune($root))->toThrow(RuntimeException::class, 'must not be a symbolic link')
            ->and(fn() => $compiler->buildAndActivate([], $root))->toThrow(RuntimeException::class, 'must not be a symbolic link')
            ->and(file_get_contents($pointer))->toBe('unchanged')
            ->and(file_get_contents($sentinel))->toBe('retain');
    } finally {
        if (is_link($generations)) {
            unlink($generations);
        }
        foundationReleaseInfrastructureRemove($root);
        foundationReleaseInfrastructureRemove($external);
    }
});

it('does not treat linked generation directories as prune candidates', function (): void {
    $root = foundationReleaseInfrastructureRoot();
    $external = foundationReleaseInfrastructureRoot();
    $link = $root . '/generations/linked';

    try {
        foundationReleaseInfrastructureGeneration($external, 'outside');
        foundationReleaseInfrastructureGeneration($root, 'active');
        new ActiveGeneration()->activate($root, 'active');
        expect(symlink($external . '/generations/outside', $link))->toBeTrue();

        expect(new FoundationReleaseCompiler()->prune($root, keep: 1))->toBe([])
            ->and(is_link($link))->toBeTrue()
            ->and(is_file($external . '/generations/outside/foundation.php'))->toBeTrue();
    } finally {
        if (is_link($link)) {
            unlink($link);
        }
        foundationReleaseInfrastructureRemove($root);
        foundationReleaseInfrastructureRemove($external);
    }
});

it('rejects linked release metadata and lock paths without touching their targets', function (): void {
    $root = foundationReleaseInfrastructureRoot();
    $generation = 'owned';
    $directory = $root . '/generations/' . $generation;
    $external = $root . '/sentinel';
    $marker = $directory . '/' . ReleaseGenerationLease::MARKER;
    $build = $root . '/.foundation-build.lock';
    $pointer = $root . '/active.json';
    $active = new ActiveGeneration();

    try {
        foundationReleaseInfrastructureGeneration($root, $generation);
        $active->activate($root, $generation);
        file_put_contents($external, 'unchanged');
        expect(unlink($marker))->toBeTrue()
            ->and(symlink($external, $marker))->toBeTrue()
            ->and(symlink($external, $build))->toBeTrue()
            ->and(unlink($pointer))->toBeTrue()
            ->and(symlink($external, $pointer))->toBeTrue();

        expect(fn() => ReleaseGenerationLease::initialize($directory))->toThrow(RuntimeException::class, 'symbolic link')
            ->and(fn() => ReleaseGenerationLease::acquireShared($root, $generation))->toThrow(RuntimeException::class, 'symbolic link')
            ->and(fn() => FoundationReleaseBuildLock::acquire($root))->toThrow(RuntimeException::class, 'symbolic link')
            ->and(fn() => $active->currentPointer($root))->toThrow(RuntimeException::class, 'symbolic link')
            ->and(fn() => $active->clear($root))->toThrow(RuntimeException::class, 'symbolic link')
            ->and(file_get_contents($external))->toBe('unchanged');
    } finally {
        foundationReleaseInfrastructureRemove($root);
    }
});

it('prunes old generations explicitly while preserving active and newest releases', function (): void {
    $root = foundationReleaseInfrastructureRoot();

    try {
        foreach (['oldest', 'middle', 'active'] as $index => $generation) {
            foundationReleaseInfrastructureGeneration($root, $generation);
            touch($root . '/generations/' . $generation, 100 + $index);
        }
        new ActiveGeneration()->activate($root, 'active');
        $removed = new FoundationReleaseCompiler()->prune($root, keep: 2);

        expect($removed)->toBe(['oldest'])
            ->and(is_dir($root . '/generations/middle'))->toBeTrue()
            ->and(is_dir($root . '/generations/active'))->toBeTrue();
    } finally {
        foundationReleaseInfrastructureRemove($root);
    }
});

it('refuses pruning when the active generation pointer is invalid', function (): void {
    $root = foundationReleaseInfrastructureRoot();

    try {
        foundationReleaseInfrastructureGeneration($root, 'older');
        foundationReleaseInfrastructureGeneration($root, 'newer');
        touch($root . '/generations/older', 100);
        touch($root . '/generations/newer', 200);
        new ActiveGeneration()->activate($root, 'older');
        file_put_contents($root . '/active.json', '{}');

        expect(fn() => new FoundationReleaseCompiler()->prune($root, keep: 1))
            ->toThrow(UnexpectedValueException::class)
            ->and(is_dir($root . '/generations/older'))->toBeTrue()
            ->and(is_dir($root . '/generations/newer'))->toBeTrue();
        file_put_contents($root . '/active.json', str_repeat(' ', 16_385));
        expect(fn() => new FoundationReleaseCompiler()->prune($root, keep: 1))
            ->toThrow(UnexpectedValueException::class, 'exceeds the supported size')
            ->and(is_dir($root . '/generations/older'))->toBeTrue();
        unlink($root . '/active.json');
        mkdir($root . '/active.json');
        expect(fn() => new FoundationReleaseCompiler()->prune($root, keep: 1))
            ->toThrow(RuntimeException::class, 'must be a regular file')
            ->and(fn() => new FoundationReleaseCompiler()->clear($root))
            ->toThrow(RuntimeException::class, 'must be a regular file')
            ->and(is_dir($root . '/generations/older'))->toBeTrue();
    } finally {
        foundationReleaseInfrastructureRemove($root);
    }
});

it('preserves draining generations until their runtime lease is released', function (): void {
    $root = foundationReleaseInfrastructureRoot();
    $compiler = new FoundationReleaseCompiler();

    try {
        foundationReleaseInfrastructureGeneration($root, 'draining');
        foundationReleaseInfrastructureGeneration($root, 'active');
        touch($root . '/generations/draining', 100);
        touch($root . '/generations/active', 200);
        new ActiveGeneration()->activate($root, 'active');

        $lease = ReleaseGenerationLease::acquireShared($root, 'draining');

        try {
            expect($compiler->prune($root, keep: 1))->toBe([])
                ->and(is_dir($root . '/generations/draining'))->toBeTrue();
        } finally {
            $lease->release();
            $lease->release();
        }

        expect($compiler->prune($root, keep: 1))->toBe(['draining'])
            ->and(is_dir($root . '/generations/draining'))->toBeFalse();
    } finally {
        foundationReleaseInfrastructureRemove($root);
    }
});

it('refuses to clear a release root while any generation has a runtime lease', function (): void {
    $root = foundationReleaseInfrastructureRoot();
    $compiler = new FoundationReleaseCompiler();
    $active = new ActiveGeneration();

    try {
        foundationReleaseInfrastructureGeneration($root, 'draining');
        foundationReleaseInfrastructureGeneration($root, 'active');
        $active->activate($root, 'active');
        $lease = ReleaseGenerationLease::acquireShared($root, 'draining');

        try {
            expect(fn() => $compiler->clear($root))->toThrow(RuntimeException::class, 'is in use')
                ->and($active->current($root)['generation'])->toBe('active')
                ->and(is_dir($root . '/generations/draining'))->toBeTrue()
                ->and(is_dir($root . '/generations/active'))->toBeTrue();

            $other = ReleaseGenerationLease::tryExclusive($root, 'active');
            \PHPUnit\Framework\Assert::assertInstanceOf(ReleaseGenerationLease::class, $other);
            $other->release();
        } finally {
            $lease->release();
        }

        expect($compiler->clear($root))->toBeTrue()
            ->and($active->exists($root))->toBeFalse()
            ->and(is_dir($root . '/generations'))->toBeFalse();
    } finally {
        foundationReleaseInfrastructureRemove($root);
    }
});

it('reports and clears active release generations through build-plane APIs', function (): void {
    $root = foundationReleaseInfrastructureRoot();
    $compiler = new FoundationReleaseCompiler();
    $active = new ActiveGeneration();

    try {
        $manifestPath = foundationReleaseInfrastructureGeneration($root, 'reportable');
        $active->activate($root, 'reportable');
        $expectedSha256 = hash_file('sha256', ProbeInput::path($manifestPath));
        if (!is_string($expectedSha256)) {
            throw new RuntimeException('Unable to hash release fixture.');
        }

        $status = $compiler->status($root);
        expect($active->exists($root))->toBeTrue()
            ->and($status['ready'])->toBeTrue()
            ->and($status['generation'])->toBe('reportable')
            ->and($status['manifest'])->toBe($manifestPath)
            ->and($status['manifest_sha256'])->toBe($expectedSha256);

        expect($compiler->clear($root))->toBeTrue()
            ->and($active->exists($root))->toBeFalse()
            ->and(is_dir($root . '/generations'))->toBeFalse()
            ->and($compiler->clear($root))->toBeFalse();

        $cleared = $compiler->status($root);
        expect($cleared['ready'])->toBeFalse()
            ->and($cleared['generation'])->toBeNull()
            ->and($cleared['manifest'])->toBeNull()
            ->and($cleared['manifest_sha256'])->toBeNull();
    } finally {
        foundationReleaseInfrastructureRemove($root);
    }
});

/** @return array<string,mixed> */
function foundationReleaseInfrastructureManifest(string $generation): array
{
    $runtime = static fn(string $name): array => [
        'intermix_path' => $name . '/container.php',
        'digest' => str_repeat('a', 32),
        'metadata_path' => $name . '/container.php.foundation.json',
        'metadata_sha256' => str_repeat('b', 64),
        'capabilities' => [],
    ];

    return [
        'format' => FoundationReleaseManifest::FORMAT,
        'generation' => $generation,
        'environment' => 'production',
        'config_fingerprint' => str_repeat('c', 32),
        'dependency_fingerprint' => FoundationReleaseManifest::dependencyFingerprint(),
        'config_path' => 'config.php',
        'config_sha256' => str_repeat('e', 64),
        'web' => [
            'release_manifest' => 'web/release.json',
            'runtime_manifest_sha256' => str_repeat('d', 64),
            'capabilities' => [],
        ],
        'cli' => $runtime('cli'),
        'worker' => $runtime('worker'),
        'scheduler' => $runtime('scheduler'),
    ];
}

/**
 * @throws \RuntimeException
 * @throws \InvalidArgumentException
 */
function foundationReleaseInfrastructureGeneration(string $root, string $generation): string
{
    $directory = $root . '/generations/' . $generation;
    mkdir($directory, 0777, true);
    ReleaseGenerationLease::initialize($directory);

    return FoundationReleaseManifest::write(
        $directory . '/foundation.php',
        foundationReleaseInfrastructureManifest($generation),
    );
}

function foundationReleaseInfrastructureRoot(): string
{
    $root = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
        . 'foundation-release-infrastructure-' . bin2hex(random_bytes(5));
    mkdir($root . '/generations', 0777, true);

    return $root;
}

function foundationReleaseInfrastructureRemove(string $directory): void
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
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($directory);
}
