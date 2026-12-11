<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Tests\Feature;

use Exception;
use Infocyph\Foundation\Application\FoundationBuildContext;

use Infocyph\Foundation\Application\RuntimeMode;
use Infocyph\Foundation\Application\ServiceRegistry;
use Infocyph\Foundation\Bootstrap\Bootstrapper;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Module\ModuleFeatureCapabilityPolicy;
use Infocyph\Foundation\Config\Internal\ConfiguredCapabilities;
use Infocyph\Foundation\Container\FoundationGraph;
use Infocyph\Foundation\Database\DatabaseServiceProvider;
use Infocyph\Foundation\Filesystem\FilesystemServiceProvider;
use Infocyph\Foundation\Messaging\MessagingServiceProvider;
use Infocyph\Foundation\Module\ModuleArchitectureCatalog;
use LogicException;

it('keeps original capability contracts when module selection is absent', function (): void {
    $context = FoundationBuildContext::fromConfig(
        new ConfigRepository(['app' => ['capabilities' => ['database', 'filesystem']]]),
        RuntimeMode::Cli,
    );

    expect($context->featureSelections)->toBeNull()
        ->and($context->permitsCapability('database'))->toBeTrue()
        ->and($context->permitsCapability('filesystem'))->toBeTrue()
        ->and($context->permitsCapability('auth'))->toBeFalse();
});

it('limits only specialist features and retains the explicitly selected Core topology', function (): void {
    $context = FoundationBuildContext::fromConfig(new ConfigRepository([
        'app' => ['capabilities' => ['database', 'filesystem', 'messaging', 'auth', 'cache']],
        'modules' => ['features' => ['data.database' => true]],
    ]), RuntimeMode::Cli);

    expect($context->featureSelections)->toBe(['data.database' => true])
        ->and($context->hasFeature('data.database'))->toBeTrue()
        ->and($context->hasFeature('data.filesystem'))->toBeFalse()
        ->and($context->permitsCapability('database'))->toBeTrue()
        ->and($context->permitsCapability('filesystem'))->toBeFalse()
        ->and($context->permitsCapability('messaging'))->toBeFalse()
        ->and($context->permitsCapability('auth'))->toBeTrue()
        ->and($context->permitsCapability('cache'))->toBeTrue();
});

it('keeps Core Runwire available without granting unselected specialist capabilities', function (): void {
    $context = FoundationBuildContext::fromConfig(new ConfigRepository([
        'app' => ['capabilities' => []],
        'modules' => ['features' => ['data.database' => true]],
    ]), RuntimeMode::Worker);

    expect($context->hasCapability('runwire'))->toBeTrue()
        ->and($context->permitsCapability('database'))->toBeFalse()
        ->and($context->permitsCapability('runwire'))->toBeTrue()
        ->and($context->permitsCapability('auth'))->toBeFalse()
        ->and(new ConfiguredCapabilities(new ConfigRepository([
            'app' => ['capabilities' => []],
            'modules' => ['features' => [], 'capabilities' => ['runwire' => false]],
        ]))->enabled('runwire'))->toBeTrue();
});

it('refuses malformed, bare, unknown or non-boolean module feature overrides before building', function (): void {
    foreach ([
        ['data.database'],
        ['data.database' => 'true'],
        ['database' => true],
        ['core.auth' => true],
        ['execution.unknown' => true],
        ['execution.runtime' => true],
    ] as $features) {
        expect(fn() => FoundationBuildContext::fromConfig(new ConfigRepository([
            'modules' => ['features' => $features],
        ]), RuntimeMode::Cli))->toThrow(Exception::class);
    }
});

