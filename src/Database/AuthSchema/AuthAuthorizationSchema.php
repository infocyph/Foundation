<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Migration\MigrationContext;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\CheckPredicate;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * Target scope and authorization layout; not registered in the live installer.
 */
final readonly class AuthAuthorizationSchema implements AuthTargetMigration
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
            $this->tables->scopes() => $this->defineScopes($schema, $collation),
            $this->tables->realmRoots() => $this->defineRealmRoots($collation),
            $this->tables->scopeMemberships() => $this->defineScopeMemberships($schema, $collation),
            $this->tables->groups() => $this->defineGroups($schema, $collation),
            $this->tables->groupMemberships() => $this->defineGroupMemberships($schema, $collation),
        ];
    }

    /** @throws \Throwable */
    #[\Override]
    public function down(SchemaManager $schema, MigrationContext $context): void
    {
        foreach (array_reverse($this->tables->scopedAuthorization()) as $table) {
            $schema->dropIfExists($table);
            $context->checkpoint();
        }
    }

    #[\Override]
    public function id(): string
    {
        return '20261214000001_foundation_auth_authorization_v2';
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
    private function defineGroupMemberships(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('group_id', 64)->collation($collation);
            $table->string('scope_id', 64)->collation($collation);
            $table->string('account_id', 64)->collation($collation);
            $table->bigInteger('created_at');
            $table->bigInteger('expires_at')->nullable();
            $table->primary(['group_id', 'account_id']);
            $table->foreign(['group_id', 'scope_id'])->references(['id', 'scope_id'])->on($this->tables->groups())->onDelete('NO ACTION');
            $table->foreign(['scope_id', 'account_id'])->references(['scope_id', 'account_id'])->on($this->tables->scopeMemberships())->onDelete('NO ACTION');
            $table->index(['account_id', 'group_id']);
            $table->check(AuthTables::checkName($schema, $table, 'expiry'), CheckPredicate::anyOf(
                CheckPredicate::isNull('expires_at'),
                CheckPredicate::compareColumns('expires_at', '>', 'created_at'),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineGroups(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('scope_id', 64)->collation($collation);
            $table->string('name', 255)->collation($collation);
            $table->string('status', 32)->collation($collation);
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
            $table->json('metadata')->nullable();
            $table->unique(['scope_id', 'name']);
            $table->unique(['id', 'scope_id']);
            $table->foreign('scope_id')->on($this->tables->scopes())->onDelete('NO ACTION');
            $table->check(AuthTables::checkName($schema, $table, 'status'), CheckPredicate::in('status', ['active', 'disabled']));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineRealmRoots(string $collation): \Closure
    {
        return function (Blueprint $table) use ($collation): void {
            $table->string('realm_id', 64)->collation($collation)->primary();
            $table->string('scope_id', 64)->collation($collation)->unique();
            $table->foreign(['scope_id', 'realm_id'])->references(['id', 'realm_id'])->on($this->tables->scopes())->onDelete('NO ACTION');
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineScopeMemberships(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('scope_id', 64)->collation($collation);
            $table->string('account_id', 64)->collation($collation);
            $table->string('realm_id', 64)->collation($collation);
            $table->string('status', 32)->collation($collation);
            $table->bigInteger('created_at');
            $table->bigInteger('expires_at')->nullable();
            $table->primary(['scope_id', 'account_id']);
            $table->foreign(['scope_id', 'realm_id'])->references(['id', 'realm_id'])->on($this->tables->scopes())->onDelete('NO ACTION');
            $table->foreign(['account_id', 'realm_id'])->references(['id', 'realm_id'])->on($this->tables->accounts())->onDelete('NO ACTION');
            $table->index(['account_id', 'scope_id']);
            $table->check(AuthTables::checkName($schema, $table, 'status'), CheckPredicate::in('status', ['active', 'disabled']));
            $table->check(AuthTables::checkName($schema, $table, 'expiry'), CheckPredicate::anyOf(
                CheckPredicate::isNull('expires_at'),
                CheckPredicate::compareColumns('expires_at', '>', 'created_at'),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineScopes(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation);
            $table->string('realm_id', 64)->collation($collation);
            $table->string('parent_id', 64)->collation($collation)->nullable();
            $table->string('type', 32)->collation($collation);
            $table->string('name', 255)->collation($collation);
            $table->string('status', 32)->collation($collation);
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
            $table->primary(['id', 'realm_id']);
            $table->unique('id');
            $table->foreign('realm_id')->on($this->tables->realms())->onDelete('NO ACTION');
            $table->foreign(['parent_id', 'realm_id'])->references(['id', 'realm_id'])->on($this->tables->scopes())->onDelete('NO ACTION');
            $table->index(['parent_id', 'realm_id']);
            $table->check(AuthTables::checkName($schema, $table, 'type'), CheckPredicate::in('type', ['global', 'organization', 'tenant', 'team']));
            $table->check(AuthTables::checkName($schema, $table, 'parent'), CheckPredicate::anyOf(
                CheckPredicate::allOf(CheckPredicate::compare('type', '=', 'global'), CheckPredicate::isNull('parent_id')),
                CheckPredicate::allOf(CheckPredicate::compare('type', '<>', 'global'), CheckPredicate::isNull('parent_id', true)),
            ));
            $table->check(AuthTables::checkName($schema, $table, 'self'), CheckPredicate::anyOf(
                CheckPredicate::isNull('parent_id'),
                CheckPredicate::compareColumns('parent_id', '<>', 'id'),
            ));
            $table->check(AuthTables::checkName($schema, $table, 'status'), CheckPredicate::in('status', ['active', 'disabled']));
        };
    }
}
