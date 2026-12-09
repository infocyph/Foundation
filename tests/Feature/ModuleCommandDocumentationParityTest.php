<?php

declare(strict_types=1);

use Infocyph\Foundation\Command\CommandCatalog;
use Infocyph\Foundation\Module\ModuleFeatureCommandCatalog;

it('keeps all documented Foundation 4 module commands in the executable command catalog', function (): void {
    $document = file_get_contents(dirname(__DIR__, 2) . '/docs/modules.rst');
    if ($document === false) {
        throw new \RuntimeException('Unable to load Foundation module command documentation.');
    }

    preg_match_all('/^[ \t]*php infbyte (module:[a-z:]+)(?:\s|$)/m', $document, $matches);
    $examples = array_values(array_unique($matches[1]));
    sort($examples);
    expect($examples)->not->toBeEmpty();

    $catalog = new CommandCatalog();
    foreach ($examples as $name) {
        expect($catalog->find($name))->not->toBeNull();
    }
    expect($examples)->toContain(
        'module:list',
        'module:show',
        'module:doctor',
        'module:plan',
        'module:install',
        'module:remove',
        'module:enable',
        'module:disable',
        'module:repair',
        'module:config:publish',
        'module:schema:status',
        'module:schema:install',
        'module:schema:sync',
    );
});

it('keeps documented feature inventory and v2 CLI catalog in sync', function (): void {
    $document = file_get_contents(dirname(__DIR__, 2) . '/docs/modules.rst');
    expect($document)->toBeString()
        ->and($document)->toContain('schema_version: 2');

    $inventory = new ModuleFeatureCommandCatalog()->inventory();
    expect(array_column($inventory['modules'], 'name'))->toBe(['data', 'security', 'execution']);

    $features = array_merge(...array_column($inventory['modules'], 'features'));
    expect($features)->toHaveCount(8);
    foreach ($features as $feature) {
        expect($document)->toContain('``' . $feature . '``');
    }

    expect($document)->toContain('never force-overwrites')
        ->and($document)->toContain('no unsafe compensation')
        ->and($document)->toContain('never deletes application data');
});

it('keeps the Foundation 4 migration commands compatible with the final v2 catalog', function (): void {
    $guide = file_get_contents(dirname(__DIR__, 2) . '/docs/foundation-4-migration.rst');
    if ($guide === false) {
        throw new \RuntimeException('Unable to read Foundation migration documentation.');
    }
    expect($guide)->toContain('schema_version: 2')
        ->and($guide)->toContain('data.database')
        ->and($guide)->toContain('security.mfa')
        ->and($guide)->toContain('execution.messaging');

    preg_match_all('/^[ \t]*php infbyte (module:[a-z:]+)(?:\s|$)/m', $guide, $matches);
    $catalog = new CommandCatalog();
    foreach (array_unique($matches[1]) as $name) {
        expect($catalog->find($name))->not->toBeNull();
    }

    // Old names may appear in historical prose, but never as runnable v2 examples.
    expect($guide)->not->toMatch('/^[ \t]*php infbyte module:(?:show|doctor|plan|install) (?:database|messaging|auth)(?:\s|$)/m');
});

it('keeps release notes explicit about v2 features and discontinued throughput qualification', function (): void {
    $notes = file_get_contents(dirname(__DIR__, 2) . '/docs/foundation-4.0-release-notes.rst');
    $inventory = new ModuleFeatureCommandCatalog()->inventory();
    if ($notes === false) {
        throw new \RuntimeException('Unable to read Foundation release notes.');
    }

    expect($notes)->toContain('schema_version: 2')
        ->and($notes)->toContain('Release qualification')
        ->and($notes)->toContain('2% median successful-RPM')
        ->and($notes)->toContain('**both comparison jobs failed**')
        ->and($notes)->toContain('**explicit release-scope decision, not a repaired or passing');

    foreach (array_merge(...array_column($inventory['modules'], 'features')) as $feature) {
        expect($notes)->toContain($feature);
    }
});

it('keeps Composer publication metadata and optional package roles consistent with the module catalog', function (): void {
    $manifest = json_decode(
        (string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
    if (!is_array($manifest)) {
        throw new \UnexpectedValueException('Composer manifest must be a JSON object.');
    }
    $core = [
        'php' => '^8.4',
        'ext-filter' => '*',
        'composer-runtime-api' => '^2.0',
        'infocyph/arraykit' => '^5.4.0',
        'infocyph/cachelayer' => '^4.2',
        'infocyph/intermix' => '^11.3',
        'infocyph/runwire' => '^4.1.1',
        'infocyph/uid' => '^6.0.2',
        'infocyph/webrick' => '^6.2',
        'psr/cache' => '^3.0',
        'psr/clock' => '^1.0',
        'psr/container' => '^2.0',
        'psr/event-dispatcher' => '^1.0',
        'psr/log' => '^3.0.2',
        'psr/simple-cache' => '^3.0',
    ];

    if (!is_array($manifest['autoload'] ?? null)
        || !is_array($manifest['autoload']['psr-4'] ?? null)
        || !is_array($manifest['require'] ?? null)
        || !is_array($manifest['require-dev'] ?? null)
        || !is_array($manifest['suggest'] ?? null)) {
        throw new \UnexpectedValueException('Foundation Composer manifest must have structured package metadata.');
    }
    expect($manifest['name'])->toBe('infocyph/foundation')
        ->and($manifest['type'])->toBe('library')
        ->and($manifest['license'])->toBe('MIT')
        ->and($manifest['require'])->toBe($core)
        ->and($manifest['autoload']['psr-4']['Infocyph\\Foundation\\'])->toBe('src/')
        ->and($manifest['bin'])->toContain('bin/infbyte')
        ->and($manifest)->not->toHaveKey('version');

    foreach (new \Infocyph\Foundation\Module\ModuleArchitectureCatalog()->all() as $module) {
        foreach ($module['features'] as $feature) {
            foreach ($feature['packages'] as $name => $constraint) {
                expect($manifest['require'])->not->toHaveKey($name)
                    ->and($manifest['require-dev'][$name] ?? null)->toBe($constraint)
                    ->and($manifest['suggest'])->toHaveKey($name);
            }
        }
    }

    expect($manifest['require-dev']['opis/closure'])->toBe('^4.5')
        ->and($manifest['require'])->not->toHaveKey('opis/closure')
        ->and($manifest['require-dev'])->toHaveKey('infocyph/phpforge');
});

it('retains explicit publication blockers in the release notes and module API documentation', function (): void {
    $notes = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/foundation-4.0-release-notes.rst');
    $modules = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/modules.rst');

    expect($notes)->toContain('Package metadata')
        ->and($notes)->toContain('psr/log')
        ->and($notes)->toContain('web-auth/webauthn-lib')
        ->and($notes)->toContain('opis/closure')
        ->and($notes)->toContain('final published source SHA')
        ->and($notes)->toContain('2.5% coefficient-of-variation')
        ->and($notes)->toContain('2% median successful-RPM')
        ->and($notes)->toContain('Release qualification')
        ->and($notes)->toContain('**did not pass**')
        ->and($modules)->toContain('release QA workflow')
        ->and($modules)->toContain('Sustained performance certification was discontinued without a passing verdict');
});
