<?php

declare(strict_types=1);

use Infocyph\Foundation\Module\ModuleArchitectureCatalog;
use Infocyph\Foundation\Module\ModuleFeaturePlanner;
use Infocyph\Foundation\Module\ModuleFeatureResolver;

/**
 * @return array{
 *   root_known:bool,
 *   root_requirements:array<string,string>,
 *   installed:array<string,string>,
 *   enabled:list<string>,
 *   selected_features:list<string>,
 *   config:array<string,mixed>,
 *   extensions:list<string>,
 *   published_configs:list<string>
 * }
 */
function f4FeatureFixture(): array
{
    return [
        'root_known' => true,
        'root_requirements' => [],
        'installed' => [],
        'enabled' => [],
        'selected_features' => [],
        'config' => [],
        'extensions' => ['pdo', 'fileinfo', 'hash', 'mbstring', 'ctype'],
        'published_configs' => [],
    ];
}

it('normalizes all eight features into canonical deterministic group order', function (): void {
    $resolver = new ModuleFeatureResolver();
    $catalog = new ModuleArchitectureCatalog();
    $all = [];
    foreach ($catalog->all() as $module => $definition) {
        foreach (array_keys($definition['features']) as $feature) {
            $all[] = $module . '.' . $feature;
        }
    }

    expect($resolver->normalize(array_reverse([...$all, 'security.mfa'])))->toBe($all)
        ->and(fn() => $resolver->normalize(['runtime']))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $resolver->normalize(['core.cache']))->toThrow(InvalidArgumentException::class);
});

it('creates a versioned pure installation plan without activating siblings or core', function (): void {
    $planner = new ModuleFeaturePlanner();
    $context = f4FeatureFixture();
    $snapshot = serialize($context);
    $plan = $planner->plan('install', ['security.passkey'], $context);

    expect($plan['schema_version'])->toBe(2)
        ->and($plan['requested'])->toBe(['security.passkey'])
        ->and($plan['required'])->toBe(['security.passkey'])
        ->and($plan['effects']['require'])->toBe(['infocyph/otp' => '^7.1', 'web-auth/webauthn-lib' => '^5.3.18'])
        ->and($plan['effects']['activate'])->toBe([])
        ->and($plan['applicable'])->toBeTrue()
        ->and(serialize($context))->toBe($snapshot)
        ->and($planner->plan('install', ['security.passkey'], $context))->toBe($plan);
});

it('preserves transitive package ownership and refuses unknown root ownership', function (): void {
    $planner = new ModuleFeaturePlanner();
    $context = f4FeatureFixture();
    $context['installed']['infocyph/pathwise'] = '4.3';

    $plan = $planner->plan('install', ['data.filesystem'], $context);
    expect($plan['states']['data.filesystem']['packages']['infocyph/pathwise']['transitive'])->toBeTrue()
        ->and($plan['effects']['require'])->toBe(['infocyph/pathwise' => '^4.3'])
        ->and($plan['warnings'])->not->toBeEmpty();

    $context['root_known'] = false;
    $unknown = $planner->plan('install', ['data.filesystem'], $context);
    expect($unknown['applicable'])->toBeFalse()
        ->and(implode(' ', $unknown['blockers']))->toContain('Root Composer ownership is unknown');
});

it('rejects incompatible root constraints and installed specialist versions', function (): void {
    $planner = new ModuleFeaturePlanner();
    $context = f4FeatureFixture();
    $context['root_requirements']['infocyph/dblayer'] = '^5.0';
    $context['installed']['infocyph/dblayer'] = '5.1.0';

    $plan = $planner->plan('install', ['data.database'], $context);
    expect($plan['applicable'])->toBeFalse()
        ->and(count($plan['blockers']))->toBeGreaterThanOrEqual(2);

    $context['root_requirements']['infocyph/dblayer'] = '^6.41.1';
    $context['installed']['infocyph/dblayer'] = '6.41.1';
    expect($planner->plan('install', ['data.database'], $context)['applicable'])->toBeTrue();
});

