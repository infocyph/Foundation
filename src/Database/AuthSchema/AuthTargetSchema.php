<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Schema\Blueprint;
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
     * Verify foreign-key membership, target identity, actions and native enforcement state.
     *
     * @return list<string>
     * @throws \Throwable
     */
    public function foreignKeyDifferences(SchemaManager $schema): array
    {
        $connection = $schema->connection();
        $driver = $connection->getDriverName();
        $differences = [];
        foreach ($this->blueprints($schema) as $table => $blueprint) {
            if (!$schema->hasTable($table)) {
                $differences[] = $table . ':missing';

                continue;
            }

            $namespace = $schema->inspectColumns($table)[0]['namespace'];
            $actual = [];
            foreach ($schema->inspectForeignKeyColumns($table) as $member) {
                $actual[$member['id']][] = $member;
            }
            foreach ($blueprint->foreignKeys() as $foreign) {
                $target = AuthTables::physicalName($connection, $foreign->referencedTable);
                $matches = [];
                foreach ($actual as $id => $members) {
                    if (
                        array_column($members, 'column') === $foreign->columns
                        && array_column($members, 'referencedColumn') === $foreign->referencedColumns
                        && array_all($members, static fn(array $member): bool => $member['referencedNamespace'] === $namespace && $member['referencedTable'] === $target)
                    ) {
                        $matches[] = $id;
                    }
                }
                $label = $table . ':foreign_key:' . implode(',', $foreign->columns);
                if (count($matches) !== 1) {
                    $differences[] = $label . ':missing_or_ambiguous';

                    continue;
                }

                $id = $matches[0];
                $members = $actual[$id];
                unset($actual[$id]);
                $delete = $this->foreignAction($driver, $foreign->onDelete);
                $update = $this->foreignAction($driver, $foreign->onUpdate);
                foreach ($members as $member) {
                    if (
                        $this->foreignAction($driver, $member['onDelete']) !== $delete
                        || $this->foreignAction($driver, $member['onUpdate']) !== $update
                        || ($driver === 'mssql' && $member['enabled'] !== true)
                        || (in_array($driver, ['pgsql', 'mssql'], true) && $member['validated'] !== true)
                        || $member['enabled'] === false || $member['validated'] === false
                    ) {
                        $differences[] = $label . ':action_or_enforcement';

                        break;
                    }
                }
            }
            if ($actual !== []) {
                $differences[] = $table . ':unexpected_foreign_key';
            }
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

    private function foreignAction(string $driver, ?string $action): string
    {
        $action ??= 'NO ACTION';

        return in_array($driver, ['mysql', 'mariadb'], true) && $action === 'RESTRICT' ? 'NO ACTION' : $action;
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
}
