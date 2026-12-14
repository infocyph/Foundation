<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Migration\MigrationContext;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\CheckPredicate;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * Target operational security state; not registered in the live installer.
 */
final readonly class AuthOperationalSecuritySchema implements AuthTargetMigration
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
            $this->tables->impersonations() => $this->defineImpersonations($schema, $collation),
            $this->tables->lockouts() => $this->defineLockouts($collation),
            $this->tables->lockoutBudgets() => $this->defineLockoutBudgets($schema, $collation),
            $this->tables->auditEvents() => $this->defineAuditEvents($collation),
        ];
    }

    /** @throws \Throwable */
    #[\Override]
    public function down(SchemaManager $schema, MigrationContext $context): void
    {
        foreach (array_reverse($this->tables->operationalSecurity()) as $table) {
            $schema->dropIfExists($table);
            $context->checkpoint();
        }
    }

    #[\Override]
    public function id(): string
    {
        return '20261214000007_foundation_auth_operational_security_v2';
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
    private function defineAuditEvents(string $collation): \Closure
    {
        return function (Blueprint $table) use ($collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('type', 255)->collation($collation);
            $table->string('severity', 32)->collation($collation);
            $table->string('account_id', 64)->collation($collation)->nullable();
            $table->string('actor_id', 64)->collation($collation)->nullable();
            $table->string('scope_id', 64)->collation($collation)->nullable();
            $table->string('realm_id', 64)->collation($collation)->nullable();
            $table->string('session_id', 64)->collation($collation)->nullable();
            $table->string('device_id', 64)->collation($collation)->nullable();
            $table->string('correlation_id', 64)->collation($collation)->nullable();
            $table->bigInteger('occurred_at');
            $table->json('metadata')->nullable();
            $table->index(['account_id', 'occurred_at']);
            $table->index(['type', 'occurred_at']);
            $table->index('occurred_at');
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineImpersonations(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('actor_account_id', 64)->collation($collation);
            $table->string('actor_session_id', 64)->collation($collation);
            $table->string('target_account_id', 64)->collation($collation);
            $table->string('scope_id', 64)->collation($collation);
            $table->bigInteger('actor_epoch');
            $table->bigInteger('target_epoch');
            $table->text('reason');
            $table->bigInteger('created_at');
            $table->bigInteger('expires_at');
            $table->bigInteger('consumed_at')->nullable();
            $table->bigInteger('revoked_at')->nullable();
            $table->foreign(['actor_session_id', 'actor_account_id'])->references(['id', 'account_id'])->on($this->tables->sessions())->onDelete('NO ACTION');
            $table->foreign(['scope_id', 'target_account_id'])->references(['scope_id', 'account_id'])->on($this->tables->scopeMemberships())->onDelete('NO ACTION');
            $table->foreign(['scope_id', 'actor_account_id'])->references(['scope_id', 'account_id'])->on($this->tables->scopeMemberships())->onDelete('NO ACTION');
            $table->index(['actor_account_id', 'expires_at']);
            $table->index(['target_account_id', 'expires_at']);
            $table->check(AuthTables::checkName($schema, $table, 'actor'), CheckPredicate::compareColumns('actor_account_id', '<>', 'target_account_id'));
            $table->check(AuthTables::checkName($schema, $table, 'expiry'), CheckPredicate::compareColumns('expires_at', '>', 'created_at'));
            $table->check(AuthTables::checkName($schema, $table, 'consumed_time'), CheckPredicate::anyOf(
                CheckPredicate::isNull('consumed_at'),
                CheckPredicate::allOf(
                    CheckPredicate::compareColumns('consumed_at', '>=', 'created_at'),
                    CheckPredicate::compareColumns('consumed_at', '<', 'expires_at'),
                ),
            ));
            $table->check(AuthTables::checkName($schema, $table, 'revoked_time'), CheckPredicate::anyOf(
                CheckPredicate::isNull('revoked_at'),
                CheckPredicate::compareColumns('revoked_at', '>=', 'created_at'),
            ));
            $table->check(AuthTables::checkName($schema, $table, 'epoch'), CheckPredicate::allOf(
                CheckPredicate::compare('actor_epoch', '>', 0),
                CheckPredicate::compare('target_epoch', '>', 0),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineLockoutBudgets(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('account_id', 64)->collation($collation)->primary();
            $table->bigInteger('login_count')->default(0);
            $table->bigInteger('login_until')->nullable();
            $table->bigInteger('mfa_count')->default(0);
            $table->bigInteger('mfa_until')->nullable();
            $table->bigInteger('passkey_count')->default(0);
            $table->bigInteger('passkey_until')->nullable();
            $table->bigInteger('expires_at')->default(0);
            $table->foreign('account_id')->on($this->tables->accounts())->onDelete('NO ACTION');
            $table->index('expires_at');
            $table->check(AuthTables::checkName($schema, $table, 'login_count'), CheckPredicate::compare('login_count', '>=', 0));
            $table->check(AuthTables::checkName($schema, $table, 'mfa_count'), CheckPredicate::compare('mfa_count', '>=', 0));
            $table->check(AuthTables::checkName($schema, $table, 'passkey_count'), CheckPredicate::compare('passkey_count', '>=', 0));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineLockouts(string $collation): \Closure
    {
        return function (Blueprint $table) use ($collation): void {
            $table->string('account_id', 64)->collation($collation)->primary();
            $table->string('reason', 255)->collation($collation);
            $table->bigInteger('until_at')->nullable();
            $table->foreign('account_id')->on($this->tables->accounts())->onDelete('NO ACTION');
            $table->index('until_at');
        };
    }
}
