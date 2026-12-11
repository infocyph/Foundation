<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Command\System;

use Infocyph\Foundation\Application\Application;
use Infocyph\Foundation\Command\ExitCode;
use Infocyph\Foundation\Module\ModuleCatalog;
use Infocyph\Foundation\Module\ModuleFeatureCommandCatalog;
use Infocyph\Foundation\Module\ModuleFeatureCommandSnapshot;
use Infocyph\Foundation\Module\ModuleFeatureConfigPublisher;
use Infocyph\Foundation\Module\ModuleFeatureLifecycleExecutor;
use Infocyph\Foundation\Module\ModuleFeaturePlanner;
use Infocyph\Foundation\Module\ModuleFeatureResolver;
use Infocyph\Foundation\Module\ModuleFeatureSchemaExecutor;
use Infocyph\Foundation\Module\ModuleSchemaManager;
use Infocyph\Foundation\Release\FoundationReleaseBootstrap;
use Infocyph\Foundation\Release\FoundationReleaseCompiler;

/**
 * Foundation 4 public module command boundary: three modules and eight optional
 * qualified features. Core and PHPForge are not installable modules.
 *
 * All operations use the same fresh CLI Composer/feature snapshot and B2/B3
 * pure planner + safe lifecycle. No legacy-module fallback or aliases.
 *
 * @phpstan-import-type Context from \Infocyph\Foundation\Module\ModuleFeatureResolver
 * @phpstan-import-type Outcome from ModuleFeatureLifecycleExecutor
 */
final class ModuleSystemCommand extends SystemCommand
{
    public function __construct(
        private readonly Application $application,
    ) {}

    #[\Override]
    protected function handle(): int
    {
        return match ($this->canonicalName()) {
            'module:list' => $this->listing(),
            'module:show', 'module:doctor' => $this->inspect(),
            'module:plan' => $this->plan(),
            'module:install', 'module:remove', 'module:enable',
            'module:disable', 'module:repair' => $this->mutateFeature(),
            'module:config:publish' => $this->publishConfig(),
            'module:schema:status', 'module:schema:install',
            'module:schema:sync' => $this->schemas(),
            default => throw new \LogicException('Unknown Foundation 4 module command.'),
        };
    }

