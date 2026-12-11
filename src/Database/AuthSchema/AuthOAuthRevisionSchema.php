<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Migration\Migration;
use Infocyph\DBLayer\Migration\MigrationContext;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\SchemaManager;

final readonly class AuthOAuthRevisionSchema implements Migration
{
    public function __construct(private AuthTables $tables) {}

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     */
    #[\Override]
    public function down(SchemaManager $schema, MigrationContext $context): void
    {
        foreach (array_reverse($this->tables->oauth()) as $table) {
            $schema->dropIfExists($table);
            $context->checkpoint();
        }
    }

    #[\Override]
    public function id(): string
    {
        return '20261210010000_foundation_auth_oauth_current';
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    #[\Override]
    public function up(SchemaManager $schema, MigrationContext $context): void
    {
        $this->createClients($schema);
        $this->createRedirectsAndScopes($schema);
        $this->createAuthorizations($schema);
        $this->createConsents($schema);
        $this->createRefreshTokens($schema);
        $this->createProtocolState($schema);
        $context->checkpoint();
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function createAuthorizations(SchemaManager $schema): void
    {
        $schema->create($this->tables->oauthAuthorizations(), static function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('client_id', 64)->index();
            $table->string('account_id', 64)->index();
            $table->bigInteger('security_epoch')->default(0);
            $table->json('scopes');
            $table->json('audiences');
            $table->bigInteger('created_at');
            $table->bigInteger('expires_at')->index();
            $table->bigInteger('revoked_at')->nullable()->index();
            $table->json('metadata')->nullable();
        });
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function createClients(SchemaManager $schema): void
    {
        $schema->create($this->tables->oauthClients(), static function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('client_id', 128)->unique();
            $table->string('client_type', 32)->index();
            $table->string('auth_method', 64);
            $table->text('secret_hash')->nullable();
            $table->json('grants');
            $table->json('audiences');
            $table->boolean('enabled');
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
            $table->bigInteger('disabled_at')->nullable()->index();
            $table->json('metadata')->nullable();
        });
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function createConsents(SchemaManager $schema): void
    {
        $schema->create($this->tables->oauthConsents(), static function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('account_id', 64)->index();
            $table->string('client_id', 64)->index();
            $table->string('scope_fingerprint', 64);
            $table->json('scopes');
            $table->json('audiences');
            $table->bigInteger('granted_at');
            $table->bigInteger('revoked_at')->nullable()->index();
            $table->json('metadata')->nullable();
            $table->unique(['account_id', 'client_id', 'scope_fingerprint']);
        });
    }

    /** @throws \Throwable */
    private function createProtocolState(SchemaManager $schema): void
    {
        $schema->create($this->tables->oauthAuthorizationCodeStates(), static function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('authorization_id', 64)->index();
            $table->bigInteger('expires_at')->index();
            $table->string('state_digest', 64);
            $table->bigInteger('consumed_at')->nullable()->index();
        });
        $schema->create($this->tables->oauthAccessStatuses(), static function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->text('issuer');
            $table->string('token_id', 128)->index();
            $table->string('subject', 255)->index();
            $table->string('client_id', 128)->index();
            $table->string('authorization_id', 255)->nullable()->index();
            $table->bigInteger('expires_at')->index();
            $table->bigInteger('revoked_at')->nullable()->index();
        });
        $schema->create($this->tables->oauthReplayStates(), static function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('namespace_hash', 64)->index();
            $table->string('token_id', 128);
            $table->bigInteger('expires_at')->index();
        });
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function createRedirectsAndScopes(SchemaManager $schema): void
    {
        $schema->create($this->tables->oauthRedirectUris(), static function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('client_id', 64)->index();
            $table->string('redirect_uri_hash', 64);
            $table->text('redirect_uri');
            $table->bigInteger('created_at');
            $table->unique(['client_id', 'redirect_uri_hash']);
        });
        $schema->create($this->tables->oauthClientScopes(), static function (Blueprint $table): void {
            $table->string('client_id', 64);
            $table->string('scope', 191)->index();
            $table->bigInteger('created_at');
            $table->unique(['client_id', 'scope']);
        });
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function createRefreshTokens(SchemaManager $schema): void
    {
        $schema->create($this->tables->oauthRefreshTokens(), static function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('token_hash', 64)->unique();
            $table->string('family_id', 64)->index();
            $table->string('client_id', 64)->index();
            $table->string('account_id', 64)->nullable()->index();
            $table->string('device_id', 64)->nullable();
            $table->string('authorization_id', 64)->index();
            $table->json('scopes');
            $table->json('audiences');
            $table->bigInteger('issued_at');
            $table->bigInteger('expires_at')->index();
            $table->bigInteger('rotated_at')->nullable();
            $table->bigInteger('revoked_at')->nullable()->index();
            $table->bigInteger('idle_expires_at')->nullable()->index();
            $table->string('dpop_jkt', 64)->nullable()->index();
            $table->json('metadata')->nullable();
        });
        $schema->create($this->tables->oauthRefreshFamilies(), static function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('authorization_id', 64)->index();
            $table->bigInteger('expires_at')->index();
            $table->bigInteger('revision')->default(0);
            $table->bigInteger('revoked_at')->nullable();
        });
    }
}
