<?php

declare(strict_types=1);

use Infocyph\Foundation\Config\ConfigExportValidator;
use Infocyph\Foundation\Runtime\ForkSafetyTracker;

it('identifies runtime objects in otherwise declarative worker configuration', function (): void {
    expect(ConfigExportValidator::forkUnsafe(['queue' => ['name' => 'default', 'limit' => 5]]))->toBeNull()
        ->and(ConfigExportValidator::forkUnsafe(['queue' => ['handler' => new stdClass()]]))->toBe([
            'path' => 'config.queue.handler',
            'type' => stdClass::class,
        ]);
});

it('rejects excessive worker configuration nesting before recursive traversal can grow without bound', function (): void {
    $config = ['value' => true];
    for ($depth = 0; $depth < 65; ++$depth) {
        $config = ['nested' => $config];
    }

    $unsafe = ConfigExportValidator::forkUnsafe($config);
    expect($unsafe['type'] ?? null)->toBe('excessive nesting');
});

it('retains only the first process-bound service identity for the fork guard', function (): void {
    $tracker = new ForkSafetyTracker();
    expect($tracker->firstResolvedService())->toBeNull();

    $tracker->mark('123');
    $tracker->mark('different-service');
    $tracker->mark('123');

    expect($tracker->firstResolvedService())->toBe('123')
        ->and(new ForkSafetyTracker()->firstResolvedService())->toBeNull();
});
