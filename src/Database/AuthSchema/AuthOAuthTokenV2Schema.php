<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Migration\MigrationContext;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\CheckPredicate;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * Target optional OAuth code, token and replay persistence.
 */
final readonly class AuthOAuthTokenV2Schema implements AuthTargetMigration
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
            $this->tables->oauthAuthorizationCodeStates() => $this->defineOAuthAuthorizationCodeStates($schema, $collation),
            $this->tables->oauthRefreshFamilies() => $this->defineOAuthRefreshFamilies($schema, $collation),
            $this->tables->oauthRefreshTokens() => $this->defineOAuthRefreshTokens($schema, $collation),
            $this->tables->oauthAccessStatuses() => $this->defineOAuthAccessStatuses($collation),
            $this->tables->oauthReplayStates() => $this->defineOAuthReplayStates($collation),
        ];
    }

    /** @throws \Throwable */
    #[\Override]
    public function down(SchemaManager $schema, MigrationContext $context): void
    {
        foreach (array_reverse($this->tables->oauthTokenV2()) as $table) {
            $schema->dropIfExists($table);
            $context->checkpoint();
        }
    }

    #[\Override]
    public function id(): string
    {
        return '20261214000010_foundation_auth_oauth_token_v2';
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
    private function defineOAuthAccessStatuses(string $collation): \Closure
    {
        return function (Blueprint $table) use ($collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->text('issuer');
            $table->string('token_id', 128)->collation($collation);
            $table->string('subject', 255)->collation($collation);
            $table->string('client_id', 128)->collation($collation);
            $table->string('authorization_id', 64)->collation($collation)->nullable();
            $table->bigInteger('expires_at');
            $table->bigInteger('revoked_at')->nullable();
            $table->foreign('authorization_id')->on($this->tables->oauthAuthorizations())->onDelete('NO ACTION');
            $table->index('expires_at');
            $table->index(['subject', 'client_id']);
            $table->index('authorization_id');
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineOAuthAuthorizationCodeStates(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('authorization_id', 64)->collation($collation);
            $table->bigInteger('expires_at');
            $table->char('state_digest', 64)->collation($collation);
            $table->bigInteger('consumed_at')->nullable();
            $table->foreign('authorization_id')->on($this->tables->oauthAuthorizations())->onDelete('NO ACTION');
            $table->index('expires_at');
            $table->index('authorization_id');
            $table->check(AuthTables::checkName($schema, $table, 'consumed_time'), CheckPredicate::anyOf(
                CheckPredicate::isNull('consumed_at'),
                CheckPredicate::compareColumns('consumed_at', '<', 'expires_at'),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineOAuthRefreshFamilies(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->string('authorization_id', 64)->collation($collation);
            $table->bigInteger('expires_at');
            $table->bigInteger('revision')->default(0);
            $table->bigInteger('revoked_at')->nullable();
            $table->unique(['id', 'authorization_id']);
            $table->foreign('authorization_id')->on($this->tables->oauthAuthorizations())->onDelete('NO ACTION');
            $table->index('authorization_id');
            $table->index('expires_at');
            $table->check(AuthTables::checkName($schema, $table, 'revision'), CheckPredicate::compare('revision', '>=', 0));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineOAuthRefreshTokens(SchemaManager $schema, string $collation): \Closure
    {
        return function (Blueprint $table) use ($schema, $collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->char('token_hash', 64)->collation($collation)->unique();
            $table->string('family_id', 64)->collation($collation);
            $table->string('client_id', 64)->collation($collation);
            $table->string('account_id', 64)->collation($collation);
            $table->string('device_id', 64)->collation($collation)->nullable();
            $table->string('authorization_id', 64)->collation($collation);
            $table->json('scopes');
            $table->json('audiences');
            $table->bigInteger('issued_at');
            $table->bigInteger('expires_at');
            $table->bigInteger('rotated_at')->nullable();
            $table->bigInteger('revoked_at')->nullable();
            $table->bigInteger('idle_expires_at')->nullable();
            $table->char('dpop_jkt', 64)->collation($collation)->nullable();
            $table->json('metadata')->nullable();
            $table->foreign(['family_id', 'authorization_id'])->references(['id', 'authorization_id'])->on($this->tables->oauthRefreshFamilies())->onDelete('NO ACTION');
            $table->foreign(['authorization_id', 'client_id', 'account_id'])->references(['id', 'client_id', 'account_id'])->on($this->tables->oauthAuthorizations())->onDelete('NO ACTION');
            $table->foreign(['device_id', 'account_id'])->references(['id', 'account_id'])->on($this->tables->devices())->onDelete('NO ACTION');
            $table->index('family_id');
            $table->index('expires_at');
            $table->check(AuthTables::checkName($schema, $table, 'expiry'), CheckPredicate::compareColumns('expires_at', '>', 'issued_at'));
            $table->check(AuthTables::checkName($schema, $table, 'rotated_at'), CheckPredicate::anyOf(
                CheckPredicate::isNull('rotated_at'),
                CheckPredicate::compareColumns('rotated_at', '>=', 'issued_at'),
            ));
            $table->check(AuthTables::checkName($schema, $table, 'revoked_at'), CheckPredicate::anyOf(
                CheckPredicate::isNull('revoked_at'),
                CheckPredicate::compareColumns('revoked_at', '>=', 'issued_at'),
            ));
        };
    }

    /** @return \Closure(Blueprint): void */
    private function defineOAuthReplayStates(string $collation): \Closure
    {
        return function (Blueprint $table) use ($collation): void {
            $table->string('id', 64)->collation($collation)->primary();
            $table->char('namespace_hash', 64)->collation($collation);
            $table->string('token_id', 128)->collation($collation);
            $table->bigInteger('expires_at');
            $table->unique(['namespace_hash', 'token_id']);
            $table->index('expires_at');
        };
    }
}