it('evaluates real conditional cross-module dependencies without enabling sibling features', function (): void {
    $planner = new ModuleFeaturePlanner();
    $ctx = f4FeatureFixture();
    $ctx['config'] = ['messaging' => ['durable' => ['enabled' => true]]];

    $plan = $planner->plan('install', ['execution.messaging'], $ctx);
    expect($plan['required'])->toBe(['data.database', 'execution.messaging'])
        ->and($plan['effects']['require'])->toBe([
            'infocyph/dblayer' => '^6.41.1',
            'infocyph/omnibus' => '^4.1',
        ])
        ->and($plan['effects']['activate'])->toBe([]);

    $ctx['config']['messaging']['durable']['enabled'] = false;
    expect($planner->plan('install', ['execution.messaging'], $ctx)['required'])->toBe(['execution.messaging']);
});

it('requires native packages and platform before enabling an explicitly allowed feature', function (): void {
    $planner = new ModuleFeaturePlanner();
    $ctx = f4FeatureFixture();
    $ctx['allowlist'] = [];
    $denied = $planner->plan('enable', ['data.database'], $ctx);
    expect($denied['applicable'])->toBeFalse()
        ->and(implode(' ', $denied['blockers']))->toContain('Production capability policy');

    $ctx['allowlist'] = ['data.database'];
    $ctx['installed']['infocyph/dblayer'] = '6.41.1';
    $ctx['root_requirements']['infocyph/dblayer'] = '^6.41.1';
    expect($planner->plan('enable', ['data.database'], $ctx)['applicable'])->toBeTrue();

    $ctx['extensions'] = [];
    expect($planner->plan('enable', ['data.database'], $ctx)['applicable'])->toBeFalse();
});

it('checks enabled dependents and shared OTP ownership before removal', function (): void {
    $planner = new ModuleFeaturePlanner();
    $ctx = f4FeatureFixture();
    $ctx['root_requirements']['infocyph/otp'] = '^7.1';
    $ctx['installed']['infocyph/otp'] = '7.1';
    $ctx['enabled'] = ['security.passkey'];

    $plan = $planner->plan('remove', ['security.mfa'], $ctx);
    expect($plan['effects']['remove'])->toBe([])
        ->and($plan['applicable'])->toBeTrue();

    $ctx['enabled'] = ['security.mfa'];
    expect($planner->plan('remove', ['security.mfa'], $ctx)['applicable'])->toBeFalse();
});

it('preserves root content and emits stable repeatable effects for repair', function (): void {
    $planner = new ModuleFeaturePlanner();
    $ctx = f4FeatureFixture();
    $plan = $planner->plan('repair', ['execution.messaging'], $ctx);

    expect($plan['effects']['publish'])->toBe(['messaging.php'])
        ->and($plan['effects']['schemas'])->toBe(['messaging'])
        ->and($plan['effects']['require'])->toBe(['infocyph/omnibus' => '^4.1'])
        ->and($plan['effects']['remove'])->toBe([])
        ->and($plan['effects']['activate'])->toBe([]);
});

it('plans each of the eight independent features without pulling unrelated sibling packages', function (): void {
    $catalog = new ModuleArchitectureCatalog();
    $planner = new ModuleFeaturePlanner();
    $context = f4FeatureFixture();

    foreach ($catalog->all() as $module => $definition) {
        foreach ($definition['features'] as $feature => $metadata) {
            $id = $module . '.' . $feature;
            $plan = $planner->plan('install', [$id], $context);
            expect($plan['requested'])->toBe([$id])
                ->and($plan['effects']['activate'])->toBe([])
                ->and($plan['applicable'])->toBeTrue()
                ->and(array_keys($plan['effects']['require']))->toBe(array_keys($metadata['packages']));
        }
    }
});

it('preserves disabled but explicitly selected feature ownership when removing shared packages', function (): void {
    $planner = new ModuleFeaturePlanner();
    $context = f4FeatureFixture();
    $context['root_requirements']['infocyph/otp'] = '^7.1';
    $context['installed']['infocyph/otp'] = '7.1';
    $context['selected_features'] = ['security.passkey'];

    expect($planner->plan('remove', ['security.mfa'], $context)['effects']['remove'])->toBe([]);
});

