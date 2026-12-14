<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\ColumnDefinition;
use Infocyph\DBLayer\Schema\SchemaColumnCompiler;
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
     * Verify ordinary scalar defaults without evaluating catalog SQL.
     *
     * @return list<string>
     * @throws \Throwable
     */
    public function defaultDifferences(SchemaManager $schema): array
    {
        $driver = $schema->connection()->getDriverName();
        $differences = [];
        foreach ($this->blueprints($schema) as $table => $blueprint) {
            if (!$schema->hasTable($table)) {
                $differences[] = $table . ':missing';

                continue;
            }

            array_push($differences, ...$this->tableDefaultDifferences($schema, $blueprint, $driver));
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
     * Staged structural report, not a production installation or authorization check.
     *
     * @return array{ready:bool,differences:list<string>,blockers:list<string>}
     * @throws \Throwable
     */
    public function readiness(SchemaManager $schema): array
    {
        $constraints = new AuthTargetConstraints($this);
        $driver = $schema->connection()->getDriverName();
        $differences = array_values(array_unique([
            ...$this->sessionIntegrityDifferences($schema),
            ...$this->columnAndPrimaryKeyDifferences($schema),
            ...$this->storageDifferences($schema),
            ...$this->defaultDifferences($schema),
            ...$constraints->foreignKeyDifferences($schema),
            ...$constraints->indexDifferences($schema),
            ...$constraints->checkInventoryDifferences($schema),
        ]));
        $blockers = ['index_semantic_equivalence:unverified:' . $driver];
        if ($driver === 'sqlite') {
            array_push($differences, ...$constraints->checkExpressionDifferences($schema));
        } else {
            array_push($blockers, ...$constraints->checkExpressionDifferences($schema));
        }

        return [
            'ready' => false,
            'differences' => $differences,
            'blockers' => $blockers,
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
     * @return list<string|null>
     * @throws \LogicException
     */
    private function defaultForms(ColumnDefinition $column, string $driver): array
    {
        if (!$column->hasDefault || $column->default === null) {
            return $driver === 'mariadb' && $column->nullable ? [null, 'NULL'] : [null];
        }
        $value = $column->default;

        return match (true) {
            is_bool($value) => $driver === 'pgsql' ? [$value ? 'true' : 'false'] : $this->integerDefaultForms((int) $value, $driver),
            is_int($value) => $this->integerDefaultForms($value, $driver),
            is_string($value) => $this->stringDefaultForms($value, $driver),
            default => throw new \LogicException('Unsupported target authentication default.'),
        };
    }

    /** @return list<string> */
    private function integerDefaultForms(int $value, string $driver): array
    {
        $literal = (string) $value;

        return $driver === 'mssql' ? ['(' . $literal . ')', '((' . $literal . '))'] : [$literal];
    }

    /**
     * Catalog spelling for the native compiler's ordinary target types.
     * MariaDB JSON is a LONGTEXT alias; SQL Server reports width separately.
     *
     * @throws \Throwable
     */
    private function nativeType(ColumnDefinition $column, string $driver): string
    {
        $compiled = new SchemaColumnCompiler($driver)->compileType($column);

        return match ($driver) {
            'sqlite' => $compiled,
            'pgsql' => str_replace(['varchar(', 'char('], ['character varying(', 'character('], strtolower($compiled)),
            'mssql' => $compiled === 'INTEGER' ? 'int' : strtolower(explode('(', $compiled, 2)[0]),
            'mariadb' => match ($compiled) {
                'JSON' => 'longtext',
                'BIGINT' => 'bigint(20)',
                'INTEGER' => 'int(11)',
                default => strtolower($compiled),
            },
            'mysql' => $compiled === 'INTEGER' ? 'int' : strtolower($compiled),
            default => throw new \LogicException('Unsupported authentication schema database driver.'),
        };
    }

    /**
     * @return array<string, string|int|bool>
     * @throws \Throwable
     */
    private function storageExpectation(ColumnDefinition $column, string $driver): array
    {
        $expected = ['nativeIdentity' => false, 'generated' => false, 'nativeType' => $this->nativeType($column, $driver)];
        if ($column->collation !== null) {
            $expected['collation'] = $column->collation;
        }
        if ($column->length !== null && $driver !== 'sqlite' && in_array($column->type, ['string', 'char'], true)) {
            $expected['characterMaximumLength'] = $column->length;
        }

        if ($driver === 'mssql' && $column->type === 'binary' && $column->length !== null) {
            $expected['characterMaximumLength'] = $column->length;
        }
        if ($driver === 'mssql' && in_array($column->type, ['json', 'text'], true)) {
            $expected['characterMaximumLength'] = -1;
        }

        return $expected;
    }

    /** @return list<string> */
    private function stringDefaultForms(string $value, string $driver): array
    {
        $quoted = "'" . str_replace("'", "''", $value) . "'";

        return match ($driver) {
            'pgsql' => [$quoted . '::character varying', $quoted . '::bpchar'],
            'mssql' => ['(N' . $quoted . ')', '(' . $quoted . ')'],
            'mysql' => [$value],
            default => [$quoted],
        };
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
    private function tableDefaultDifferences(SchemaManager $schema, Blueprint $blueprint, string $driver): array
    {
        $actual = array_column($schema->inspectColumns($blueprint->table), 'nativeDefault', 'name');
        $differences = [];
        foreach ($blueprint->columns() as $column) {
            if (!array_key_exists($column->name, $actual) || !in_array($actual[$column->name], $this->defaultForms($column, $driver), true)) {
                $differences[] = $blueprint->table . '.' . $column->name . ':nativeDefault';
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
