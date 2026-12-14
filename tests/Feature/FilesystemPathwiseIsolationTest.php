<?php

declare(strict_types=1);

use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Filesystem\FilesystemServiceProvider;
use Infocyph\Foundation\Filesystem\PathManager;
use Infocyph\Pathwise\Storage\StorageContext;


it('isolates identical logical disk names across Foundation applications in one process', function (): void {
    $baseA = sys_get_temp_dir() . '/foundation-pathwise-a-' . bin2hex(random_bytes(5));
    $baseB = sys_get_temp_dir() . '/foundation-pathwise-b-' . bin2hex(random_bytes(5));
    mkdir($baseA, 0775, true);
    mkdir($baseB, 0775, true);

    $configuration = static fn(string $root): ConfigRepository => new ConfigRepository([
        'filesystem' => [
            'default' => 'uploads',
            'disks' => [
                'uploads' => ['driver' => 'local', 'root' => $root],
            ],
        ],
    ]);

    $storageA = FilesystemServiceProvider::storageContext($configuration('storage/uploads'), new PathManager($baseA));
    $storageB = FilesystemServiceProvider::storageContext($configuration('storage/uploads'), new PathManager($baseB));

    try {
        expect($storageA)->not->toBe($storageB)
            ->and($storageA->path('same.txt', 'uploads'))->toBe('uploads://same.txt')
            ->and($storageB->path('same.txt', 'uploads'))->toBe('uploads://same.txt')
            ->and($storageA->localPath('same.txt', 'uploads'))->not->toBe($storageB->localPath('same.txt', 'uploads'));

        $storageA->filesystem('uploads')->write('same.txt', 'application-a');
        $storageB->filesystem('uploads')->write('same.txt', 'application-b');

        expect($storageA->filesystem('uploads')->read('same.txt'))->toBe('application-a')
            ->and($storageB->filesystem('uploads')->read('same.txt'))->toBe('application-b');
    } finally {
        foundationPathwiseIsolationRemove($baseA);
        foundationPathwiseIsolationRemove($baseB);
    }
});

it('keeps interleaved Fiber storage operations bound to the owning context', function (): void {
    $baseA = sys_get_temp_dir() . '/foundation-pathwise-fiber-a-' . bin2hex(random_bytes(5));
    $baseB = sys_get_temp_dir() . '/foundation-pathwise-fiber-b-' . bin2hex(random_bytes(5));
    mkdir($baseA, 0775, true);
    mkdir($baseB, 0775, true);

    $make = static fn(string $base): StorageContext => FilesystemServiceProvider::storageContext(
        new ConfigRepository([
            'filesystem' => [
                'default' => 'uploads',
                'disks' => ['uploads' => ['driver' => 'local', 'root' => 'storage/uploads']],
            ],
        ]),
        new PathManager($base),
    );
    $storageA = $make($baseA);
    $storageB = $make($baseB);

    try {
        $fiberA = new Fiber(function () use ($storageA): string {
            $storageA->filesystem('uploads')->write('fiber.txt', 'A');
            expect(Fiber::suspend())->toBeNull();

            return $storageA->filesystem('uploads')->read('fiber.txt');
        });
        $fiberB = new Fiber(function () use ($storageB): string {
            $storageB->filesystem('uploads')->write('fiber.txt', 'B');
            expect(Fiber::suspend())->toBeNull();

            return $storageB->filesystem('uploads')->read('fiber.txt');
        });

        $fiberA->start();
        $fiberB->start();
        $fiberB->resume();
        $fiberA->resume();

        expect($fiberA->getReturn())->toBe('A')
            ->and($fiberB->getReturn())->toBe('B');
    } finally {
        foundationPathwiseIsolationRemove($baseA);
        foundationPathwiseIsolationRemove($baseB);
    }
});

it('rejects an invalid default disk while constructing the application storage context', function (): void {
    expect(fn() => FilesystemServiceProvider::storageContext(
        new ConfigRepository([
            'filesystem' => [
                'default' => 'missing',
                'disks' => ['uploads' => ['driver' => 'local', 'root' => 'storage/uploads']],
            ],
        ]),
        new PathManager(sys_get_temp_dir()),
    ))->toThrow(InvalidArgumentException::class, "Default filesystem 'missing' is not configured");
});

/** @throws \UnexpectedValueException */
function foundationPathwiseIsolationRemove(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }

    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($files as $file) {
        if (!($file instanceof \SplFileInfo)) {
            throw new \UnexpectedValueException('Unexpected directory iterator entry.');
        }

        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($directory);
}
