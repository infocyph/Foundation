<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Migration\MigrationContext;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\CheckPredicate;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * Target identity layout. Qualify in isolation before activating the new
 * Auth schema and its matching persistence contracts.
 */
final readonly class AuthIdentitySchema implements AuthTargetMigration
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
            $this->tables->users() => $this->defineUsers($schema, $collation),
            $this->tables->realms() => $this->defineRealms($schema, $collation),
            $this->tables->accounts() => $this->defineAccounts($schema, $collation),
            $this->tables->userAccounts() => $this->defineUserAccounts($collation),
            $this->tables->accountIdentifiers() => $this->defineIdentifiers($schema, $collation),
            $this->tables->accountPrimaryIdentifiers() => $this->definePrimaryIdentifiers($schema, $collation),
            $this->tables->accountCredentials() => $this->defineCredentials($collation),
        ];
    }

    /** @throws \Throwable */
    #[\Override]
    public function down(SchemaManager $schema, MigrationContext $context): void
    {
        foreach (array_reverse($this->tables->identity()) as $table) {
            $schema->dropIfExists($table);
            $context->checkpoint();
        }
    }

    #[\Override]
    public function id(): string
    {
        return '20261214000000_foundation_auth_identity_v2';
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
    private function defineAccounts(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('realm_id', 64)->collation($collation);
            $table->string('kind', 32)->collation($collation);
            $table->string('status', 32)->collation($collation);
            $table->bigInteger('security_epoch')->default(1);
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
            $table->bigInteger('deleted_at')->nullable();
            $table->json('metadata')->nullable();
            $table->unique(['id', 'realm_id']);
            $table->index(['realm_id', 'status']);
            $table->foreign('realm_id')->on($this->tables->realms())->onDelete('NO ACTION');
            $table->check(AuthTables::checkName($schema, $table, 'kind'), CheckPredicate::in('kind', ['human', 'service']));
            $table->check(AuthTables::checkName($schema, $table, 'status'), CheckPredicate::in('status', [
                'active', 'disabled', 'locked', 'suspended', 'pending_verification',
                'mfa_enrollment_required', 'password_change_required', 'deleted',
            ]));
            $table->check(AuthTables::checkName($schema, $table, 'epoch'), CheckPredicate::compare('security_epoch', '>', 0));
            $table->check(AuthTables::checkName($schema, $table, 'deleted_state'), CheckPredicate::anyOf(
                CheckPredicate::allOf(
                    CheckPredicate::compare('status', '=', 'deleted'),
                    CheckPredicate::isNull('deleted_at', true),
                    CheckPredicate::compareColumns('deleted_at', '>=', 'created_at'),
                ),
                CheckPredicate::allOf(CheckPredicate::compare('status', '<>', 'deleted'), CheckPredicate::isNull('deleted_at')),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineCredentials(string $collation): \Closure
    {
        return function (Blueprint $table) use ($collation): void {
            $table->string('account_id', 64)->collation($collation)->primary();
            $table->text('password_hash');
            $table->bigInteger('updated_at');
            $table->foreign('account_id')->on($this->tables->accounts())->onDelete('NO ACTION');
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineIdentifiers(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('account_id', 64)->collation($collation);
            $table->string('realm_id', 64)->collation($collation);
            $table->string('type', 32)->collation($collation);
            $table->string('identifier', 255);
            $table->binary('normalized_identifier', 1020);
            $table->integer('normalized_length');
            $table->bigInteger('verified_at')->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
            $table->unique(['realm_id', 'type', 'normalized_length', 'normalized_identifier']);
            $table->unique(['id', 'account_id']);
            $table->unique(['id', 'account_id', 'type']);
            $table->index(['account_id', 'type']);
            $table->foreign(['account_id', 'realm_id'])->references(['id', 'realm_id'])->on($this->tables->accounts())->onDelete('NO ACTION');
            $table->check(AuthTables::checkName($schema, $table, 'type'), CheckPredicate::in('type', ['email', 'phone', 'username']));
            $table->check(AuthTables::checkName($schema, $table, 'key_length'), CheckPredicate::allOf(
                CheckPredicate::compare('normalized_length', '>', 0),
                CheckPredicate::compare('normalized_length', '<=', 1020),
                CheckPredicate::byteLengthEquals('normalized_identifier', 'normalized_length'),
            ));
            $table->check(AuthTables::checkName($schema, $table, 'verified'), CheckPredicate::anyOf(
                CheckPredicate::isNull('verified_at'),
                CheckPredicate::compare('verified_at', '>', 0),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function definePrimaryIdentifiers(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('account_id', 64)->collation($collation);
            $table->string('purpose', 32)->collation($collation);
            $table->string('identifier_id', 64)->collation($collation);
            $table->string('identifier_type', 32)->collation($collation);
            $table->primary(['account_id', 'purpose']);
            $table->foreign(['identifier_id', 'account_id', 'identifier_type'])
                ->references(['id', 'account_id', 'type'])->on($this->tables->accountIdentifiers())->onDelete('NO ACTION');
            $table->check(AuthTables::checkName($schema, $table, 'purpose'), CheckPredicate::in('purpose', ['login', 'recovery_email', 'recovery_phone']));
            $table->check(AuthTables::checkName($schema, $table, 'recovery_type'), CheckPredicate::allOf(
                CheckPredicate::anyOf(CheckPredicate::compare('purpose', '<>', 'recovery_email'), CheckPredicate::compare('identifier_type', '=', 'email')),
                CheckPredicate::anyOf(CheckPredicate::compare('purpose', '<>', 'recovery_phone'), CheckPredicate::compare('identifier_type', '=', 'phone')),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineRealms(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('name', 255)->collation($collation)->unique();
            $table->string('status', 32)->collation($collation);
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
            $table->check(AuthTables::checkName($schema, $table, 'status'), CheckPredicate::in('status', ['active', 'disabled']));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineUserAccounts(string $collation): \Closure
    {
        return function (Blueprint $table) use ($collation): void {
            $table->string('user_id', 64)->collation($collation);
            $table->string('realm_id', 64)->collation($collation);
            $table->string('account_id', 64)->collation($collation)->unique();
            $table->bigInteger('created_at');
            $table->primary(['user_id', 'realm_id']);
            $table->foreign('user_id')->on($this->tables->users())->onDelete('NO ACTION');
            $table->foreign(['account_id', 'realm_id'])->references(['id', 'realm_id'])->on($this->tables->accounts())->onDelete('NO ACTION');
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineUsers(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('display_name', 255)->nullable();
            $table->string('status', 32)->collation($collation);
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
            $table->bigInteger('deleted_at')->nullable();
            $table->json('metadata')->nullable();
            $table->check(AuthTables::checkName($schema, $table, 'status'), CheckPredicate::in('status', ['active', 'disabled', 'deleted']));
            $table->check(AuthTables::checkName($schema, $table, 'deleted_state'), CheckPredicate::anyOf(
                CheckPredicate::allOf(
                    CheckPredicate::compare('status', '=', 'deleted'),
                    CheckPredicate::isNull('deleted_at', true),
                    CheckPredicate::compareColumns('deleted_at', '>=', 'created_at'),
                ),
                CheckPredicate::allOf(CheckPredicate::compare('status', '<>', 'deleted'), CheckPredicate::isNull('deleted_at')),
            ));
        };
    }
}