it('fails closed on unknown installed versions and unavailable required extensions', function (): void {
    $planner = new ModuleFeaturePlanner();
    $context = f4FeatureFixture();
    $context['installed']['infocyph/dblayer'] = 'unstable-opaque';
    expect($planner->plan('install', ['data.database'], $context)['applicable'])->toBeFalse();

    $context['installed'] = [];
    $context['extensions'] = [];
    expect($planner->plan('install', ['data.database'], $context)['applicable'])->toBeFalse();
});

it('denies malformed operations and feature-less module installs', function (): void {
    $planner = new ModuleFeaturePlanner();
    $ctx = f4FeatureFixture();

    expect(fn() => $planner->plan('install', [], $ctx))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $planner->plan('deploy', ['data.database'], $ctx))->toThrow(InvalidArgumentException::class);
});

it('validates conditional prerequisite extensions and includes prerequisite config', function (): void {
    $planner = new ModuleFeaturePlanner();
    $context = f4FeatureFixture();
    $context['config'] = ['messaging' => ['durable' => ['enabled' => true]]];
    $context['extensions'] = array_values(array_diff($context['extensions'], ['pdo']));

    $plan = $planner->plan('install', ['execution.messaging'], $context);
    expect($plan['required'])->toBe(['data.database', 'execution.messaging'])
        ->and($plan['effects']['publish'])->toBe(['database.php', 'messaging.php'])
        ->and($plan['applicable'])->toBeFalse()
        ->and(implode(' ', $plan['blockers']))->toContain('Extension pdo is required for data.database.');
});

it('checks conditional prerequisite readiness when enabling durable messaging', function (): void {
    $planner = new ModuleFeaturePlanner();
    $context = f4FeatureFixture();
    $context['config'] = ['messaging' => ['durable' => ['enabled' => true]]];
    $context['enabled'] = ['data.database'];
    $context['root_requirements']['infocyph/omnibus'] = '^4.1';
    $context['installed']['infocyph/omnibus'] = '4.1';

    $missing = $planner->plan('enable', ['execution.messaging'], $context);
    expect($missing['applicable'])->toBeFalse()
        ->and(implode(' ', $missing['blockers']))->toContain('infocyph/dblayer');

    $context['root_requirements']['infocyph/dblayer'] = '^6.41.1';
    $context['installed']['infocyph/dblayer'] = '6.41.1';
    expect($planner->plan('enable', ['execution.messaging'], $context)['applicable'])->toBeTrue();
});

it('allows safe disable and remove when a feature has an incompatible package', function (): void {
    $planner = new ModuleFeaturePlanner();
    $context = f4FeatureFixture();
    $context['root_requirements']['infocyph/dblayer'] = '^5.0';
    $context['installed']['infocyph/dblayer'] = '5.1.0';
    $context['enabled'] = ['data.database'];

    $disable = $planner->plan('disable', ['data.database'], $context);
    expect($disable['applicable'])->toBeTrue()
        ->and($disable['effects']['activate'])->toBe(['data.database' => false]);

    $context['enabled'] = [];
    $remove = $planner->plan('remove', ['data.database'], $context);
    expect($remove['applicable'])->toBeTrue()
        ->and($remove['effects']['remove'])->toBe(['infocyph/dblayer']);
});

it('removes jointly selected shared packages only once', function (): void {
    $planner = new ModuleFeaturePlanner();
    $context = f4FeatureFixture();
    $context['selected_features'] = ['security.mfa', 'security.passkey'];
    $context['root_requirements'] = [
        'infocyph/otp' => '^7.1',
        'web-auth/webauthn-lib' => '^5.3.18',
    ];
    $context['installed'] = [
        'infocyph/otp' => '7.1',
        'web-auth/webauthn-lib' => '5.3.18',
    ];

    $plan = $planner->plan('remove', ['security.passkey', 'security.mfa'], $context);
    expect($plan['applicable'])->toBeTrue()
        ->and($plan['effects']['remove'])->toBe(['infocyph/otp', 'web-auth/webauthn-lib']);
});

