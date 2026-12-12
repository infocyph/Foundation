<?php

declare(strict_types=1);

namespace Infocyph;

use InvalidArgumentException;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Messaging\OmnibusWorkerFactory;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;

it('rejects non-finite pool settings and overflowing integer configuration', function (): void {
    $factory = new OmnibusWorkerFactory(new ConfigRepository([
        'messaging' => ['workers' => [
            'overflow' => ['max_messages' => (string) PHP_INT_MAX . '0'],
            'nonfinite' => ['pool' => ['restart_backoff_seconds' => '1e999']],
            'valid' => ['max_messages' => '0005', 'pool' => ['restart_backoff_seconds' => '0.5']],
        ]],
    ]), new RuntimeStateContainer([]));

    expect(fn() => $factory->options('overflow'))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $factory->pool('nonfinite'))->toThrow(InvalidArgumentException::class)
        ->and($factory->options('valid')->maxMessages)->toBe(5)
        ->and($factory->pool('valid')['restart_backoff_seconds'])->toBe(0.5);
});
