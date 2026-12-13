<?php

declare(strict_types=1);

use Infocyph\Foundation\Application\Application;
use Infocyph\Foundation\Filesystem\FilesystemResponseFactory;
use Infocyph\Foundation\Foundation;
use Infocyph\Pathwise\Storage\StorageContext;
use Infocyph\Webrick\Request\Request;


/**
 * @param array<string, array{enabled:bool}> $offload
 * @return array{Application,string}
 * @throws \Exception
 * @throws \LogicException
 * @throws \Psr\Cache\InvalidArgumentException
 * @throws \Throwable
 */
function foundationFilesystemOffloadApp(array $offload = []): array
{
    $basePath = sys_get_temp_dir() . '/foundation-filesystem-offload-' . bin2hex(random_bytes(5));
    mkdir($basePath, 0775, true);

    return [Foundation::web([
        'base_path' => $basePath,
        '_config_cache' => false,
        'router' => ['cache' => false],
        'filesystem' => ['offload' => $offload],
    ]), $basePath];
}

it('keeps native file offload disabled unless the application opts in explicitly', function (): void {
    [$app, $basePath] = foundationFilesystemOffloadApp();
    $app->boot();
    $responses = $app->make(FilesystemResponseFactory::class);
    $request = Request::fake(headers: ['Host' => 'localhost'], uri: 'http://localhost/download');

    try {
        expect(fn() => $responses->xSendfile($request, 'payload.txt'))
            ->toThrow(LogicException::class, 'X-Sendfile responses are disabled');
        expect(fn() => $responses->xAccelRedirect($request, '/internal/payload.txt', 'payload.txt'))
            ->toThrow(LogicException::class, 'X-Accel-Redirect responses are disabled');
    } finally {
        foundationFilesystemOffloadRemoveDirectory($basePath);
    }
});

it('preserves explicit X-Sendfile and X-Accel policy without Foundation body emission', function (): void {
    [$app, $basePath] = foundationFilesystemOffloadApp([
        'x_sendfile' => ['enabled' => true],
        'x_accel_redirect' => ['enabled' => true],
    ]);
    $app->boot();
    $storage = $app->make(StorageContext::class);
    $responses = $app->make(FilesystemResponseFactory::class);
    $disk = $storage->filesystem('uploads');
    $directory = 'tests/offload-' . bin2hex(random_bytes(8));
    $relativePath = $directory . '/payload.txt';
    $contents = 'Foundation native offload policy';
    $disk->write($relativePath, $contents);

    try {
        $request = Request::fake(headers: ['Host' => 'localhost'], uri: 'http://localhost/download');
        $localPath = $storage->localPath($relativePath, 'uploads');
        $sendfile = $responses->xSendfile(
            $request,
            $relativePath,
            directory: $directory,
            disk: 'uploads',
            headers: ['X-Foundation-Test' => 'sendfile'],
        );

        expect($sendfile->getStatusCode())->toBe(200)
            ->and($sendfile->getHeaderLine('X-Sendfile'))->toBe($localPath)
            ->and($sendfile->getHeaderLine('X-Foundation-Test'))->toBe('sendfile')
            ->and($sendfile->getBodySize())->toBe(0)
            ->and($sendfile->getFileBody())->toBeNull()
            ->and($sendfile->getProducer())->toBeNull();

        $accel = $responses->xAccelRedirect(
            $request,
            '/protected/foundation/payload.txt',
            $relativePath,
            directory: $directory,
            disk: 'uploads',
            inline: true,
        );
        expect($accel->getStatusCode())->toBe(200)
            ->and($accel->getHeaderLine('X-Accel-Redirect'))->toBe('/protected/foundation/payload.txt')
            ->and($accel->getHeaderLine('Content-Disposition'))->toContain('inline;')
            ->and($accel->getBodySize())->toBe(0)
            ->and($accel->getFileBody())->toBeNull()
            ->and($accel->getProducer())->toBeNull();

        expect(fn() => $responses->xSendfile($request, 's3://bucket/payload.txt'))
            ->toThrow(InvalidArgumentException::class, 'X-Sendfile requires a local filesystem path');
        expect(fn() => $responses->xAccelRedirect($request, '   ', $relativePath, disk: 'uploads'))
            ->toThrow(InvalidArgumentException::class, 'internal path must be non-empty');

        foreach (['X-Sendfile', 'x-sendfile', 'X-Accel-Redirect', 'x-accel-redirect'] as $header) {
            expect(fn() => $responses->xSendfile(
                $request,
                $relativePath,
                directory: $directory,
                disk: 'uploads',
                headers: [$header => '/unvalidated/path'],
            ))->toThrow(InvalidArgumentException::class, 'File offload headers are owned by the response factory.');
        }

        $etag = $sendfile->getHeaderLine('ETag');
        expect($etag)->not->toBe('');

        $conditional = $responses->xSendfile(
            Request::fake(
                headers: ['Host' => 'localhost', 'If-None-Match' => $etag],
                uri: 'http://localhost/download',
            ),
            $relativePath,
            directory: $directory,
            disk: 'uploads',
        );
        expect($conditional->getStatusCode())->toBe(304)
            ->and($conditional->getHeaderLine('ETag'))->toBe($etag)
            ->and($conditional->hasHeader('X-Sendfile'))->toBeFalse()
            ->and($conditional->getBodySize())->toBe(0);
    } finally {
        if ($disk->directoryExists($directory)) {
            $disk->deleteDirectory($directory);
        }
        foundationFilesystemOffloadRemoveDirectory($basePath);
    }
});

/**
 * @throws \UnexpectedValueException
 */
function foundationFilesystemOffloadRemoveDirectory(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }

    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($files as $file) {
        if (!$file instanceof \SplFileInfo) {
            throw new \UnexpectedValueException('Filesystem fixture iterator yielded an invalid entry.');
        }
        $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($directory);
}

it('removes directory symlinks from offload fixtures without removing their targets', function (): void {
    $root = sys_get_temp_dir() . '/foundation-offload-cleanup-' . bin2hex(random_bytes(8));
    mkdir($root . '/fixture', 0700, true);
    mkdir($root . '/target', 0700);
    file_put_contents($root . '/target/marker', 'outside');

    try {
        expect(symlink($root . '/target', $root . '/fixture/linked'))->toBeTrue();
        foundationFilesystemOffloadRemoveDirectory($root . '/fixture');
        expect(is_dir($root . '/fixture'))->toBeFalse()
            ->and(file_get_contents($root . '/target/marker'))->toBe('outside');
    } finally {
        new \Symfony\Component\Filesystem\Filesystem()->remove($root);
    }
});
