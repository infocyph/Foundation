<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\ColumnDefinition;
use Infocyph\DBLayer\Schema\ForeignKeyDefinition;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * Staged target migration selection and native structural expectations.
 * Not bound to the current production installer.
 *
 * @internal
 */
final readonly class AuthTargetSchema
{
    public function __construct(
        private AuthTables $tables,
        private bool $personalAccessTokensEnabled = false,
        private bool $oauthEnabled = false,
    ) {}

    /**
     * @return array<string, Blueprint>
     * @throws \Throwable
     */
    public function blueprints(SchemaManager $schema): array
    {
        $blueprints = [];
        foreach ($this->migrations() as $migration) {
            foreach ($migration->definitions($schema) as $table => $definition) {
                if (isset($blueprints[$table])) {
                    throw new \LogicException('Duplicate target authentication table: ' . $table);
                }
                $blueprint = new Blueprint($table, true);
                $definition($blueprint);
                $blueprints[$table] = $blueprint;
            }
        }

        return $blueprints;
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
        foreach ($this->blueprints($schema) as $table => $blueprint) {
            if (!$schema->hasTable($table)) {
                $differences[] = $table . ':missing';

                continue;
            }

            array_push($differences, ...$this->tableCheckInventoryDifferences($schema, $blueprint, $driver));
        }

        return $differences;
    }

    /**
     * Compare table presence, complete column membership/order/nullability and primary keys.
     * This is one part of readiness, not a complete integrity certificate.
     *
     * @return list<string>
     * @throws \Throwable
     */
    public function columnAndPrimaryKeyDifferences(SchemaManager $schema): array
    {
        $differences = [];
        foreach ($this->blueprints($schema) as $table => $blueprint) {
            if (!$schema->hasTable($table)) {
                $differences[] = $table . ':missing';

                continue;
            }

            array_push($differences, ...$this->tableColumnDifferences($schema, $blueprint));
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
        foreach ($this->blueprints($schema) as $table => $blueprint) {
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
        foreach ($this->blueprints($schema) as $table => $blueprint) {
            if (!$schema->hasTable($table)) {
                $differences[] = $table . ':missing';

                continue;
            }

            array_push($differences, ...$this->tableIndexDifferences($schema, $blueprint, $requireUsable));
        }

        return $differences;
    }

    /** @return list<AuthTargetMigration> */
    public function migrations(): array
    {
        return [
            new AuthIdentitySchema($this->tables),
            new AuthAuthorizationSchema($this->tables),
            new AuthPermissionSchema($this->tables),
            new AuthSessionSchema($this->tables),
            new AuthRecoverySchema($this->tables),
            new AuthTokenFamilySchema($this->tables),
            new AuthFactorSchema($this->tables),
            new AuthOperationalSecuritySchema($this->tables),
            ...($this->personalAccessTokensEnabled ? [new AuthPersonalAccessV2Schema($this->tables)] : []),
            ...($this->oauthEnabled ? [new AuthOAuthGrantV2Schema($this->tables), new AuthOAuthTokenV2Schema($this->tables)] : []),
        ];
    }

    /**
     * Check the writer controls that are observable and required on each engine.
     *
     * @return list<string>
     * @throws \Throwable
     */
    public function sessionIntegrityDifferences(SchemaManager $schema): array
    {
        $required = match ($schema->connection()->getDriverName()) {
            'mysql' => ['foreignKeyChecks', 'uniqueChecks'],
            'mariadb' => ['foreignKeyChecks', 'checkConstraints', 'uniqueChecks'],
            'pgsql' => ['originTriggers'],
            'sqlite' => ['foreignKeyChecks', 'checkConstraints'],
            'mssql' => [],
            default => throw new \LogicException('Unsupported authentication schema database driver.'),
        };
        $actual = $schema->inspectSessionIntegrity();
        $differences = [];
        foreach ($required as $flag) {
            if ($actual[$flag] !== true) {
                $differences[] = 'session:' . $flag;
            }
        }

        return $differences;
    }

    /**
     * Verify native observable widths, explicitly declared collations and ordinary storage.
     * SQLite text width remains application-enforced; bounded byte checks are separate.
     *
     * @return list<string>
     * @throws \Throwable
     */
    public function storageDifferences(SchemaManager $schema): array
    {
        $driver = $schema->connection()->getDriverName();
        $differences = [];
        foreach ($this->blueprints($schema) as $table => $blueprint) {
            if (!$schema->hasTable($table)) {
                $differences[] = $table . ':missing';

                continue;
            }

            array_push($differences, ...$this->tableStorageDifferences($schema, $blueprint, $driver));
        }

        return $differences;
    }

    /**
     * @param list<array{referencedNamespace:string,referencedTable:string,column:string,referencedColumn:?string}> $members
     */
    private static function matchesForeignKey(array $members, ForeignKeyDefinition $foreign, string $namespace, string $target): bool
    {
        return array_column($members, 'column') === $foreign->columns
            && array_column($members, 'referencedColumn') === $foreign->referencedColumns
            && array_all($members, static fn(array $member): bool => $member['referencedNamespace'] === $namespace && $member['referencedTable'] === $target);
    }

    /**
     * @param list<array{column:?string,unique:bool,primary:bool,included:bool,partial:bool,usable:?bool,prefixLength:?int}> $members
     * @param list<string> $columns
     */
    private static function matchesIndex(array $members, array $columns, bool $unique, bool $requireUsable): bool
    {
        return array_column($members, 'column') === $columns
            && array_all($members, static fn(array $member): bool => $member['unique'] === $unique
                && !$member['primary'] && !$member['included'] && !$member['partial']
                && $member['prefixLength'] === null && $member['usable'] !== false
                && (!$requireUsable || $member['usable'] === true));
    }

    /** @param array{enabled:?bool,validated:?bool} $check */
    private function checkEnforced(array $check, string $driver): bool
    {
        return $check['enabled'] !== false && $check['validated'] !== false
            && (!in_array($driver, ['mysql', 'mssql'], true) || $check['enabled'] === true)
            && (!in_array($driver, ['pgsql', 'mssql'], true) || $check['validated'] === true);
    }

    private function foreignAction(string $driver, ?string $action): string
    {
        $action ??= 'NO ACTION';

        return in_array($driver, ['mysql', 'mariadb'], true) && $action === 'RESTRICT' ? 'NO ACTION' : $action;
    }

    /** @param array{onDelete:string,onUpdate:string,enabled:?bool,validated:?bool} $member */
    private function foreignKeyEnforced(array $member, ForeignKeyDefinition $foreign, string $driver): bool
    {
        return $this->foreignAction($driver, $member['onDelete']) === $this->foreignAction($driver, $foreign->onDelete)
            && $this->foreignAction($driver, $member['onUpdate']) === $this->foreignAction($driver, $foreign->onUpdate)
            && ($driver !== 'mssql' || $member['enabled'] === true)
            && (!in_array($driver, ['pgsql', 'mssql'], true) || $member['validated'] === true)
            && $member['enabled'] !== false && $member['validated'] !== false;
    }

    /**
     * @return array<string, string|int|bool>
     */
    private function storageExpectation(ColumnDefinition $column, string $driver): array
    {
        $expected = ['nativeIdentity' => false, 'generated' => false];
        if ($column->collation !== null) {
            $expected['collation'] = $column->collation;
        }
        if ($column->length !== null && $driver !== 'sqlite' && in_array($column->type, ['string', 'char'], true)) {
            $expected['characterMaximumLength'] = $column->length;
        }

        return $expected;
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
    private function tableColumnDifferences(SchemaManager $schema, Blueprint $blueprint): array
    {
        $table = $blueprint->table;
        $differences = [];
        $columns = [];
        $primary = [];
        foreach ($blueprint->columns() as $column) {
            $columns[$column->name] = ['declaredNotNull' => !$column->nullable];
            if ($column->primary) {
                $primary[] = $column->name;
            }
        }
        foreach ($blueprint->indexes() as $index) {
            if ($index['type'] === 'primary') {
                $primary = $index['columns'];
            }
        }

        if (array_column($schema->inspectColumns($table), 'name') !== array_keys($columns)) {
            $differences[] = $table . ':column_order_or_membership';
        }
        foreach ($schema->compareColumns($table, $columns) as $difference) {
            $differences[] = $table . '.' . $difference['column'] . ':' . $difference['attribute'];
        }
        if ($schema->comparePrimaryKeyColumns($table, $primary) !== []) {
            $differences[] = $table . ':primary_key';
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
        $expected = $blueprint->indexes();
        foreach ($blueprint->columns() as $column) {
            if ($column->unique || $column->index) {
                $expected[] = ['type' => $column->unique ? 'unique' : 'index', 'columns' => [$column->name], 'name' => null];
            }
        }

        $actual = [];
        foreach ($schema->inspectIndexColumns($blueprint->table) as $member) {
            $actual[$member['index']][] = $member;
        }

        $differences = [];
        foreach ($expected as $index) {
            if ($index['type'] === 'primary') {
                continue;
            }

            $unique = $index['type'] === 'unique';
            $matches = array_filter($actual, static fn(array $members): bool => self::matchesIndex($members, $index['columns'], $unique, $requireUsable));
            if ($matches === []) {
                $differences[] = $blueprint->table . ':index:' . $index['type'] . ':' . implode(',', $index['columns']);
            }
        }

        return $differences;
    }

    /**
     * @return list<string>
     * @throws \Throwable
     */
    private function tableStorageDifferences(SchemaManager $schema, Blueprint $blueprint, string $driver): array
    {
        $expected = [];
        foreach ($blueprint->columns() as $column) {
            $expected[$column->name] = $this->storageExpectation($column, $driver);
        }
        $differences = [];
        foreach ($schema->compareColumns($blueprint->table, $expected) as $difference) {
            $differences[] = $blueprint->table . '.' . $difference['column'] . ':' . $difference['attribute'];
        }

        return $differences;
    }
}
