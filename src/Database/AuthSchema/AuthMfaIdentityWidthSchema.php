<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Migration\Migration;
use Infocyph\DBLayer\Migration\MigrationContext;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\SchemaManager;

/** Widen persisted MFA identities without rewriting recovery codes or revisions. */
final readonly class AuthMfaIdentityWidthSchema implements Migration
{
    public function __construct(private AuthTables $tables) {}

    /** @throws \Infocyph\DBLayer\Exceptions\MigrationException */
    #[\Override]
    public function down(SchemaManager $schema, MigrationContext $context): void
    {
        // Narrowing could truncate existing recovery identities.
        unset($schema);
        $context->checkpoint();
    }

    #[\Override]
    public function id(): string
    {
        return '20261207000000_foundation_auth_mfa_identity_width';
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     * @throws \LogicException
     * @throws \Throwable
     */
    #[\Override]
    public function up(SchemaManager $schema, MigrationContext $context): void
    {
        // SQLite does not enforce VARCHAR lengths and cannot ALTER COLUMN.
        if ($schema->connection()->getDriverName() !== 'sqlite') {
            $schema->table($this->tables->mfaFactors(), static function (Blueprint $table): void {
                $table->string('id', 128)->change();
            });
        }
        $context->checkpoint();
    }
}
