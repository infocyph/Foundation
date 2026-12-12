<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Migration\Migration;
use Infocyph\DBLayer\Migration\MigrationContext;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\SchemaManager;

final readonly class AuthLockoutBudgetSchema implements Migration
{
    public function __construct(private AuthTables $tables) {}

    /** @throws \Throwable */
    #[\Override]
    public function down(SchemaManager $schema, MigrationContext $context): void
    {
        $schema->dropIfExists($this->tables->lockoutBudgets());
        $context->checkpoint();
    }

    #[\Override]
    public function id(): string
    {
        return '20261211000000_foundation_auth_lockout_budgets';
    }

    /** @throws \Throwable */
    #[\Override]
    public function up(SchemaManager $schema, MigrationContext $context): void
    {
        $schema->create($this->tables->lockoutBudgets(), static function (Blueprint $table): void {
            $table->string('account_id', 64)->primary();
            $table->bigInteger('login_count')->default(0);
            $table->bigInteger('login_until')->nullable();
            $table->bigInteger('mfa_count')->default(0);
            $table->bigInteger('mfa_until')->nullable();
            $table->bigInteger('passkey_count')->default(0);
            $table->bigInteger('passkey_until')->nullable();
            $table->bigInteger('expires_at')->default(0)->index();
        });
        $context->checkpoint();
    }
}
