<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Migration\Migration;
use Infocyph\DBLayer\Migration\MigrationContext;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\SchemaManager;

/** Durable family identity, independent of individual refresh-token rotations. */
final readonly class AuthOAuthRefreshFamilySchema implements Migration
{
    public function __construct(private AuthTables $tables) {}

    /** @throws \Throwable */
    #[\Override]
    public function down(SchemaManager $schema, MigrationContext $context): void
    {
        $schema->dropIfExists($this->tables->oauthRefreshFamilies());
        $context->checkpoint();
    }

    #[\Override]
    public function id(): string
    {
        return '20261210000000_foundation_auth_oauth_refresh_family';
    }

    /** @throws \Throwable */
    #[\Override]
    public function up(SchemaManager $schema, MigrationContext $context): void
    {
        $families = $this->tables->oauthRefreshFamilies();
        if (!$schema->hasTable($families)) {
            $schema->create($families, static function (Blueprint $table): void {
                $table->string('id', 64)->primary();
                $table->string('authorization_id', 64)->index();
                $table->bigInteger('expires_at')->index();
                $table->bigInteger('revision')->default(0);
                $table->bigInteger('revoked_at')->nullable();
            });
        }

        $connection = $schema->connection();
        $physicalFamilies = AuthTables::physicalName($connection, $families);
        $connection->statement(sprintf(
            'INSERT INTO %s (id, authorization_id, expires_at, revision, revoked_at) SELECT t.family_id, t.authorization_id, MAX(t.expires_at), 0, MIN(t.revoked_at) FROM %s t WHERE NOT EXISTS (SELECT 1 FROM %s f WHERE f.id = t.family_id) GROUP BY t.family_id, t.authorization_id',
            $physicalFamilies,
            AuthTables::physicalName($connection, $this->tables->oauthRefreshTokens()),
            $physicalFamilies,
        ));
        $context->checkpoint();
    }
}
