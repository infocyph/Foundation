<?php

declare(strict_types=1);

use Infocyph\Foundation\Filesystem\PathManager;

it('uses consistent platform-neutral absolute path syntax without granting path trust', function (): void {
    foreach (['/var/app', 'C:/app', 'C:\\app', '\\\\server\\share', '//server/share'] as $path) {
        expect(PathManager::isAbsolute($path))->toBeTrue();
    }
    foreach (['', 'relative/path', 'C:relative', 'https://example.test/path', 'phar://archive'] as $path) {
        expect(PathManager::isAbsolute($path))->toBeFalse();
    }
});
