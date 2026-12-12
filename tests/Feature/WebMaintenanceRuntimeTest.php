<?php

declare(strict_types=1);

use Infocyph\Foundation\Cache\CacheManager;
use Infocyph\Foundation\Cache\FoundationCacheKey;
use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Operations\MaintenanceManager;
use Infocyph\Foundation\Operations\MaintenanceRuntimeState;
use Infocyph\Webrick\Request\Request;

it('keeps maintenance state out of the mutable development router path', function (): void {
    $project = webMaintenanceProject();
    $marker = $project . '/route-hit.txt';

    try {
        $app = Foundation::web([
            'base_path' => $project,
            'operations' => [
                'maintenance' => [
                    'driver' => 'file',
                    'path' => 'storage/framework/maintenance.json',
                ],
            ],
        ]);
        $maintenance = $app->make(MaintenanceManager::class);
        $state = $maintenance->enable(37, 'Planned maintenance');

        expect($state['enabled'])->toBeTrue()
            ->and($state['retry_after'])->toBe(37)
            ->and($state['message'])->toBe('Planned maintenance')
            ->and($state['driver'])->toBe('file');

        $activeDuringMaintenance = $app->handle(webMaintenanceRequest());
        $activePayload = json_decode((string) $activeDuringMaintenance->getBody(), true, flags: JSON_THROW_ON_ERROR);

        expect($activeDuringMaintenance->getStatusCode())->toBe(200)
            ->and($activePayload)->toBe(['ok' => true])
            ->and(file_get_contents($marker))->toBe('hit');

        expect($maintenance->disable())->toBeTrue()
            ->and($maintenance->status()['enabled'])->toBeFalse();

        unlink($marker);
        $activeAfterMaintenance = $app->handle(webMaintenanceRequest());
        $afterPayload = json_decode((string) $activeAfterMaintenance->getBody(), true, flags: JSON_THROW_ON_ERROR);

        expect($activeAfterMaintenance->getStatusCode())->toBe(200)
            ->and($afterPayload)->toBe(['ok' => true])
            ->and(file_get_contents($marker))->toBe('hit');
    } finally {
        webMaintenanceRemoveDirectory($project);
    }
});

it('uses safe native cache keys for maintenance while preserving valid explicit keys', function (): void {
    $project = webMaintenanceProject();

    try {
        $app = Foundation::cli([
            'app' => ['base_path' => $project, 'env' => 'testing'],
            'cache' => [
                'default' => 'maintenance',
                'stores' => ['maintenance' => ['driver' => 'file', 'path' => 'storage/cache/maintenance']],
            ],
            'operations' => ['maintenance' => ['driver' => 'cache', 'store' => 'maintenance']],
        ]);
        $manager = $app->make(MaintenanceManager::class);
        $cache = $app->make(CacheManager::class)->store('maintenance');
        $key = FoundationCacheKey::security('maintenance', 'foundation.maintenance.v1', 'foundation:maintenance');

        expect($manager->enable(37, 'Cache maintenance')['enabled'])->toBeTrue()
            ->and($cache->get($key))->toBeArray()
            ->and($manager->status()['retry_after'])->toBe(37)
            ->and($manager->disable())->toBeTrue()
            ->and($manager->status()['enabled'])->toBeFalse();

        $app->config()->set('operations.maintenance.key', 'maintenance-valid');
        expect($manager->enable()['enabled'])->toBeTrue()
            ->and($cache->get('maintenance-valid'))->toBeArray()
            ->and($manager->disable())->toBeTrue();
    } finally {
        webMaintenanceRemoveDirectory($project);
    }
});

it('does not extend a stale maintenance snapshot after a failed refresh', function (): void {
    $project = webMaintenanceProject();
    $path = $project . '/maintenance.json';

    try {
        $app = Foundation::cli([
            'app' => ['base_path' => $project, 'env' => 'testing'],
            'operations' => ['maintenance' => ['driver' => 'file', 'path' => $path]],
        ]);
        $manager = $app->make(MaintenanceManager::class);
        $runtime = new MaintenanceRuntimeState($manager, 1);
        expect($runtime->status()['enabled'])->toBeFalse();
        usleep(5_000);
        file_put_contents($path, '');

        expect(fn() => $runtime->status())->toThrow(RuntimeException::class, 'Unable to read maintenance state')
            ->and(fn() => $runtime->status())->toThrow(RuntimeException::class, 'Unable to read maintenance state');
    } finally {
        webMaintenanceRemoveDirectory($project);
    }
});

function webMaintenanceProject(): string
{
    $project = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR
        . 'foundation-web-maintenance-'
        . bin2hex(random_bytes(5));
    $routes = $project . '/routes';
    mkdir($routes, 0775, true);
    file_put_contents($routes . '/web.php', <<<'PHP'
<?php

declare(strict_types=1);

use Infocyph\Foundation\Application\Application;
use Infocyph\Webrick\Response\Response;
use Infocyph\Webrick\Router\Facade\Router;

Router::get('/maintenance-probe', static function (Application $application): Response {
    file_put_contents($application->basePath('route-hit.txt'), 'hit', LOCK_EX);

    return Response::json(['ok' => true]);
});
PHP);

    return $project;
}

/**
 * @throws \InvalidArgumentException
 */
function webMaintenanceRequest(): Request
{
    return Request::fake(
        headers: [
            'Accept' => 'application/json',
            'Host' => 'example.test',
        ],
        uri: 'https://example.test/maintenance-probe',
    );
}

function webMaintenanceRemoveDirectory(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }

    $entries = scandir($directory);
    if ($entries === false) {
        return;
    }

    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $directory . DIRECTORY_SEPARATOR . $entry;
        if (is_link($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            webMaintenanceRemoveDirectory($path);
        } else {
            unlink($path);
        }
    }

    rmdir($directory);
}
