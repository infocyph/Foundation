<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Migration\MigrationContext;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\CheckPredicate;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * Target permission catalogs and assignments; not registered in the live installer.
 */
final readonly class AuthPermissionSchema implements AuthTargetMigration
{
    public function __construct(private AuthTables $tables) {}

    /**
     * @return array<string, \Closure(Blueprint): void>
     * @throws \Throwable
     */
    #[\Override]
    public function definitions(SchemaManager $schema): array
    {
        $collation = AuthTables::schemaCollation($schema);

        return [
            $this->tables->roles() => $this->defineRoles($collation),
            $this->tables->permissions() => $this->definePermissions($collation),
            $this->tables->accountRoles() => $this->defineAccountRoles($schema, $collation),
            $this->tables->accountPermissions() => $this->defineAccountPermissions($schema, $collation),
            $this->tables->rolePermissions() => $this->defineRolePermissions($schema, $collation),
            $this->tables->groupRoles() => $this->defineGroupRoles($schema, $collation),
            $this->tables->groupPermissions() => $this->defineGroupPermissions($schema, $collation),
            $this->tables->roleInheritance() => $this->defineRoleInheritance($schema, $collation),
            $this->tables->grants() => $this->defineGrants($schema, $collation),
        ];
    }

    /** @throws \Throwable */
    #[\Override]
    public function down(SchemaManager $schema, MigrationContext $context): void
    {
        foreach (array_reverse($this->tables->permissionAuthorization()) as $table) {
            $schema->dropIfExists($table);
            $context->checkpoint();
        }
    }

    #[\Override]
    public function id(): string
    {
        return '20261214000002_foundation_auth_permission_v2';
    }

    /** @throws \Throwable */
    #[\Override]
    public function up(SchemaManager $schema, MigrationContext $context): void
    {
        foreach ($this->definitions($schema) as $table => $definition) {
            $schema->create($table, $definition);
            $context->checkpoint();
        }
    }

    /** @return \Closure(Blueprint): void */
    private function defineAccountPermissions(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('account_id', 64)->collation($collation);
            $table->string('scope_id', 64)->collation($collation);
            $table->string('permission_id', 64)->collation($collation);
            $table->string('effect', 32)->collation($collation);
            $table->string('assigned_by', 64)->collation($collation)->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('expires_at')->nullable();
            $table->primary(['account_id', 'scope_id', 'permission_id', 'effect']);
            $table->foreign('assigned_by')->on($this->tables->accounts())->onDelete('NO ACTION');
            $table->foreign(['scope_id', 'account_id'])->references(['scope_id', 'account_id'])->on($this->tables->scopeMemberships())->onDelete('NO ACTION');
            $table->foreign('permission_id')->on($this->tables->permissions())->onDelete('NO ACTION');
            $table->index(['permission_id', 'scope_id', 'account_id']);
            $table->check(AuthTables::checkName($schema, $table, 'effect'), CheckPredicate::in('effect', ['allow', 'deny']));
            $table->check(AuthTables::checkName($schema, $table, 'expiry'), CheckPredicate::anyOf(
                CheckPredicate::isNull('expires_at'),
                CheckPredicate::compareColumns('expires_at', '>', 'created_at'),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineAccountRoles(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('account_id', 64)->collation($collation);
            $table->string('scope_id', 64)->collation($collation);
            $table->string('realm_id', 64)->collation($collation);
            $table->string('role_id', 64)->collation($collation);
            $table->string('assigned_by', 64)->collation($collation)->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('expires_at')->nullable();
            $table->primary(['account_id', 'scope_id', 'role_id']);
            $table->foreign('assigned_by')->on($this->tables->accounts())->onDelete('NO ACTION');
            $table->foreign(['scope_id', 'account_id'])->references(['scope_id', 'account_id'])->on($this->tables->scopeMemberships())->onDelete('NO ACTION');
            $table->foreign(['scope_id', 'realm_id'])->references(['id', 'realm_id'])->on($this->tables->scopes())->onDelete('NO ACTION');
            $table->foreign(['role_id', 'realm_id'])->references(['id', 'realm_id'])->on($this->tables->roles())->onDelete('NO ACTION');
            $table->index(['role_id', 'scope_id', 'account_id']);
            $table->check(AuthTables::checkName($schema, $table, 'expiry'), CheckPredicate::anyOf(
                CheckPredicate::isNull('expires_at'),
                CheckPredicate::compareColumns('expires_at', '>', 'created_at'),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineGrants(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('account_id', 64)->collation($collation);
            $table->string('scope_id', 64)->collation($collation);
            $table->string('permission_id', 64)->collation($collation);
            $table->string('effect', 32)->collation($collation);
            $table->string('grantor_account_id', 64)->collation($collation)->nullable();
            $table->string('resource_type', 255)->collation($collation)->nullable();
            $table->string('resource_id', 255)->collation($collation)->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('expires_at')->nullable();
            $table->bigInteger('revoked_at')->nullable();
            $table->json('metadata')->nullable();
            $table->foreign(['scope_id', 'account_id'])->references(['scope_id', 'account_id'])->on($this->tables->scopeMemberships())->onDelete('NO ACTION');
            $table->foreign('permission_id')->on($this->tables->permissions())->onDelete('NO ACTION');
            $table->foreign('grantor_account_id')->on($this->tables->accounts())->onDelete('NO ACTION');
            $table->index(['account_id', 'scope_id', 'permission_id']);
            $table->index('expires_at');
            $table->check(AuthTables::checkName($schema, $table, 'effect'), CheckPredicate::in('effect', ['allow', 'deny']));
            $table->check(AuthTables::checkName($schema, $table, 'expiry'), CheckPredicate::anyOf(
                CheckPredicate::isNull('expires_at'),
                CheckPredicate::compareColumns('expires_at', '>', 'created_at'),
            ));
            $table->check(AuthTables::checkName($schema, $table, 'resource'), CheckPredicate::anyOf(
                CheckPredicate::allOf(CheckPredicate::isNull('resource_type'), CheckPredicate::isNull('resource_id')),
                CheckPredicate::allOf(CheckPredicate::isNull('resource_type', true), CheckPredicate::isNull('resource_id', true)),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineGroupPermissions(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('group_id', 64)->collation($collation);
            $table->string('permission_id', 64)->collation($collation);
            $table->string('effect', 32)->collation($collation);
            $table->string('assigned_by', 64)->collation($collation)->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('expires_at')->nullable();
            $table->primary(['group_id', 'permission_id', 'effect']);
            $table->foreign('assigned_by')->on($this->tables->accounts())->onDelete('NO ACTION');
            $table->foreign('group_id')->on($this->tables->groups())->onDelete('NO ACTION');
            $table->foreign('permission_id')->on($this->tables->permissions())->onDelete('NO ACTION');
            $table->index(['permission_id', 'group_id']);
            $table->check(AuthTables::checkName($schema, $table, 'effect'), CheckPredicate::in('effect', ['allow', 'deny']));
            $table->check(AuthTables::checkName($schema, $table, 'expiry'), CheckPredicate::anyOf(
                CheckPredicate::isNull('expires_at'),
                CheckPredicate::compareColumns('expires_at', '>', 'created_at'),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineGroupRoles(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('group_id', 64)->collation($collation);
            $table->string('scope_id', 64)->collation($collation);
            $table->string('realm_id', 64)->collation($collation);
            $table->string('role_id', 64)->collation($collation);
            $table->string('assigned_by', 64)->collation($collation)->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('expires_at')->nullable();
            $table->primary(['group_id', 'role_id']);
            $table->foreign('assigned_by')->on($this->tables->accounts())->onDelete('NO ACTION');
            $table->foreign(['group_id', 'scope_id'])->references(['id', 'scope_id'])->on($this->tables->groups())->onDelete('NO ACTION');
            $table->foreign(['scope_id', 'realm_id'])->references(['id', 'realm_id'])->on($this->tables->scopes())->onDelete('NO ACTION');
            $table->foreign(['role_id', 'realm_id'])->references(['id', 'realm_id'])->on($this->tables->roles())->onDelete('NO ACTION');
            $table->index(['role_id', 'group_id']);
            $table->check(AuthTables::checkName($schema, $table, 'expiry'), CheckPredicate::anyOf(
                CheckPredicate::isNull('expires_at'),
                CheckPredicate::compareColumns('expires_at', '>', 'created_at'),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function definePermissions(string $collation): \Closure
    {
        return function (Blueprint $table) use ($collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('name', 255)->collation($collation)->unique();
            $table->text('description')->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
            $table->json('metadata')->nullable();
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineRoleInheritance(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('role_id', 64)->collation($collation);
            $table->string('parent_role_id', 64)->collation($collation);
            $table->string('realm_id', 64)->collation($collation);
            $table->bigInteger('created_at');
            $table->primary(['role_id', 'parent_role_id']);
            $table->foreign(['role_id', 'realm_id'])->references(['id', 'realm_id'])->on($this->tables->roles())->onDelete('NO ACTION');
            $table->foreign(['parent_role_id', 'realm_id'])->references(['id', 'realm_id'])->on($this->tables->roles())->onDelete('NO ACTION');
            $table->index(['parent_role_id', 'role_id']);
            $table->check(AuthTables::checkName($schema, $table, 'self'), CheckPredicate::compareColumns('role_id', '<>', 'parent_role_id'));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineRolePermissions(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('role_id', 64)->collation($collation);
            $table->string('permission_id', 64)->collation($collation);
            $table->string('effect', 32)->collation($collation);
            $table->string('assigned_by', 64)->collation($collation)->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('expires_at')->nullable();
            $table->primary(['role_id', 'permission_id', 'effect']);
            $table->foreign('assigned_by')->on($this->tables->accounts())->onDelete('NO ACTION');
            $table->foreign('role_id')->on($this->tables->roles())->onDelete('NO ACTION');
            $table->foreign('permission_id')->on($this->tables->permissions())->onDelete('NO ACTION');
            $table->index(['permission_id', 'role_id']);
            $table->check(AuthTables::checkName($schema, $table, 'effect'), CheckPredicate::in('effect', ['allow', 'deny']));
            $table->check(AuthTables::checkName($schema, $table, 'expiry'), CheckPredicate::anyOf(
                CheckPredicate::isNull('expires_at'),
                CheckPredicate::compareColumns('expires_at', '>', 'created_at'),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineRoles(string $collation): \Closure
    {
        return function (Blueprint $table) use ($collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('scope_id', 64)->collation($collation);
            $table->string('realm_id', 64)->collation($collation);
            $table->string('name', 255)->collation($collation);
            $table->text('description')->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
            $table->json('metadata')->nullable();
            $table->unique(['scope_id', 'name']);
            $table->unique(['id', 'realm_id']);
            $table->foreign(['scope_id', 'realm_id'])->references(['id', 'realm_id'])->on($this->tables->scopes())->onDelete('NO ACTION');
        };
    }
}