it('plans Epicrypt as a conditional OTP MFA prerequisite without coupling passkeys', function (): void {
    $planner = new ModuleFeaturePlanner();
    $context = f4FeatureFixture();
    $context['config'] = ['auth' => ['drivers' => ['mfa' => 'otp']]];

    $otp = $planner->plan('install', ['security.mfa'], $context);
    expect($otp['required'])->toBe(['security.crypto', 'security.mfa'])
        ->and($otp['effects']['require'])->toBe([
            'infocyph/epicrypt' => '^3.4',
            'infocyph/otp' => '^7.1',
        ])
        ->and($otp['effects']['activate'])->toBe([])
        ->and($otp['applicable'])->toBeTrue();

    $passkey = $planner->plan('install', ['security.passkey'], $context);
    expect($passkey['required'])->toBe(['security.passkey'])
        ->and($passkey['effects']['require'])->not->toHaveKey('infocyph/epicrypt');

    $context['config']['auth']['drivers']['mfa'] = 'simple';
    $simple = $planner->plan('install', ['security.mfa'], $context);
    expect($simple['required'])->toBe(['security.mfa'])
        ->and($simple['effects']['require'])->toBe(['infocyph/otp' => '^7.1']);
});

it('rejects OTP MFA enable until its selected Epicrypt prerequisite is active', function (): void {
    $planner = new ModuleFeaturePlanner();
    $context = f4FeatureFixture();
    $context['config'] = ['auth' => ['drivers' => ['mfa' => 'otp']]];
    $context['root_requirements'] = [
        'infocyph/otp' => '^7.1',
        'infocyph/epicrypt' => '^3.4',
    ];
    $context['installed'] = ['infocyph/otp' => '7.1', 'infocyph/epicrypt' => '3.4.0'];
    $withoutCrypto = $planner->plan('enable', ['security.mfa'], $context);
    expect($withoutCrypto['applicable'])->toBeFalse()
        ->and(implode(' ', $withoutCrypto['blockers']))->toContain('Enable required feature security.crypto');

    $context['enabled'] = ['security.crypto'];
    expect($planner->plan('enable', ['security.mfa'], $context)['applicable'])->toBeTrue();
});


it('rejects specialist versions predating the required native lifecycle contracts', function (string $feature, string $package, string $version): void {
    $context = f4FeatureFixture();
    $context['installed'][$package] = $version;
    $context['root_requirements'][$package] = '*';

    expect(new ModuleFeaturePlanner()->plan('install', [$feature], $context)['applicable'])->toBeFalse();
})->with([
    'old DBLayer' => ['data.database', 'infocyph/dblayer', '6.1.1'],
    'old Omnibus' => ['execution.messaging', 'infocyph/omnibus', '3.0.1'],
]);

it('validates bulk activation against the entire intended final topology', function (): void {
    $planner = new ModuleFeaturePlanner();
    $context = f4FeatureFixture();
    $context['config'] = ['auth' => ['drivers' => ['mfa' => 'otp']], 'messaging' => ['durable' => ['enabled' => true]]];
    $context['root_requirements'] = [
        'infocyph/dblayer' => '^6.41.1',
        'infocyph/epicrypt' => '^3.4',
        'infocyph/otp' => '^7.1',
        'infocyph/omnibus' => '^4.1',
    ];
    $context['installed'] = ['infocyph/dblayer' => '6.41.1', 'infocyph/epicrypt' => '3.4', 'infocyph/otp' => '7.1', 'infocyph/omnibus' => '4.1'];
    $selected = ['data.database', 'security.crypto', 'security.mfa', 'execution.messaging'];
    expect($planner->plan('enable', ['execution.messaging', 'security.mfa'], $context)['applicable'])->toBeFalse();
    $enable = $planner->plan('enable', array_reverse($selected), $context);
    expect($enable['applicable'])->toBeTrue()
        ->and($enable['effects']['activate'])->toBe(array_fill_keys($selected, true))
        ->and($context['enabled'])->toBe([]);
    $context['enabled'] = $selected;
    expect($planner->plan('disable', ['data.database'], $context)['applicable'])->toBeFalse()
        ->and($planner->plan('disable', ['security.crypto'], $context)['applicable'])->toBeFalse()
        ->and($planner->plan('remove', $selected, $context)['applicable'])->toBeFalse();
    $disable = $planner->plan('disable', $selected, $context);
    expect($disable['applicable'])->toBeTrue()
        ->and($disable['effects']['activate'])->toBe(array_fill_keys($selected, false));
    $context['enabled'] = [];
    $context['selected_features'] = $selected;
    expect($planner->plan('remove', $selected, $context)['applicable'])->toBeTrue()
        ->and($planner->plan('remove', $selected, $context)['effects']['remove'])->toHaveCount(4);
});

