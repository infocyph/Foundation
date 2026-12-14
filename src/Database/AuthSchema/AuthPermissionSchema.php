<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Migration\Migration;
use Infocyph\DBLayer\Migration\MigrationContext;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * Target permission catalogs and assignments; not registered in the live installer.
 */
final readonly class AuthPermissionSchema implements Migration
{
    public function __construct(private AuthTables $tables) {}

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
        $collation = AuthTables::schemaCollation($schema);
        $this->createRoles($schema, $collation);
        $context->checkpoint();
        $this->createPermissions($schema, $collation);
        $context->checkpoint();
    }

    /** @throws \Throwable */
    private function createPermissions(SchemaManager $schema, string $collation): void
    {
        $schema->create($this->tables->permissions(), function (Blueprint $table) use ($collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('name', 255)->collation($collation)->unique();
            $table->text('description')->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
            $table->json('metadata')->nullable();
        });
    }

    /** @throws \Throwable */
    private function createRoles(SchemaManager $schema, string $collation): void
    {
        $schema->create($this->tables->roles(), function (Blueprint $table) use ($collation): void {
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
        });
    }
}
