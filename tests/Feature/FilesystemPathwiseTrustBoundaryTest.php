<?php

declare(strict_types=1);

use Infocyph\Foundation\Config\ConfigLoader;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Filesystem\FilesystemResponseFactory;
use Infocyph\Foundation\Filesystem\FilesystemTransferFactory;
use Infocyph\Foundation\Filesystem\FilesystemUploadRequestHandler;
use Infocyph\Foundation\Filesystem\PathManager;
use Infocyph\Foundation\Filesystem\StorageLinkManager;
use Infocyph\Foundation\Foundation;
use Infocyph\Pathwise\Exceptions\DownloadException;
use Infocyph\Pathwise\Exceptions\PolicyViolationException;
use Infocyph\Pathwise\Storage\StorageContext;
use Infocyph\Pathwise\StreamHandler\UploadTrustProfile;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Body\FileBody;

it('applies the Pathwise 4.3 untrusted upload profile to Webrick-facing transfers', function (): void {
    $basePath = foundationPathwiseBase('upload');
    $source = null;

    try {
        $app = Foundation::web([
            'base_path' => $basePath,
            '_config_cache' => false,
            'router' => ['cache' => false],
        ]);
        $app->boot();

        $processor = $app->make(FilesystemTransferFactory::class)->upload('tests/strict', 'uploads');
        $info = $processor->getInfo();

        expect($processor->getTrustProfile())->toBe(UploadTrustProfile::UNTRUSTED_DATA)
            ->and($info['maxChunkCount'])->toBeGreaterThan(0)
            ->and($info['maxChunkSize'])->toBeGreaterThan(0)
            ->and($info['namingStrategy'])->toBe('hash')
            ->and($info['strictContentTypeValidation'])->toBeTrue();

        $source = tempnam(sys_get_temp_dir(), 'foundation-pathwise-');
        if ($source === false) {
            throw new RuntimeException('Unable to allocate the upload source.');
        }
        if (file_put_contents($source, 'strict upload body') !== strlen('strict upload body')) {
            throw new RuntimeException('Unable to write the upload source.');
        }

        $request = Request::fake(
            headers: ['Host' => 'localhost'],
            method: 'POST',
            uri: 'http://localhost/upload',
        )->withUploadedFiles(['file' => [
            'tmp_name' => $source,
            'size' => ((int) filesize($source)),
            'error' => UPLOAD_ERR_OK,
            'name' => '../../client-owned.txt',
            'type' => 'text/plain',
        ]]);

        $stored = $app->make(FilesystemUploadRequestHandler::class)
            ->processUploadRequest($request, directory: 'tests/strict', disk: 'uploads');
        [$disk, $location] = $app->make(StorageContext::class)
            ->resolve($stored, 'uploads');

        expect($stored)->toStartWith('uploads://tests/strict/upload_')
            ->and($stored)->not->toContain('client-owned')
            ->and($stored)->not->toContain('..')
            ->and($disk->read($location))->toBe('strict upload body');

    } finally {
        if (is_string($source) && is_file($source)) {
            unlink($source);
        }
        foundationPathwiseRemove($basePath);
    }
});

it('resolves public files through Pathwise before Webrick owns the response', function (): void {
    $basePath = foundationPathwiseBase('public');
    mkdir($basePath . '/public/assets', 0775, true);
    file_put_contents($basePath . '/public/assets/app.css', 'body{display:block}');
    file_put_contents($basePath . '/private.txt', 'private');

    try {
        $app = Foundation::web([
            'base_path' => $basePath,
            '_config_cache' => false,
            'router' => ['cache' => false],
        ]);
        $app->boot();

        $responses = $app->make(FilesystemResponseFactory::class);
        $request = Request::fake(
            headers: ['Host' => 'localhost'],
            uri: 'http://localhost/assets/app.css',
        );
        $response = $responses->publicFile($request, 'assets/app.css');

        expect($response->getStatusCode())->toBe(200)
            ->and($response->getHeaderLine('Content-Disposition'))->toContain('inline;')
            ->and($response->getFileBody())->toBeInstanceOf(FileBody::class)
            ->and($response->getProducer())->toBeNull()
            ->and($response->getFileBody()?->read(strlen('body{display:block}')))->toBe('body{display:block}');

        expect(fn() => $responses->publicFile($request, '../private.txt'))
            ->toThrow(DownloadException::class, 'traversal');

        $link = $basePath . '/public/assets/private-link.txt';
        if (PHP_OS_FAMILY !== 'Windows') {
            expect(symlink($basePath . '/private.txt', $link))->toBeTrue();
            expect(fn() => $responses->publicFile($request, 'assets/private-link.txt'))
                ->toThrow(DownloadException::class, 'symbolic link');
            unlink($link);
        }
    } finally {
        foundationPathwiseRemove($basePath);
    }
});

