<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Migration\MigrationContext;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\CheckPredicate;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * Target optional OAuth registration and grant persistence.
 */
final readonly class AuthOAuthGrantV2Schema implements AuthTargetMigration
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
            $this->tables->oauthClients() => $this->defineOAuthClients($schema, $collation),
            $this->tables->oauthRedirectUris() => $this->defineOAuthRedirectUris($collation),
            $this->tables->oauthClientScopes() => $this->defineOAuthClientScopes($collation),
            $this->tables->oauthAuthorizations() => $this->defineOAuthAuthorizations($schema, $collation),
            $this->tables->oauthConsents() => $this->defineOAuthConsents($schema, $collation),
        ];
    }

    /** @throws \Throwable */
    #[\Override]
    public function down(SchemaManager $schema, MigrationContext $context): void
    {
        foreach (array_reverse($this->tables->oauthGrantV2()) as $table) {
            $schema->dropIfExists($table);
            $context->checkpoint();
        }
    }

    #[\Override]
    public function id(): string
    {
        return '20261214000009_foundation_auth_oauth_grant_v2';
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
    private function defineOAuthAuthorizations(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('client_id', 64)->collation($collation);
            $table->string('account_id', 64)->collation($collation);
            $table->string('realm_id', 64)->collation($collation);
            $table->bigInteger('security_epoch')->default(1);
            $table->json('scopes');
            $table->json('audiences');
            $table->bigInteger('created_at');
            $table->bigInteger('expires_at');
            $table->bigInteger('revoked_at')->nullable();
            $table->json('metadata')->nullable();
            $table->unique(['id', 'client_id', 'account_id']);
            $table->foreign(['client_id', 'realm_id'])->references(['id', 'realm_id'])->on($this->tables->oauthClients())->onDelete('NO ACTION');
            $table->foreign(['account_id', 'realm_id'])->references(['id', 'realm_id'])->on($this->tables->accounts())->onDelete('NO ACTION');
            $table->index(['account_id', 'client_id']);
            $table->index('expires_at');
            $table->check(AuthTables::checkName($schema, $table, 'epoch'), CheckPredicate::compare('security_epoch', '>', 0));
            $table->check(AuthTables::checkName($schema, $table, 'expiry'), CheckPredicate::compareColumns('expires_at', '>', 'created_at'));
            $table->check(AuthTables::checkName($schema, $table, 'revoked_at'), CheckPredicate::anyOf(
                CheckPredicate::isNull('revoked_at'),
                CheckPredicate::compareColumns('revoked_at', '>=', 'created_at'),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineOAuthClients(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('realm_id', 64)->collation($collation);
            $table->string('client_id', 128)->collation($collation)->unique();
            $table->string('client_type', 32)->collation($collation);
            $table->string('auth_method', 255)->collation($collation);
            $table->text('secret_hash')->nullable();
            $table->json('grants');
            $table->json('audiences');
            $table->boolean('enabled')->default(true);
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
            $table->bigInteger('disabled_at')->nullable();
            $table->json('metadata')->nullable();
            $table->unique(['id', 'realm_id']);
            $table->foreign('realm_id')->on($this->tables->realms())->onDelete('NO ACTION');
            $table->check(AuthTables::checkName($schema, $table, 'disabled_at'), CheckPredicate::anyOf(
                CheckPredicate::isNull('disabled_at'),
                CheckPredicate::compareColumns('disabled_at', '>=', 'created_at'),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineOAuthClientScopes(string $collation): \Closure
    {
        return function (Blueprint $table) use ($collation): void {
            $table->string('client_id', 64)->collation($collation);
            $table->string('scope', 191)->collation($collation);
            $table->bigInteger('created_at');
            $table->primary(['client_id', 'scope']);
            $table->foreign('client_id')->on($this->tables->oauthClients())->onDelete('NO ACTION');
            $table->index(['scope', 'client_id']);
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineOAuthConsents(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('account_id', 64)->collation($collation);
            $table->string('client_id', 64)->collation($collation);
            $table->string('realm_id', 64)->collation($collation);
            $table->char('scope_fingerprint', 64)->collation($collation);
            $table->json('scopes');
            $table->json('audiences');
            $table->bigInteger('granted_at');
            $table->bigInteger('revoked_at')->nullable();
            $table->json('metadata')->nullable();
            $table->unique(['account_id', 'client_id', 'scope_fingerprint']);
            $table->foreign(['client_id', 'realm_id'])->references(['id', 'realm_id'])->on($this->tables->oauthClients())->onDelete('NO ACTION');
            $table->foreign(['account_id', 'realm_id'])->references(['id', 'realm_id'])->on($this->tables->accounts())->onDelete('NO ACTION');
            $table->index(['client_id', 'account_id']);
            $table->check(AuthTables::checkName($schema, $table, 'revoked_at'), CheckPredicate::anyOf(
                CheckPredicate::isNull('revoked_at'),
                CheckPredicate::compareColumns('revoked_at', '>=', 'granted_at'),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineOAuthRedirectUris(string $collation): \Closure
    {
        return function (Blueprint $table) use ($collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('client_id', 64)->collation($collation);
            $table->char('redirect_uri_hash', 64)->collation($collation);
            $table->text('redirect_uri');
            $table->bigInteger('created_at');
            $table->unique(['client_id', 'redirect_uri_hash']);
            $table->foreign('client_id')->on($this->tables->oauthClients())->onDelete('NO ACTION');
        };
    }
}
