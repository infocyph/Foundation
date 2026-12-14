<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Migration\MigrationRepository;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * Read-only staged migration ownership diagnostics.
 * A preflight snapshot is not a migration lock or authorization to write.
 *
 * @internal
 */
final readonly class AuthTargetMigrationState
{
    public function __construct(private AuthTables $tables) {}

    /**
     * @return array{pending:list<string>,blockers:list<string>}
     * @throws \Throwable
     */
    public function inspect(SchemaManager $schema, AuthTargetSchema $selection, string $ledger): array
    {
        $repository = new MigrationRepository($schema->connection(), $ledger);
        $interrupted = $repository->interrupted();
        if ($interrupted !== []) {
            return [
                'pending' => [],
                'blockers' => array_map(static fn(array $entry): string => 'interrupted:' . $entry['migration'], $interrupted),
            ];
        }

        $applied = $repository->applied();
        $known = new AuthTargetSchema($this->tables, personalAccessTokensEnabled: true, oauthEnabled: true);
        $blockers = $this->ownershipDifferences($schema, $known, $applied);
        $pending = [];
        foreach ($selection->migrations() as $migration) {
            if (!isset($applied[$migration->id()])) {
                $pending[] = $migration->id();
            }
        }

        return ['pending' => $pending, 'blockers' => $blockers];
    }

    /**
     * Report ownership first; inspect structure only when the selected layout is installed.
     * A clean snapshot still requires operator-controlled deployment and semantic certification.
     *
     * @return array{ready:bool,pending:list<string>,differences:list<string>,blockers:list<string>}
     * @throws \Throwable
     */
    public function readiness(SchemaManager $schema, AuthTargetSchema $selection, string $ledger): array
    {
        $state = $this->inspect($schema, $selection, $ledger);
        if ($state['pending'] !== [] || $state['blockers'] !== []) {
            return ['ready' => false, 'pending' => $state['pending'], 'differences' => [], 'blockers' => $state['blockers']];
        }

        return $selection->readiness($schema) + ['pending' => []];
    }

    /**
     * @param array<string,int> $applied
     * @return list<string>
     * @throws \Throwable
     */
    private function ownershipDifferences(SchemaManager $schema, AuthTargetSchema $known, array $applied): array
    {
        $blockers = [];
        foreach ($known->migrations() as $migration) {
            $id = $migration->id();
            $owned = isset($applied[$id]);
            unset($applied[$id]);
            foreach (array_keys($migration->definitions($schema)) as $table) {
                if ($schema->hasTable($table) !== $owned) {
                    $blockers[] = ($owned ? 'missing_owned_table:' : 'unowned_table:') . $table;
                }
            }
        }
        foreach (array_keys($applied) as $id) {
            $blockers[] = 'unknown_migration:' . $id;
        }

        return $blockers;
    }
}
