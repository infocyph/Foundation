<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Module;

/**
 * Canonical public CLI projection of the approved Foundation 4 taxonomy.
 * Read/plan/mutation commands must share this one source, not legacy aliases.
 */
final readonly class ModuleFeatureCommandCatalog
{
    private ModuleArchitectureCatalog $catalog;

    private ModuleFeatureResolver $resolver;

    public function __construct(
        ?ModuleArchitectureCatalog $catalog = null,
        ?ModuleFeatureResolver $resolver = null,
    ) {
        $this->catalog = $catalog ?? new ModuleArchitectureCatalog();
        $this->resolver = $resolver ?? new ModuleFeatureResolver($this->catalog);
    }

    /**
     * Stable machine contract. Core/QA have no entries and cannot be installed.
     *
     * @return array{schema_version:int,modules:list<array{name:string,description:string,features:list<string>}>}
     */
    public function inventory(): array
    {
        $rows = [];
        foreach ($this->catalog->all() as $module => $definition) {
            $rows[] = [
                'name' => $module,
                'description' => $definition['description'],
                'features' => array_map(
                    static fn(string $name): string => $module . '.' . $name,
                    array_keys($definition['features']),
                ),
            ];
        }

        return ['schema_version' => 2, 'modules' => $rows];
    }

    /**
     * Expand explicit group/all selectors, validating the complete request.
     *
     * @param string|list<string> $selectors
     * @param list<string> $features
     * @return list<string>
     * @throws \InvalidArgumentException
     */
    public function selection(string|array $selectors, array $features = []): array
    {
        $selectors = is_string($selectors) ? [$selectors] : $selectors;
        if ($selectors === []) {
            throw new \InvalidArgumentException('An explicit optional module selector is required.');
        }

        if ($features !== []) {
            if (count($selectors) !== 1 || !isset($this->catalog->all()[$selectors[0]])) {
                throw new \InvalidArgumentException('--feature requires exactly one module group selector.');
            }

            return $this->filterGroup($selectors[0], $features);
        }

        $groups = array_column($this->inventory()['modules'], 'features', 'name');
        $requested = [];
        foreach ($selectors as $selector) {
            if ($selector === 'all') {
                array_push($requested, ...array_merge(...array_values($groups)));
            } elseif (isset($groups[$selector])) {
                array_push($requested, ...$groups[$selector]);
            } else {
                $this->catalog->resolve($selector);
                $requested[] = $selector;
            }
        }

        return $this->resolver->normalize($requested);
    }

    /**
     * @param list<string> $features
     * @return list<string>
     * @throws \InvalidArgumentException
     */
    private function filterGroup(string $module, array $features): array
    {
        $requested = [];
        foreach ($features as $feature) {
            $id = str_contains($feature, '.') ? $feature : $module . '.' . $feature;
            $definition = $this->catalog->resolve($id);
            if ($definition['module'] !== $module) {
                throw new \InvalidArgumentException(sprintf('Feature "%s" does not belong to module "%s".', $id, $module));
            }
            $requested[] = $id;
        }

        return $this->resolver->normalize($requested);
    }
}