    private function catalog(): ModuleFeatureCommandCatalog
    {
        return new ModuleFeatureCommandCatalog();
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     */
    private function inspect(): int
    {
        $selected = $this->selection();
        $groups = array_unique(array_map(static fn(string $id): string => explode('.', $id, 2)[0], $selected));
        $state = new ModuleFeatureResolver()->resolve($selected, $this->snapshot());
        $payload = [
            'schema_version' => 2,
            'module' => count($groups) === 1 ? reset($groups) : null,
            'requested' => implode(' ', $this->arguments()),
            'selectors' => $this->arguments(),
            'features' => $selected,
            'states' => $state['states'],
            'blockers' => $state['blockers'],
            'root_known' => $state['root_known'],
        ];

        if ($this->io()->machineReadable()) {
            return $this->emit($payload);
        }

        $this->io()->table(
            ['Feature', 'Enabled', 'Allowed', 'Missing extensions'],
            array_map(
                static fn(string $id, array $row): array => [
                    $id,
                    $row['enabled'],
                    $row['allowed'],
                    implode(', ', $row['missing_extensions']),
                ],
                array_keys($state['states']),
                array_values($state['states']),
            ),
        );
        foreach ($state['blockers'] as $blocker) {
            $this->io()->warning($blocker);
        }

        return ExitCode::SUCCESS;
    }

    /**
     * @phpstan-param Context $context
     * @phpstan-param Outcome $result
     * @phpstan-return Outcome
     */
    private function invalidateChangedRelease(ModuleFeatureCommandSnapshot $snapshot, array $context, array $result): array
    {
        if ($result['status'] === 'planned') {
            return $result;
        }

        try {
            $snapshot->assertCurrent($context);

            return $result;
        } catch (\Throwable) {
            // Changed or unreadable project state cannot certify a compiled release.
            try {
                $this->invalidateRelease();
                $result['phases'][] = ['name' => 'release', 'status' => 'complete', 'detail' => 'Changed project state invalidated compiled release.'];
            } catch (\Throwable $failure) {
                $result['phases'][] = ['name' => 'release', 'status' => 'failed', 'detail' => $failure->getMessage()];
                $result['status'] = 'partial';
                $result['recovery'] = trim(($result['recovery'] ?? '') . ' Clear stale release artifacts before compiling or deploying again.');
            }
        }

        return $result;
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ServiceResolutionException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function invalidateRelease(): void
    {
        $config = $this->application->config()->all();
        $app = is_array($config['app'] ?? null) ? $config['app'] : [];
        $app['base_path'] = $this->application->basePath();
        $config['app'] = $app;
        new FoundationReleaseCompiler()->clear(FoundationReleaseBootstrap::resolveReleaseRoot($config));
    }

    private function listing(): int
    {
        $inventory = $this->catalog()->inventory();
        if ($this->io()->machineReadable()) {
            return $this->emit($inventory);
        }

        $this->io()->table(
            ['Module', 'Feature IDs', 'Purpose'],
            array_map(
                static fn(array $group): array => [
                    $group['name'],
                    implode(', ', $group['features']),
                    $group['description'],
                ],
                $inventory['modules'],
            ),
        );

        return ExitCode::SUCCESS;
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    private function mutateFeature(): int
    {
        $operation = substr($this->canonicalName(), strlen('module:'));
        $features = $this->selection();
        $snapshot = new ModuleFeatureCommandSnapshot($this->application);
        $context = $snapshot->capture();
        $result = new ModuleFeatureLifecycleExecutor($this->application)->apply(
            $operation,
            $features,
            $context,
            in_array($operation, ['install', 'repair'], true) ? $snapshot->capture(...) : null,
            in_array($operation, ['install', 'remove'], true) && $this->flag('dry-run'),
            $this->option('connection'),
            $operation === 'install' && $this->flag('enable'),
        );

        $result = $this->invalidateChangedRelease($snapshot, $context, $result);

        if ($this->io()->machineReadable()) {
            $this->io()->json(['schema_version' => 2, ...$result]);
        } else {
            $this->io()->note(sprintf('Feature %s: %s.', $operation, $result['status']));
            if ($result['recovery'] !== null) {
                $this->io()->warning($result['recovery']);
            }
        }

        return in_array($result['status'], ['complete', 'planned'], true)
            ? ExitCode::SUCCESS
            : ExitCode::FAILURE;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     */
    private function plan(): int
    {
        $plan = new ModuleFeaturePlanner()->plan('install', $this->selection(), $this->snapshot());
        if ($this->io()->machineReadable()) {
            $this->io()->json($plan);
        } else {
            $this->io()->table(
                ['Requested feature(s)', 'Required feature(s)', 'Packages to require', 'Applicable'],
                [[
                    implode(', ', $plan['requested']),
                    implode(', ', $plan['required']),
                    implode(', ', array_keys($plan['effects']['require'])),
                    $plan['applicable'],
                ]],
            );
            foreach ($plan['blockers'] as $blocker) {
                $this->io()->warning($blocker);
            }
        }

        return $plan['applicable'] ? ExitCode::SUCCESS : ExitCode::FAILURE;
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    private function publishConfig(): int
    {
        $result = new ModuleFeatureConfigPublisher($this->application)->publish(
            $this->selection(),
            $this->snapshot(),
        );
        if ($result['published'] !== []) {
            $this->invalidateRelease();
        }

        return $this->emit(
            ['schema_version' => 2, ...$result],
            sprintf('%d feature-owned configuration files published.', count($result['published'])),
        );
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function schemas(): int
    {
        $name = $this->canonicalName();
        if ($name !== 'module:schema:sync' && !str_contains($this->argument(0) ?? '', '.') && $this->values('feature') === []) {
            throw new \InvalidArgumentException('Schema operations require an explicit qualified feature or group filter.');
        }
        $snapshot = $this->snapshot();
        $features = $name === 'module:schema:sync'
            ? $snapshot['enabled']
            : $this->selection();

        if ($features === []) {
            return $this->emit(['schema_version' => 2, 'schemas' => []], 'No selected optional feature schemas.');
        }

        $plan = new ModuleFeaturePlanner()->plan('repair', $features, $snapshot);
        if (!$plan['applicable']) {
            throw new \RuntimeException('Schema planning blocked: ' . implode('; ', $plan['blockers']));
        }

        // Foundation core auth/session schemas are not optional feature-owned.
        if ($plan['effects']['schemas'] !== [] && $plan['effects']['schemas'] !== ['messaging']) {
            throw new \RuntimeException('Unexpected optional schema ownership.');
        }

        if ($name === 'module:schema:status') {
            $schemas = in_array('messaging', $plan['effects']['schemas'], true)
                ? new ModuleSchemaManager($this->application, new ModuleCatalog())->status(
                    'messaging',
                    $this->option('connection'),
                )
                : [];
        } else {
            $schemas = new ModuleFeatureSchemaExecutor($this->application)->install(
                $features,
                $snapshot,
                $this->option('connection'),
                false,
            );
        }

        return $this->emit(['schema_version' => 2, 'schemas' => $schemas], 'Selected feature-owned schemas verified.');
    }

    /**
     * @return list<string>
     * @throws \InvalidArgumentException
     */
    private function selection(): array
    {
        return $this->catalog()->selection(
            $this->arguments(),
            $this->values('feature'),
        );
    }

    /**
     * @phpstan-return Context
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function snapshot(): array
    {
        return new ModuleFeatureCommandSnapshot($this->application)->capture();
    }
}