it('creates a deterministic policy for eight independently selectable features across runtime modes', function (): void {
    $catalog = new ModuleArchitectureCatalog();
    $all = [];
    foreach ($catalog->all() as $module => $definition) {
        foreach (array_keys($definition['features']) as $feature) {
            $all[] = $module . '.' . $feature;
        }
    }

    foreach ([RuntimeMode::Web, RuntimeMode::Cli, RuntimeMode::Worker, RuntimeMode::Scheduler] as $mode) {
        foreach ($all as $selected) {
            $context = FoundationBuildContext::fromConfig(new ConfigRepository([
                'modules' => ['features' => [$selected => true]],
            ]), $mode);

            expect($context->hasFeature($selected))->toBeTrue();
            foreach ($all as $other) {
                if ($other !== $selected) {
                    expect($context->hasFeature($other))->toBeFalse();
                }
            }
        }
    }
});

it('contributes only selected optional native providers before the InterMix graph is built', function (): void {
    $config = new ConfigRepository([
        'app' => ['capabilities' => ['database', 'filesystem', 'messaging']],
        'modules' => ['features' => ['data.database' => true]],
    ]);
    $context = FoundationBuildContext::fromConfig($config, RuntimeMode::Cli);
    $builder = FoundationGraph::compose($context);
    $providers = new ServiceRegistry();
    new Bootstrapper()->compose($builder, $context, $providers);
    $names = $providers->classes();

    expect($names)->toContain(DatabaseServiceProvider::class)
        ->not->toContain(FilesystemServiceProvider::class, MessagingServiceProvider::class)
        ->and($builder->definitionGraph()->hasDefinition(\Infocyph\DBLayer\Connection\Connection::class))->toBeBool();
});

it('never silently activates OTP MFA when only passkeys are selected', function (): void {
    $config = new ConfigRepository([
        'app' => ['capabilities' => ['auth']],
        'auth' => ['drivers' => ['mfa' => 'otp']],
        'modules' => ['features' => ['security.passkey' => true]],
    ]);
    $context = FoundationBuildContext::fromConfig($config, RuntimeMode::Cli);

    expect(fn() => new \Infocyph\Foundation\Auth\AuthServiceProvider()->contribute(
        FoundationGraph::compose($context),
        $context,
    ))->toThrow(LogicException::class, 'security.mfa');
});

it('never silently activates WebAuthn when only MFA is selected', function (): void {
    $config = new ConfigRepository([
        'app' => ['capabilities' => ['auth']],
        'auth' => ['drivers' => ['passkey' => 'webauthn']],
        'modules' => ['features' => ['security.mfa' => true]],
    ]);
    $context = FoundationBuildContext::fromConfig($config, RuntimeMode::Cli);

    expect(fn() => new \Infocyph\Foundation\Auth\AuthServiceProvider()->contribute(
        FoundationGraph::compose($context),
        $context,
    ))->toThrow(LogicException::class, 'security.passkey');
});

it('rejects optional features with unsatisfied conditional prerequisites', function (): void {
    foreach ([
        [
            ['execution.messaging' => true],
            ['messaging' => ['durable' => ['enabled' => true]]],
            'data.database',
        ],
        [
            ['security.validation' => true],
            ['validation' => ['database_connection' => 'primary']],
            'data.database',
        ],
    ] as [$features, $config, $missing]) {
        expect(fn() => FoundationBuildContext::fromConfig(new ConfigRepository([
            ...$config,
            'modules' => ['features' => $features],
        ]), RuntimeMode::Worker))->toThrow(LogicException::class, $missing);
    }
});

it('resolves conditional dependencies without expanding unrelated feature groups', function (): void {
    $context = FoundationBuildContext::fromConfig(new ConfigRepository([
        'messaging' => ['durable' => ['enabled' => true]],
        'modules' => ['features' => ['execution.messaging' => true, 'data.database' => true]],
    ]), RuntimeMode::Worker);

    expect($context->hasFeature('execution.messaging'))->toBeTrue()
        ->and($context->hasFeature('data.database'))->toBeTrue()
        ->and($context->hasFeature('execution.communication'))->toBeFalse();
});

