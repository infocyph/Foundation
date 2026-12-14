<?php

declare(strict_types=1);

use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Session\SessionConfig;

it('rejects unusable session lock durations before contacting a backend', function (string $key, mixed $value): void {
    expect(fn() => SessionConfig::fromRepository(
        new ConfigRepository(['session' => ['lock' => [$key => $value]]]),
        sys_get_temp_dir(),
    ))->toThrow(InvalidArgumentException::class, 'session.lock.' . $key);
})->with(['wait', 'lease'])->with([INF, -INF, NAN, -1, '1', true]);

it('allows finite fractional durations and a nonblocking wait but rejects a zero lease', function (): void {
    $config = SessionConfig::fromRepository(new ConfigRepository([
        'session' => ['lock' => ['wait' => 0, 'lease' => 0.25]],
    ]), sys_get_temp_dir());

    expect($config->lockWaitSeconds)->toBe(0.0)
        ->and($config->lockLeaseSeconds)->toBe(0.25)
        ->and(fn() => SessionConfig::fromRepository(new ConfigRepository([
            'session' => ['lock' => ['lease' => 0]],
        ]), sys_get_temp_dir()))->toThrow(InvalidArgumentException::class, 'session.lock.lease');
});

it('preserves session path and nullable string configuration semantics with shared normalizers', function (): void {
    $base = sys_get_temp_dir() . '/foundation-session-config';
    $config = SessionConfig::fromRepository(new ConfigRepository([
        'app' => ['base_path' => $base],
        'session' => [
            'stores' => [
                'file' => ['path' => 'custom/sessions'],
                'cache' => ['store' => ''],
                'database' => ['connection' => 'primary'],
            ],
            'cookie' => ['domain' => false],
        ],
    ]), $base . '/default');

    expect($config->filePath)->toBe($base . DIRECTORY_SEPARATOR . 'custom/sessions')
        ->and($config->cacheStore)->toBeNull()
        ->and($config->databaseConnection)->toBe('primary')
        ->and($config->cookieDomain)->toBeNull();

    $absolute = SessionConfig::fromRepository(new ConfigRepository([
        'app' => ['base_path' => $base],
        'session' => ['stores' => ['file' => ['path' => $base . '/absolute/']]],
    ]), $base . '/default');
    expect($absolute->filePath)->toBe($base . '/absolute');
});

it('rejects nonpositive file-session payload limits before accessing storage', function (int $limit): void {
    expect(fn() => new \Infocyph\Foundation\Session\Store\FileSessionStore(sys_get_temp_dir(), $limit))
        ->toThrow(InvalidArgumentException::class, 'Browser session payload limit must be positive.');
})->with([0, -1, PHP_INT_MIN]);
