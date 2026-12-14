<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Migration\MigrationContext;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\CheckPredicate;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * Target destination-bound recovery state; not registered in the live installer.
 */
final readonly class AuthRecoverySchema implements AuthTargetMigration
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
            $this->tables->passwordResets() => $this->definePasswordResets($schema, $collation),
            $this->tables->emailVerifications() => $this->defineEmailVerifications($schema, $collation),
        ];
    }

    /** @throws \Throwable */
    #[\Override]
    public function down(SchemaManager $schema, MigrationContext $context): void
    {
        foreach (array_reverse($this->tables->recoverySecurity()) as $table) {
            $schema->dropIfExists($table);
            $context->checkpoint();
        }
    }

    #[\Override]
    public function id(): string
    {
        return '20261214000004_foundation_auth_recovery_v2';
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
    private function defineEmailVerifications(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('account_id', 64)->collation($collation);
            $table->string('identifier_id', 64)->collation($collation);
            $table->string('email', 255)->collation($collation);
            $table->bigInteger('security_epoch')->default(1);
            $table->bigInteger('requested_at');
            $table->bigInteger('expires_at');
            $table->bigInteger('consumed_at')->nullable();
            $table->json('context')->nullable();
            $table->foreign(['identifier_id', 'account_id'])->references(['id', 'account_id'])->on($this->tables->accountIdentifiers())->onDelete('NO ACTION');
            $table->index('account_id');
            $table->index('expires_at');
            $table->check(AuthTables::checkName($schema, $table, 'epoch'), CheckPredicate::compare('security_epoch', '>', 0));
            $table->check(AuthTables::checkName($schema, $table, 'expiry'), CheckPredicate::compareColumns('expires_at', '>', 'requested_at'));
            $table->check(AuthTables::checkName($schema, $table, 'consumed_time'), CheckPredicate::anyOf(
                CheckPredicate::isNull('consumed_at'),
                CheckPredicate::allOf(
                    CheckPredicate::compareColumns('consumed_at', '>=', 'requested_at'),
                    CheckPredicate::compareColumns('consumed_at', '<', 'expires_at'),
                ),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function definePasswordResets(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('account_id', 64)->collation($collation);
            $table->string('identifier_id', 64)->collation($collation);
            $table->bigInteger('security_epoch')->default(1);
            $table->bigInteger('requested_at');
            $table->bigInteger('expires_at');
            $table->bigInteger('consumed_at')->nullable();
            $table->json('context')->nullable();
            $table->foreign(['identifier_id', 'account_id'])->references(['id', 'account_id'])->on($this->tables->accountIdentifiers())->onDelete('NO ACTION');
            $table->index('account_id');
            $table->index('expires_at');
            $table->check(AuthTables::checkName($schema, $table, 'epoch'), CheckPredicate::compare('security_epoch', '>', 0));
            $table->check(AuthTables::checkName($schema, $table, 'expiry'), CheckPredicate::compareColumns('expires_at', '>', 'requested_at'));
            $table->check(AuthTables::checkName($schema, $table, 'consumed_time'), CheckPredicate::anyOf(
                CheckPredicate::isNull('consumed_at'),
                CheckPredicate::allOf(
                    CheckPredicate::compareColumns('consumed_at', '>=', 'requested_at'),
                    CheckPredicate::compareColumns('consumed_at', '<', 'expires_at'),
                ),
            ));
        };
    }
}
