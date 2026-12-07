<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Migration\Migration;
use Infocyph\DBLayer\Migration\MigrationContext;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\SchemaManager;

final readonly class AuthOAuthEpicryptRevisionSchema implements Migration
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
        $schema->dropIfExists($this->tables->oauthAuthorizationCodeStates());
        $context->checkpoint();
    }

    #[\Override]
    public function id(): string
    {
        return '20260910000000_foundation_auth_oauth_epicrypt';
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Throwable
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     */
    #[\Override]
    public function up(SchemaManager $schema, MigrationContext $context): void
    {
        $table = $this->tables->oauthAuthorizationCodeStates();
        if (!$schema->hasTable($table)) {
            $schema->create($table, static function (Blueprint $table): void {
                $table->string('id', 64)->primary();
                $table->string('authorization_id', 64)->index();
                $table->bigInteger('expires_at')->index();
                $table->string('state_digest', 64);
                $table->bigInteger('consumed_at')->nullable()->index();
            });
        }
        $context->checkpoint();
    }
}
