<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Migration\Migration;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * Shared native declarations for staged migration execution and structural inspection.
 *
 * @internal
 */
interface AuthTargetMigration extends Migration
{
    /**
     * @return array<string, \Closure(Blueprint): void>
     * @throws \Throwable
     */
    public function definitions(SchemaManager $schema): array;
}
