<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Migration\MigrationContext;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\CheckPredicate;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * Target factor and passkey persistence; not registered in the live installer.
 */
final readonly class AuthFactorSchema implements AuthTargetMigration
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
            $this->tables->mfaFactors() => $this->defineMfaFactors($schema, $collation),
            $this->tables->passkeyCredentials() => $this->definePasskeyCredentials($schema, $collation),
        ];
    }

    /** @throws \Throwable */
    #[\Override]
    public function down(SchemaManager $schema, MigrationContext $context): void
    {
        foreach (array_reverse($this->tables->factorSecurity()) as $table) {
            $schema->dropIfExists($table);
            $context->checkpoint();
        }
    }

    #[\Override]
    public function id(): string
    {
        return '20261214000006_foundation_auth_factor_v2';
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
    private function defineMfaFactors(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 128)->collation($collation)->primary();
            $table->string('account_id', 64)->collation($collation);
            $table->string('type', 255)->collation($collation);
            $table->string('label', 255)->collation($collation)->nullable();
            $table->boolean('enabled')->default(false);
            $table->boolean('removed')->default(false);
            $table->bigInteger('created_at');
            $table->bigInteger('revision')->default(0);
            $table->json('metadata')->nullable();
            $table->foreign('account_id')->on($this->tables->accounts())->onDelete('NO ACTION');
            $table->index(['account_id', 'type', 'enabled']);
            $table->check(AuthTables::checkName($schema, $table, 'revision'), CheckPredicate::compare('revision', '>=', 0));
            $table->check(AuthTables::checkName($schema, $table, 'removed'), CheckPredicate::anyOf(
                CheckPredicate::compare('removed', '=', false),
                CheckPredicate::compare('enabled', '=', false),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function definePasskeyCredentials(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('account_id', 64)->collation($collation);
            $table->text('credential_id');
            $table->char('credential_id_hash', 64)->collation($collation)->unique();
            $table->text('credential_record')->nullable();
            $table->text('public_key');
            $table->bigInteger('sign_count');
            $table->json('transports')->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('last_used_at')->nullable();
            $table->bigInteger('revoked_at')->nullable();
            $table->bigInteger('revision')->default(0);
            $table->json('metadata')->nullable();
            $table->foreign('account_id')->on($this->tables->accounts())->onDelete('NO ACTION');
            $table->index(['account_id', 'revoked_at']);
            $table->check(AuthTables::checkName($schema, $table, 'sign_count'), CheckPredicate::compare('sign_count', '>=', 0));
            $table->check(AuthTables::checkName($schema, $table, 'revision'), CheckPredicate::compare('revision', '>=', 0));
            $table->check(AuthTables::checkName($schema, $table, 'last_used_at'), CheckPredicate::anyOf(
                CheckPredicate::isNull('last_used_at'),
                CheckPredicate::compareColumns('last_used_at', '>=', 'created_at'),
            ));
            $table->check(AuthTables::checkName($schema, $table, 'revoked_at'), CheckPredicate::anyOf(
                CheckPredicate::isNull('revoked_at'),
                CheckPredicate::compareColumns('revoked_at', '>=', 'created_at'),
            ));
        };
    }
}