it('reconciles declared but uninstalled packages without changing the root constraint', function (): void {
    $planner = new ModuleFeaturePlanner();
    $context = f4FeatureFixture();
    $context['root_requirements'] = ['infocyph/dblayer' => '^6.41.1'];
    $plan = $planner->plan('repair', ['data.database'], $context);
    expect($plan['applicable'])->toBeTrue()
        ->and($plan['effects']['require'])->toBe(['infocyph/dblayer' => '^6.41.1']);
    $context['installed'] = ['infocyph/dblayer' => '6.41.1'];
    expect($planner->plan('repair', ['data.database'], $context)['effects']['require'])->toBe([]);
});

it('plans all eight optional features with one deduplicated shared dependency set', function (): void {
    $features = new \Infocyph\Foundation\Module\ModuleFeatureCommandCatalog()->selection('all');
    $plan = new ModuleFeaturePlanner()->plan('install', $features, f4FeatureFixture());
    expect($plan['applicable'])->toBeTrue()
        ->and($plan['requested'])->toBe($features)
        ->and($plan['effects']['require'])->toHaveCount(8)
        ->and($plan['effects']['require']['infocyph/otp'])->toBe('^7.1')
        ->and($plan['effects']['activate'])->toBe([]);
});

it('blocks removal plans when selected feature ownership is missing', function (): void {
    $context = f4FeatureFixture();
    $context['root_requirements']['infocyph/otp'] = '^7.1';
    $context['installed']['infocyph/otp'] = '7.1';
    unset($context['selected_features']);
    $plan = new ModuleFeaturePlanner()->plan('remove', ['security.mfa'], $context);
    expect($plan['applicable'])->toBeFalse()
        ->and($plan['effects']['remove'])->toBe([])
        ->and($plan['blockers'])->toContain('Selected feature ownership is unknown; cannot safely remove packages.');
});

it('retains disabled conditional owners during a mixed bulk removal', function (): void {
    $context = f4FeatureFixture();
    $context['config'] = ['messaging' => ['durable' => ['enabled' => true]], 'auth' => ['drivers' => ['mfa' => 'otp']]];
    $context['selected_features'] = ['execution.messaging', 'security.mfa'];
    $context['root_requirements'] = ['infocyph/dblayer' => '^6.41.1', 'infocyph/epicrypt' => '^3.4', 'infocyph/pathwise' => '^4.3'];
    $context['installed'] = ['infocyph/dblayer' => '6.41.1', 'infocyph/epicrypt' => '3.4', 'infocyph/pathwise' => '4.3'];
    $planner = new ModuleFeaturePlanner();
    $requested = ['security.crypto', 'data.filesystem', 'data.database', 'data.database'];
    $plan = $planner->plan('remove', $requested, $context);
    expect($plan['applicable'])->toBeTrue()
        ->and($plan['effects']['remove'])->toBe(['infocyph/pathwise'])
        ->and($planner->plan('remove', array_reverse($requested), $context))->toBe($plan);
});

it('requires direct Composer ownership before activating a transitively installed optional feature', function (): void {
    $planner = new ModuleFeaturePlanner();
    $context = f4FeatureFixture();
    $context['installed']['infocyph/pathwise'] = '4.3';
    $blocked = $planner->plan('enable', ['data.filesystem'], $context);
    expect($blocked['applicable'])->toBeFalse()
        ->and($blocked['blockers'])->toContain('Install required package infocyph/pathwise before enabling data.filesystem.')
        ->and($planner->plan('install', ['data.filesystem'], $context)['effects']['require'])->toBe(['infocyph/pathwise' => '^4.3']);
    $context['root_requirements']['infocyph/pathwise'] = '^4.3';
    expect($planner->plan('enable', ['data.filesystem'], $context)['applicable'])->toBeTrue();
});
