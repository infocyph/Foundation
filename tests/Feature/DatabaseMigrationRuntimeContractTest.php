<?php

declare(strict_types=1);

use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Migration\Migration;
use Infocyph\DBLayer\Migration\MigrationContext;
use Infocyph\DBLayer\Migration\MigrationRunner;
use Infocyph\DBLayer\Monitoring\DatabaseMonitor;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\SchemaManager;

final class FoundationDBLayerFirstMigration implements Migration
{
    #[\Override]
    public function id(): string
    {
        return '20260825000100_create_foundation_dblayer_first';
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
        $context->checkpoint();
        $schema->create('foundation_dblayer_first', static function (Blueprint $table): void {
            $table->increments();
            $table->string('value');
        });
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
    public function down(SchemaManager $schema, MigrationContext $context): void
    {
        $context->checkpoint();
        $schema->dropIfExists('foundation_dblayer_first');
    }
}

final class FoundationDBLayerSecondMigration implements Migration
{
    #[\Override]
    public function id(): string
    {
        return '20260825000200_create_foundation_dblayer_second';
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
        $context->checkpoint();
        $schema->create('foundation_dblayer_second', static function (Blueprint $table): void {
            $table->increments();
            $table->string('value');
        });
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
    public function down(SchemaManager $schema, MigrationContext $context): void
    {
        $context->checkpoint();
        $schema->dropIfExists('foundation_dblayer_second');
    }
}

it('preserves DBLayer 6.1 pretend, step batches, exact rollback, refresh and reset semantics', function (): void {
    DB::purge();
    $connection = DB::addConnection(ConnectionConfig::fromArray([
        'driver' => 'sqlite',
        'database' => ':memory:',
    ]));
    $schema = new SchemaManager($connection);
    $first = new FoundationDBLayerFirstMigration();
    $second = new FoundationDBLayerSecondMigration();
    $runner = new MigrationRunner($connection, [$first, $second]);

    try {
        $preview = $runner->pretend();

        expect($preview)->toHaveKeys([$first->id(), $second->id()])
            ->and($schema->hasTable('foundation_dblayer_first'))->toBeFalse()
            ->and($schema->hasTable('foundation_dblayer_second'))->toBeFalse()
            ->and($runner->run(step: true))->toBe([$first->id(), $second->id()])
            ->and($runner->status())->toBe([
                ['id' => $first->id(), 'applied' => true, 'batch' => 1],
                ['id' => $second->id(), 'applied' => true, 'batch' => 2],
            ])
            ->and($runner->rollbackBatch(1))->toBe([$first->id()])
            ->and($schema->hasTable('foundation_dblayer_first'))->toBeFalse()
            ->and($schema->hasTable('foundation_dblayer_second'))->toBeTrue()
            ->and($runner->status())->toBe([
                ['id' => $first->id(), 'applied' => false, 'batch' => null],
                ['id' => $second->id(), 'applied' => true, 'batch' => 2],
            ])
            ->and($runner->rollback(1))->toBe([$second->id()])
            ->and($runner->fresh(true))->toBe([$first->id(), $second->id()])
            ->and($schema->hasTable('foundation_dblayer_first'))->toBeTrue()
            ->and($schema->hasTable('foundation_dblayer_second'))->toBeTrue()
            ->and($runner->refresh(true))->toBe([$first->id(), $second->id()])
            ->and($runner->reset(true))->toBe([$second->id(), $first->id()])
            ->and($schema->hasTable('foundation_dblayer_first'))->toBeFalse()
            ->and($schema->hasTable('foundation_dblayer_second'))->toBeFalse();
    } finally {
        DB::purge();
    }
});

it('keeps DBLayer 6.1 schema wipe and monitor surfaces compatible with Foundation commands', function (): void {
    DB::purge();
    $connection = DB::addConnection(ConnectionConfig::fromArray([
        'driver' => 'sqlite',
        'database' => ':memory:',
    ]));
    $schema = new SchemaManager($connection);

    try {
        $schema->create('foundation_dblayer_wipe', static function (Blueprint $table): void {
            $table->increments();
        });

        $monitor = new DatabaseMonitor($connection);
        expect($monitor->status())->toMatchArray([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ])
            ->and($monitor->snapshot())->toHaveKeys([
                'driver',
                'database',
                'status',
                'sessions',
                'long_running_queries',
                'locks',
                'table_metrics',
                'index_metrics',
                'replication',
                'errors',
            ])
            ->and($schema->hasTable('foundation_dblayer_wipe'))->toBeTrue();

        $schema->dropAllTables(true);

        expect($schema->hasTable('foundation_dblayer_wipe'))->toBeFalse();
    } finally {
        DB::purge();
    }
});
