<?php

declare(strict_types=1);

use Infocyph\Foundation\Process\ProcessOptions;
use Infocyph\Foundation\Process\ProcessRunner;

it('boots with Foundation core dependencies while optional packages remain unavailable', function (): void {
    $root = dirname(__DIR__, 2);
    $result = new ProcessRunner()->run(
        [PHP_BINARY, $root . '/tests/Fixtures/OptionalCapabilityProbe.php'],
        new ProcessOptions(cwd: $root, timeoutSeconds: 30.0),
    );

    expect($result->successful())->toBeTrue()
        ->and(trim($result->stderr))->toBe('');

    $probe = json_decode(trim($result->stdout), true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($probe)) {
        throw new \UnexpectedValueException('Optional-capability probe must return a JSON object.');
    }
    if (!is_array($probe['base'] ?? null)
        || !is_array($probe['services'] ?? null)
        || !is_array($probe['notifications'] ?? null)
        || !is_array($probe['auth'] ?? null)
        || !is_array($probe['loaded_before_isolation'] ?? null)
    ) {
        throw new \UnexpectedValueException('Optional-capability probe has incomplete structured evidence.');
    }
    expect($probe)->not->toHaveKey('fatal')
        ->and($probe['base']['created_and_booted'] ?? false)->toBeTrue()
        ->and($probe['base']['base_path'] ?? null)->toBe($root)
        ->and($probe['warm_base_path'] ?? null)->toBe($root)
        ->and(array_keys($probe['loaded_before_isolation']))->toBe([
            'database', 'communication', 'filesystem', 'messaging', 'security', 'validation', 'otp', 'webauthn',
        ])
        ->and(array_filter($probe['loaded_before_isolation']))->toBe([]);

    $services = $probe['services'];
    expect(array_keys($services))->toBe([
        'foundation.communication', 'foundation.db', 'foundation.filesystem',
        'foundation.messaging', 'foundation.security', 'foundation.validator',
    ]);
    foreach ($services as $service => $state) {
        if (!is_array($state)) {
            throw new \UnexpectedValueException('Optional capability service evidence must be structured.');
        }
        expect($state['has'] ?? true)->toBeFalse()
            ->and($state['message'] ?? null)->toBeString()
            ->and($state['message'])->toContain(
                'Unable to resolve service "' . $service . '".',
                "No entry found for '" . $service . "'.",
            );
    }

    expect($probe['notifications']['dispatcher_available'] ?? false)->toBeTrue()
        ->and($probe['notifications']['mail_error'] ?? null)->toBeString()
        ->and($probe['notifications']['mail_error'])
        ->toContain('optional infocyph/talkingbytes email integration');

    if (!is_array($probe['auth']['default'] ?? null)
        || !is_array($probe['auth']['otp'] ?? null)
        || !is_array($probe['auth']['webauthn'] ?? null)) {
        throw new \UnexpectedValueException('Optional authentication probe must contain driver evidence.');
    }
    expect($probe['auth']['default']['resolved'] ?? false)->toBeTrue()
        ->and($probe['auth']['default']['message'] ?? null)->toBeNull()
        ->and($probe['auth']['otp']['message'] ?? null)->toBeString()
        ->and($probe['auth']['otp']['message'])->toContain(
            'The selected auth driver requires infocyph/otp;',
            'module:install security.mfa',
        )
        ->and($probe['auth']['webauthn']['message'] ?? null)->toBeString()
        ->and($probe['auth']['webauthn']['message'])->toContain(
            'The selected auth driver requires infocyph/otp;',
            'module:install security.passkey',
        );
});

it('does not probe optional package classes when the capability topology is explicitly empty', function (): void {
    $root = dirname(__DIR__, 2);
    $result = new ProcessRunner()->run(
        [PHP_BINARY, $root . '/tests/Fixtures/ExplicitCapabilityProbe.php'],
        new ProcessOptions(cwd: $root, timeoutSeconds: 30.0),
    );

    expect($result->successful())->toBeTrue()
        ->and(trim($result->stderr))->toBe('')
        ->and(json_decode(trim($result->stdout), true, flags: JSON_THROW_ON_ERROR))->toBe([]);
});
