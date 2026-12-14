<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Migration\MigrationContext;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\CheckPredicate;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * Target optional personal access token persistence, staged separately from core auth.
 */
final readonly class AuthPersonalAccessV2Schema implements AuthTargetMigration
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
            $this->tables->personalAccessTokenSubjects() => $this->defineSubjects($schema, $collation),
            $this->tables->personalAccessTokens() => $this->defineTokens($schema, $collation),
        ];
    }

    /** @throws \Throwable */
    #[\Override]
    public function down(SchemaManager $schema, MigrationContext $context): void
    {
        foreach (array_reverse($this->tables->personalAccess()) as $table) {
            $schema->dropIfExists($table);
            $context->checkpoint();
        }
    }

    #[\Override]
    public function id(): string
    {
        return '20261214000008_foundation_auth_personal_access_v2';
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
    private function defineSubjects(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->char('subject_hash', 64)->collation($collation)->primary();
            $table->string('account_id', 64)->collation($collation)->unique();
            $table->bigInteger('revision')->default(0);
            $table->unique(['subject_hash', 'account_id']);
            $table->foreign('account_id')->on($this->tables->accounts())->onDelete('NO ACTION');
            $table->check(AuthTables::checkName($schema, $table, 'revision'), CheckPredicate::compare('revision', '>=', 0));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineTokens(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('token_id', 128)->collation($collation)->primary();
            $table->char('subject_hash', 64)->collation($collation);
            $table->string('account_id', 64)->collation($collation);
            $table->bigInteger('security_epoch')->default(1);
            $table->string('name', 255)->collation($collation);
            $table->json('abilities');
            $table->bigInteger('created_at');
            $table->bigInteger('expires_at')->nullable();
            $table->bigInteger('revoked_at')->nullable();
            $table->bigInteger('last_used_at')->nullable();
            $table->foreign(['subject_hash', 'account_id'])->references(['subject_hash', 'account_id'])->on($this->tables->personalAccessTokenSubjects())->onDelete('NO ACTION');
            $table->index(['subject_hash', 'revoked_at']);
            $table->index('expires_at');
            $table->check(AuthTables::checkName($schema, $table, 'epoch'), CheckPredicate::compare('security_epoch', '>', 0));
            $table->check(AuthTables::checkName($schema, $table, 'expires_at'), CheckPredicate::anyOf(
                CheckPredicate::isNull('expires_at'),
                CheckPredicate::compareColumns('expires_at', '>', 'created_at'),
            ));
            $table->check(AuthTables::checkName($schema, $table, 'revoked_at'), CheckPredicate::anyOf(
                CheckPredicate::isNull('revoked_at'),
                CheckPredicate::compareColumns('revoked_at', '>=', 'created_at'),
            ));
            $table->check(AuthTables::checkName($schema, $table, 'last_used_at'), CheckPredicate::anyOf(
                CheckPredicate::isNull('last_used_at'),
                CheckPredicate::compareColumns('last_used_at', '>=', 'created_at'),
            ));
        };
    }
}