it('uses the same selected-feature constraints in native config readiness and build compilation', function (): void {
    $config = new ConfigRepository([
        'app' => ['capabilities' => ['auth', 'cache', 'database', 'messaging']],
        'modules' => ['features' => ['data.database' => true]],
    ]);
    $context = FoundationBuildContext::fromConfig($config, RuntimeMode::Worker);
    $configured = new ConfiguredCapabilities($config);

    foreach (['auth', 'cache', 'database', 'messaging'] as $capability) {
        expect($configured->enabled($capability))->toBe($context->permitsCapability($capability));
    }
    expect($configured->explicit('database'))->toBeTrue()
        ->and($configured->explicit('messaging'))->toBeTrue()
        ->and($configured->enabled('database'))->toBeTrue()
        ->and($configured->enabled('messaging'))->toBeFalse();
});

it('requires crypto only for OTP MFA, never for standalone passkeys or simple MFA', function (): void {
    $otp = [
        'auth' => ['drivers' => ['mfa' => 'otp']],
        'modules' => ['features' => ['security.mfa' => true]],
    ];
    expect(fn() => FoundationBuildContext::fromConfig(
        new ConfigRepository($otp),
        RuntimeMode::Cli,
    ))->toThrow(LogicException::class, 'security.crypto');

    $otp['modules']['features']['security.crypto'] = true;
    $context = FoundationBuildContext::fromConfig(new ConfigRepository($otp), RuntimeMode::Cli);
    expect($context->hasFeature('security.mfa'))->toBeTrue()
        ->and($context->hasFeature('security.crypto'))->toBeTrue()
        ->and($context->hasFeature('security.passkey'))->toBeFalse();

    $simple = $otp;
    $simple['auth']['drivers']['mfa'] = 'simple';
    $simple['modules']['features'] = ['security.mfa' => true];
    expect(FoundationBuildContext::fromConfig(
        new ConfigRepository($simple),
        RuntimeMode::Cli,
    )->hasFeature('security.crypto'))->toBeFalse();

    $passkey = [
        'modules' => ['features' => ['security.passkey' => true]],
        'auth' => ['drivers' => ['passkey' => 'webauthn']],
    ];
    expect(FoundationBuildContext::fromConfig(
        new ConfigRepository($passkey),
        RuntimeMode::Cli,
    )->hasFeature('security.mfa'))->toBeFalse();
});

it('normalizes mixed capability entries in original order without losing explicit overrides', function (): void {
    $config = new ConfigRepository([
        'app' => ['capabilities' => ['database', 'database' => false, 'cache' => false, 'cache', '', null, 'auth' => true]],
    ]);
    $context = FoundationBuildContext::fromConfig($config, RuntimeMode::Cli);
    $configured = new ConfiguredCapabilities($config);
    expect($context->capabilities)->toBe(['auth' => true, 'cache' => true, 'database' => false])
        ->and($configured->enabled('database'))->toBeFalse()
        ->and($configured->enabled('cache'))->toBeTrue();
});

it('uses identical dependency condition semantics in configuration policy and pure lifecycle planning', function (mixed $connection, bool $required): void {
    $values = ['validation' => ['database_connection' => $connection]];
    $config = new ConfigRepository([...$values, 'modules' => ['features' => ['security.validation' => true]]]);
    $resolved = new \Infocyph\Foundation\Module\ModuleFeatureResolver()->resolve(['security.validation'], [
        'root_known' => true, 'root_requirements' => [], 'installed' => [], 'enabled' => [],
        'extensions' => [], 'config' => $values,
    ]);
    expect(in_array('data.database', $resolved['states']['security.validation']['dependencies'], true))->toBe($required);
    if ($required) {
        expect(fn() => ModuleFeatureCapabilityPolicy::fromConfig($config))->toThrow(LogicException::class, 'data.database');
    } else {
        expect(ModuleFeatureCapabilityPolicy::fromConfig($config))->toBe(['security.validation' => true]);
    }
})->with([[null, false], [false, false], ['', false], ['  ', false], [[], false], ['primary', true]]);
