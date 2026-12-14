<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Migration\MigrationContext;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\CheckPredicate;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * Target device, session and challenge persistence; not registered in the live installer.
 */
final readonly class AuthSessionSchema implements AuthTargetMigration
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
            $this->tables->devices() => $this->defineDevices($collation),
            $this->tables->sessions() => $this->defineSessions($schema, $collation),
            $this->tables->challenges() => $this->defineChallenges($schema, $collation),
        ];
    }

    /** @throws \Throwable */
    #[\Override]
    public function down(SchemaManager $schema, MigrationContext $context): void
    {
        foreach (array_reverse($this->tables->sessionSecurity()) as $table) {
            $schema->dropIfExists($table);
            $context->checkpoint();
        }
    }

    #[\Override]
    public function id(): string
    {
        return '20261214000003_foundation_auth_session_v2';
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
    private function defineChallenges(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('account_id', 64)->collation($collation);
            $table->string('purpose', 32)->collation($collation);
            $table->char('proof_digest', 64)->collation($collation);
            $table->bigInteger('security_epoch')->default(1);
            $table->string('session_id', 64)->collation($collation)->nullable();
            $table->string('required_assurance', 32)->collation($collation);
            $table->bigInteger('created_at');
            $table->bigInteger('expires_at');
            $table->bigInteger('consumed_at')->nullable();
            $table->json('metadata')->nullable();
            $table->foreign('account_id')->on($this->tables->accounts())->onDelete('NO ACTION');
            $table->foreign(['session_id', 'account_id'])->references(['id', 'account_id'])->on($this->tables->sessions())->onDelete('NO ACTION');
            $table->index('expires_at');
            $table->index(['account_id', 'purpose']);
            $table->check(AuthTables::checkName($schema, $table, 'epoch'), CheckPredicate::compare('security_epoch', '>', 0));
            $table->check(AuthTables::checkName($schema, $table, 'expiry'), CheckPredicate::compareColumns('expires_at', '>', 'created_at'));
            $table->check(AuthTables::checkName($schema, $table, 'consumed_time'), CheckPredicate::anyOf(
                CheckPredicate::isNull('consumed_at'),
                CheckPredicate::allOf(
                    CheckPredicate::compareColumns('consumed_at', '>=', 'created_at'),
                    CheckPredicate::compareColumns('consumed_at', '<', 'expires_at'),
                ),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineDevices(string $collation): \Closure
    {
        return function (Blueprint $table) use ($collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('account_id', 64)->collation($collation);
            $table->string('label', 255)->collation($collation)->nullable();
            $table->string('fingerprint', 255)->collation($collation)->nullable();
            $table->boolean('trusted')->default(false);
            $table->bigInteger('created_at');
            $table->bigInteger('last_seen_at')->nullable();
            $table->bigInteger('revoked_at')->nullable();
            $table->json('metadata')->nullable();
            $table->unique(['id', 'account_id']);
            $table->foreign('account_id')->on($this->tables->accounts())->onDelete('NO ACTION');
            $table->index(['account_id', 'revoked_at']);
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineSessions(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('account_id', 64)->collation($collation);
            $table->string('device_id', 64)->collation($collation)->nullable();
            $table->bigInteger('security_epoch')->default(1);
            $table->bigInteger('created_at');
            $table->bigInteger('last_seen_at');
            $table->bigInteger('expires_at');
            $table->bigInteger('recent_auth_at')->nullable();
            $table->string('assurance', 32)->collation($collation);
            $table->json('methods');
            $table->bigInteger('revoked_at')->nullable();
            $table->json('metadata')->nullable();
            $table->unique(['id', 'account_id']);
            $table->foreign('account_id')->on($this->tables->accounts())->onDelete('NO ACTION');
            $table->foreign(['device_id', 'account_id'])->references(['id', 'account_id'])->on($this->tables->devices())->onDelete('NO ACTION');
            $table->index(['account_id', 'revoked_at', 'expires_at']);
            $table->index('expires_at');
            $table->check(AuthTables::checkName($schema, $table, 'epoch'), CheckPredicate::compare('security_epoch', '>', 0));
            $table->check(AuthTables::checkName($schema, $table, 'expiry'), CheckPredicate::compareColumns('expires_at', '>', 'created_at'));
            $table->check(AuthTables::checkName($schema, $table, 'activity_time'), CheckPredicate::compareColumns('last_seen_at', '>=', 'created_at'));
            $table->check(AuthTables::checkName($schema, $table, 'revoked_time'), CheckPredicate::anyOf(
                CheckPredicate::isNull('revoked_at'),
                CheckPredicate::compareColumns('revoked_at', '>=', 'created_at'),
            ));
        };
    }
}