it('preserves Pathwise traversal rejection before resolving configured absolute storage links', function (): void {
    $basePath = foundationPathwiseBase('links');
    mkdir($basePath . '/public', 0775);
    mkdir($basePath . '/storage', 0775);

    try {
        $link = $basePath . '/public/shared';
        $target = $basePath . '/storage/shared';
        $paths = new PathManager($basePath);

        foreach ([
            [$basePath . '/public/../public/shared', $target],
            [$link, $basePath . '/storage/../storage/shared'],
            ['public/../public/shared', $target],
        ] as [$configuredLink, $configuredTarget]) {
            $manager = new StorageLinkManager(
                new ConfigRepository(['filesystem' => ['links' => [$configuredLink => $configuredTarget]]]),
                $paths,
            );
            expect(fn() => $manager->create())->toThrow(PolicyViolationException::class, 'traversal')
                ->and(fn() => $manager->status())->toThrow(PolicyViolationException::class, 'traversal')
                ->and(fn() => $manager->remove())->toThrow(PolicyViolationException::class, 'traversal')
                ->and(is_link($link))->toBeFalse()
                ->and(is_dir($target))->toBeFalse();
        }

        $manager = new StorageLinkManager(
            new ConfigRepository(['filesystem' => ['links' => [$link => $target]]]),
            $paths,
        );
        expect($manager->create()[0]['created'])->toBeTrue()
            ->and($manager->create()[0]['created'])->toBeFalse()
            ->and($manager->status()[0]['matches'])->toBeTrue()
            ->and($manager->remove()[0]['removed'])->toBeTrue()
            ->and(is_dir($target))->toBeTrue();
    } finally {
        foundationPathwiseRemove($basePath);
    }
});

it('reproduces inherited storage-link mappings and permits explicit replacement through configuration layers', function (): void {
    $basePath = foundationPathwiseBase('link-layers');
    mkdir($basePath . '/config', 0775);
    mkdir($basePath . '/custom-public', 0775);
    mkdir($basePath . '/custom-storage', 0775);

    try {
        $link = $basePath . '/custom-public/shared';
        $target = $basePath . '/custom-storage/shared';
        $paths = new PathManager($basePath, ['public' => 'custom-public', 'storage' => 'custom-storage']);
        $inline = [
            'base_path' => $basePath,
            '_config_cache' => false,
            'filesystem' => ['links' => [$link => $target]],
        ];
        $loader = new ConfigLoader();
        $merged = $loader->load($inline);
        expect($merged->get('filesystem.links'))->toBe([
            'public/storage' => 'storage/app/public',
            $link => $target,
        ])->and(fn() => new StorageLinkManager($merged, $paths)->create())
            ->toThrow(PolicyViolationException::class);

        file_put_contents($basePath . '/config/filesystem.php', "<?php\nreturn ['links' => []];\n");
        $replaced = $loader->load($inline);
        expect($replaced->get('filesystem.links'))->toBe([$link => $target]);
        $manager = new StorageLinkManager($replaced, $paths);
        expect($manager->create()[0]['created'])->toBeTrue()
            ->and($manager->status()[0]['matches'])->toBeTrue()
            ->and($manager->remove()[0]['removed'])->toBeTrue()
            ->and(is_dir($target))->toBeTrue();
    } finally {
        foundationPathwiseRemove($basePath);
    }
});

function foundationPathwiseBase(string $suffix): string
{
    $base = sys_get_temp_dir() . '/foundation-pathwise-' . $suffix . '-' . bin2hex(random_bytes(6));
    mkdir($base, 0775, true);

    return $base;
}

/** @throws \UnexpectedValueException */
function foundationPathwiseRemove(string $directory): void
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

        if ($file->isLink()) {
            unlink($file->getPathname());

            continue;
        }
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($directory);
}
