<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Migration\MigrationContext;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\CheckPredicate;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * Target durable token family state; not registered in the live installer.
 */
final readonly class AuthTokenFamilySchema implements AuthTargetMigration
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
            $this->tables->tokenFamilies() => $this->defineTokenFamilies($schema, $collation),
            $this->tables->rememberTokens() => $this->defineRememberTokens($schema, $collation),
            $this->tables->refreshTokens() => $this->defineRefreshTokens($schema, $collation),
        ];
    }

    /** @throws \Throwable */
    #[\Override]
    public function down(SchemaManager $schema, MigrationContext $context): void
    {
        foreach (array_reverse($this->tables->tokenSecurity()) as $table) {
            $schema->dropIfExists($table);
            $context->checkpoint();
        }
    }

    #[\Override]
    public function id(): string
    {
        return '20261214000005_foundation_auth_token_family_v2';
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
    private function defineRefreshTokens(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('account_id', 64)->collation($collation);
            $table->string('family_id', 64)->collation($collation);
            $table->string('kind', 32)->collation($collation)->default('refresh');
            $table->string('device_id', 64)->collation($collation)->nullable();
            $table->bigInteger('security_epoch')->default(1);
            $table->char('token_hash', 64)->collation($collation)->unique();
            $table->string('client_id', 255)->collation($collation)->nullable();
            $table->bigInteger('issued_at');
            $table->bigInteger('expires_at');
            $table->bigInteger('rotated_at')->nullable();
            $table->bigInteger('revoked_at')->nullable();
            $table->json('metadata')->nullable();
            $table->foreign(['family_id', 'account_id', 'kind'])->references(['id', 'account_id', 'kind'])->on($this->tables->tokenFamilies())->onDelete('NO ACTION');
            $table->foreign(['device_id', 'account_id'])->references(['id', 'account_id'])->on($this->tables->devices())->onDelete('NO ACTION');
            $table->index(['family_id', 'account_id']);
            $table->index(['account_id', 'expires_at']);
            $table->index('expires_at');
            $table->check(AuthTables::checkName($schema, $table, 'kind'), CheckPredicate::compare('kind', '=', 'refresh'));
            $table->check(AuthTables::checkName($schema, $table, 'epoch'), CheckPredicate::compare('security_epoch', '>', 0));
            $table->check(AuthTables::checkName($schema, $table, 'expiry'), CheckPredicate::compareColumns('expires_at', '>', 'issued_at'));
            $table->check(AuthTables::checkName($schema, $table, 'rotated_time'), CheckPredicate::anyOf(
                CheckPredicate::isNull('rotated_at'),
                CheckPredicate::compareColumns('rotated_at', '>=', 'issued_at'),
            ));
            $table->check(AuthTables::checkName($schema, $table, 'revoked_time'), CheckPredicate::anyOf(
                CheckPredicate::isNull('revoked_at'),
                CheckPredicate::compareColumns('revoked_at', '>=', 'issued_at'),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineRememberTokens(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('account_id', 64)->collation($collation);
            $table->string('family_id', 64)->collation($collation);
            $table->string('kind', 32)->collation($collation)->default('remember');
            $table->string('device_id', 64)->collation($collation);
            $table->bigInteger('security_epoch')->default(1);
            $table->string('selector', 255)->collation($collation)->unique();
            $table->text('verifier_hash');
            $table->bigInteger('last_used_at')->nullable();
            $table->bigInteger('issued_at');
            $table->bigInteger('expires_at');
            $table->bigInteger('rotated_at')->nullable();
            $table->bigInteger('revoked_at')->nullable();
            $table->json('metadata')->nullable();
            $table->foreign(['family_id', 'account_id', 'kind'])->references(['id', 'account_id', 'kind'])->on($this->tables->tokenFamilies())->onDelete('NO ACTION');
            $table->foreign(['device_id', 'account_id'])->references(['id', 'account_id'])->on($this->tables->devices())->onDelete('NO ACTION');
            $table->index(['family_id', 'account_id']);
            $table->index(['account_id', 'expires_at']);
            $table->index('expires_at');
            $table->check(AuthTables::checkName($schema, $table, 'kind'), CheckPredicate::compare('kind', '=', 'remember'));
            $table->check(AuthTables::checkName($schema, $table, 'epoch'), CheckPredicate::compare('security_epoch', '>', 0));
            $table->check(AuthTables::checkName($schema, $table, 'expiry'), CheckPredicate::compareColumns('expires_at', '>', 'issued_at'));
            $table->check(AuthTables::checkName($schema, $table, 'rotated_time'), CheckPredicate::anyOf(
                CheckPredicate::isNull('rotated_at'),
                CheckPredicate::compareColumns('rotated_at', '>=', 'issued_at'),
            ));
            $table->check(AuthTables::checkName($schema, $table, 'revoked_time'), CheckPredicate::anyOf(
                CheckPredicate::isNull('revoked_at'),
                CheckPredicate::compareColumns('revoked_at', '>=', 'issued_at'),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineTokenFamilies(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('account_id', 64)->collation($collation);
            $table->string('family_key', 64)->collation($collation);
            $table->string('kind', 32)->collation($collation);
            $table->bigInteger('security_epoch')->default(1);
            $table->bigInteger('created_at');
            $table->bigInteger('revoked_at')->nullable();
            $table->unique(['id', 'account_id', 'kind']);
            $table->unique(['account_id', 'family_key', 'kind']);
            $table->foreign('account_id')->on($this->tables->accounts())->onDelete('NO ACTION');
            $table->check(AuthTables::checkName($schema, $table, 'kind'), CheckPredicate::in('kind', ['remember', 'refresh']));
            $table->check(AuthTables::checkName($schema, $table, 'epoch'), CheckPredicate::compare('security_epoch', '>', 0));
            $table->check(AuthTables::checkName($schema, $table, 'revoked_time'), CheckPredicate::anyOf(
                CheckPredicate::isNull('revoked_at'),
                CheckPredicate::compareColumns('revoked_at', '>=', 'created_at'),
            ));
        };
    }
}
