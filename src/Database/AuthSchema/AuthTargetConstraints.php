<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\Dialect\SchemaDialectRegistry;
use Infocyph\DBLayer\Schema\ForeignKeyDefinition;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * Native relational constraint inspection for the staged authentication layout.
 * @internal
 */
final readonly class AuthTargetConstraints
{
    public function __construct(private AuthTargetSchema $target) {}

    /**
     * Exact declared CHECK text where native metadata preserves compiler output.
     * Other engines rewrite expressions; unknown equivalence must block readiness.
     *
     * @return list<string>
     * @throws \Throwable
     */
    public function checkExpressionDifferences(SchemaManager $schema): array
    {
        $driver = $schema->connection()->getDriverName();
        if ($driver !== 'sqlite') {
            return ['check_expression_equivalence:unsupported:' . $driver];
        }

        $differences = [];
        foreach ($this->target->blueprints($schema) as $table => $blueprint) {
            if (!$schema->hasTable($table)) {
                $differences[] = $table . ':missing';

                continue;
            }

            array_push($differences, ...$this->sqliteCheckDifferences($schema, $blueprint));
        }

        return $differences;
    }

    /**
     * Verify named CHECK presence and observable native enforcement state.
     * Expression equivalence and implicit compiler checks are separate requirements.
     *
     * @return list<string>
     * @throws \Throwable
     */
    public function checkInventoryDifferences(SchemaManager $schema): array
    {
        $driver = $schema->connection()->getDriverName();
        $differences = [];
        foreach ($this->target->blueprints($schema) as $table => $blueprint) {
            if (!$schema->hasTable($table)) {
                $differences[] = $table . ':missing';

                continue;
            }

            array_push($differences, ...$this->tableCheckInventoryDifferences($schema, $blueprint, $driver));
        }

        return $differences;
    }

    /**
     * Verify foreign-key membership, target identity, actions and native enforcement state.
     *
     * @return list<string>
     * @throws \Throwable
     */
    public function foreignKeyDifferences(SchemaManager $schema): array
    {
        $driver = $schema->connection()->getDriverName();
        $differences = [];
        foreach ($this->target->blueprints($schema) as $table => $blueprint) {
            if (!$schema->hasTable($table)) {
                $differences[] = $table . ':missing';

                continue;
            }

            array_push($differences, ...$this->tableForeignKeyDifferences($schema, $blueprint, $driver));
        }

        return $differences;
    }

    /**
     * Verify declared simple indexes, including full-width unique keys.
     *
     * @return list<string>
     * @throws \Throwable
     */
    public function indexDifferences(SchemaManager $schema): array
    {
        $requireUsable = in_array($schema->connection()->getDriverName(), ['pgsql', 'mssql'], true);
        $differences = [];
        foreach ($this->target->blueprints($schema) as $table => $blueprint) {
            if (!$schema->hasTable($table)) {
                $differences[] = $table . ':missing';

                continue;
            }

            array_push($differences, ...$this->tableIndexDifferences($schema, $blueprint, $requireUsable));
        }

        return $differences;
    }

    /**
     * @param list<array{id:string,name:?string,ordinal:int,column:string,referencedNamespace:string,referencedTable:string,referencedColumn:?string,onUpdate:string,onDelete:string,enabled:?bool,validated:?bool}> $members
     */
    private static function matchesForeignKey(array $members, ForeignKeyDefinition $foreign, string $namespace, string $target): bool
    {
        return array_column($members, 'column') === $foreign->columns
            && array_column($members, 'referencedColumn') === $foreign->referencedColumns
            && array_all($members, static fn(array $member): bool => $member['referencedNamespace'] === $namespace && $member['referencedTable'] === $target);
    }

    /**
     * @param list<array{index:string,ordinal:int,column:?string,unique:bool,primary:bool,included:bool,partial:bool,usable:?bool,prefixLength:?int}> $members
     * @param list<string> $columns
     */
    private static function matchesIndex(array $members, array $columns, bool $unique, bool $requireUsable): bool
    {
        return array_column($members, 'column') === $columns
            && array_all(
                $members,
                static fn(array $member): bool => $member['unique'] === $unique
                    && !$member['primary'] && !$member['included'] && !$member['partial']
                    && $member['prefixLength'] === null && $member['usable'] !== false
                    && (!$requireUsable || $member['usable'] === true),
            );
    }

    /** @param array{name:?string,expression:string,enabled:?bool,validated:?bool} $check */
    private function checkEnforced(array $check, string $driver): bool
    {
        return $check['enabled'] !== false && $check['validated'] !== false
            && (!in_array($driver, ['mysql', 'mssql'], true) || $check['enabled'] === true)
            && (!in_array($driver, ['pgsql', 'mssql'], true) || $check['validated'] === true);
    }

    /** @return list<array{type:string,columns:list<string>,name:?string}> */
    private function declaredIndexes(Blueprint $blueprint): array
    {
        $expected = $blueprint->indexes();
        foreach ($blueprint->columns() as $column) {
            if ($column->unique || $column->index) {
                $expected[] = ['type' => $column->unique ? 'unique' : 'index', 'columns' => [$column->name], 'name' => null];
            }
        }

        return $expected;
    }

    private function foreignAction(string $driver, ?string $action): string
    {
        $action ??= 'NO ACTION';

        return in_array($driver, ['mysql', 'mariadb'], true) && $action === 'RESTRICT' ? 'NO ACTION' : $action;
    }

    /** @param array{id:string,name:?string,ordinal:int,column:string,referencedNamespace:string,referencedTable:string,referencedColumn:?string,onUpdate:string,onDelete:string,enabled:?bool,validated:?bool} $member */
    private function foreignKeyEnforced(array $member, ForeignKeyDefinition $foreign, string $driver): bool
    {
        return $this->foreignAction($driver, $member['onDelete']) === $this->foreignAction($driver, $foreign->onDelete)
            && $this->foreignAction($driver, $member['onUpdate']) === $this->foreignAction($driver, $foreign->onUpdate)
            && ($driver !== 'mssql' || $member['enabled'] === true)
            && (!in_array($driver, ['pgsql', 'mssql'], true) || $member['validated'] === true)
            && $member['enabled'] !== false && $member['validated'] !== false;
    }

    /**
     * @return list<string>
     * @throws \Throwable
     */
    private function sqliteCheckDifferences(SchemaManager $schema, Blueprint $blueprint): array
    {
        $dialect = SchemaDialectRegistry::resolve('sqlite');
        $expected = [];
        foreach ($blueprint->checks() as $name => $predicate) {
            $expected[] = ['name' => $name, 'expression' => $predicate->compile($dialect)];
        }
        foreach ($blueprint->columns() as $column) {
            if ($column->type !== 'binary' || $column->length === null) {
                continue;
            }

            $name = $dialect->wrap($column->name);
            $expected[] = ['name' => null, 'expression' => sprintf('%s IS NULL OR (typeof(%s) = \'blob\' AND length(%s) <= %d)', $name, $name, $name, $column->length)];
        }
        $actual = array_map(
            static fn(array $check): array => ['name' => $check['name'], 'expression' => $check['expression']],
            $schema->inspectChecks($blueprint->table),
        );
        sort($expected);
        sort($actual);

        return $actual === $expected ? [] : [$blueprint->table . ':check_expression_inventory'];
    }

    /**
     * @return list<string>
     * @throws \Throwable
     */
    private function tableCheckInventoryDifferences(SchemaManager $schema, Blueprint $blueprint, string $driver): array
    {
        $actual = [];
        foreach ($schema->inspectChecks($blueprint->table) as $check) {
            if ($check['name'] !== null) {
                $actual[$check['name']][] = $check;
            }
        }

        $differences = [];
        foreach (array_keys($blueprint->checks()) as $name) {
            $matches = $actual[$name] ?? [];
            if (count($matches) !== 1) {
                $differences[] = $blueprint->table . ':check:' . $name . ':missing_or_ambiguous';

                continue;
            }

            if (!$this->checkEnforced($matches[0], $driver)) {
                $differences[] = $blueprint->table . ':check:' . $name . ':enforcement';
            }
        }

        return $differences;
    }

    /**
     * @return list<string>
     * @throws \Throwable
     */
    private function tableForeignKeyDifferences(SchemaManager $schema, Blueprint $blueprint, string $driver): array
    {
        $table = $blueprint->table;
        $namespace = $schema->inspectColumns($table)[0]['namespace'];
        $actual = [];
        foreach ($schema->inspectForeignKeyColumns($table) as $member) {
            $actual[$member['id']][] = $member;
        }

        $differences = [];
        foreach ($blueprint->foreignKeys() as $foreign) {
            $target = AuthTables::physicalName($schema->connection(), $foreign->referencedTable);
            $matches = array_filter($actual, static fn(array $members): bool => self::matchesForeignKey($members, $foreign, $namespace, $target));
            $label = $table . ':foreign_key:' . implode(',', $foreign->columns);
            if (count($matches) !== 1) {
                $differences[] = $label . ':missing_or_ambiguous';

                continue;
            }

            $id = array_key_first($matches);
            $members = $actual[$id];
            unset($actual[$id]);
            if (!array_all($members, fn(array $member): bool => $this->foreignKeyEnforced($member, $foreign, $driver))) {
                $differences[] = $label . ':action_or_enforcement';
            }
        }
        if ($actual !== []) {
            $differences[] = $table . ':unexpected_foreign_key';
        }

        return $differences;
    }

    /**
     * @return list<string>
     * @throws \Throwable
     */
    private function tableIndexDifferences(SchemaManager $schema, Blueprint $blueprint, bool $requireUsable): array
    {
        $expected = $this->declaredIndexes($blueprint);

        $actual = [];
        foreach ($schema->inspectIndexColumns($blueprint->table) as $member) {
            $actual[$member['index']][] = $member;
        }

        $differences = [];
        $unmatched = $actual;
        foreach ($expected as $index) {
            if ($index['type'] === 'primary') {
                continue;
            }

            $unique = $index['type'] === 'unique';
            $matches = array_filter($actual, static fn(array $members): bool => self::matchesIndex($members, $index['columns'], $unique, $requireUsable));
            if ($matches === []) {
                $differences[] = $blueprint->table . ':index:' . $index['type'] . ':' . implode(',', $index['columns']);
            }
            $unmatched = array_diff_key($unmatched, $matches);
        }
        if (array_any($unmatched, static fn(array $members): bool => array_any($members, static fn(array $member): bool => $member['unique'] && !$member['primary']))) {
            $differences[] = $blueprint->table . ':unexpected_unique_index';
        }

        return $differences;
    }
}
