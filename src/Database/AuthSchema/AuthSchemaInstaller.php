<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Migration\Migration;
use Infocyph\DBLayer\Migration\MigrationRunner;
use Infocyph\DBLayer\Schema\SchemaManager;
use Infocyph\Foundation\Database\DBLayerFactory;

final readonly class AuthSchemaInstaller
{
    public function __construct(
        private DBLayerFactory $factory,
        private AuthSchema $schema,
        private AuthTables $tables,
        private ?AuthOAuthRevisionSchema $oauthRevisionSchema = null,
        private bool $oauthEnabled = false,
        private ?AuthPersonalAccessTokenSchema $personalAccessTokenSchema = null,
        private bool $personalAccessTokensEnabled = false,
    ) {}

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     * @throws \Throwable
     */
    public function install(?string $connection = null): void
    {
        $this->runner($connection)->run();
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     * @throws \Infocyph\Runwire\Exception\CancelledException
     */
    public function installed(?string $connection = null): bool
    {
        return $this->readiness($connection)['installed'];
    }

    /**
     * @return array{
     *   installed: bool,
     *   installed_tables: list<string>,
     *   missing_tables: list<string>,
     *   missing_columns: list<string>
     * }
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    public function readiness(?string $connection = null): array
    {
        $schema = new SchemaManager($this->factory->connection($connection));
        $installed = [];
        $missing = [];

        $requiredTables = [...$this->tables->all(), $this->tables->lockoutBudgets()];
        if ($this->oauthEnabled) {
            array_push($requiredTables, ...$this->tables->oauth());
        }
        if ($this->personalAccessTokensEnabled) {
            array_push($requiredTables, ...$this->tables->personalAccess());
        }

        foreach ($requiredTables as $table) {
            if ($schema->hasTable($table)) {
                $installed[] = $table;
            } else {
                $missing[] = $table;
            }
        }

        $missingColumns = [];
        $installedLookup = array_fill_keys($installed, true);
        foreach ($this->requiredColumns() as [$table, $column]) {
            if (isset($installedLookup[$table]) && !$schema->hasColumn($table, $column)) {
                $missingColumns[] = $table . '.' . $column;
            }
        }

        return [
            'installed' => $missing === [] && $missingColumns === [],
            'installed_tables' => $installed,
            'missing_tables' => $missing,
            'missing_columns' => $missingColumns,
        ];
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function runner(?string $connection = null): MigrationRunner
    {
        $migrations = [
            $this->schema,
            ...($this->oauthEnabled ? [$this->oauthSchema()] : []),
            ...($this->personalAccessTokensEnabled ? [$this->personalAccessTokenSchema()] : []),
            new AuthLockoutBudgetSchema($this->tables),
        ];

        return new MigrationRunner(
            $this->factory->connection($connection),
            $migrations,
        );
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     * @throws \Throwable
     */
    public function uninstall(?string $connection = null): void
    {
        $this->runner($connection)->reset(true);
    }

    /**
     * @throws \LogicException
     */
    private function oauthSchema(): Migration
    {
        if (!$this->oauthRevisionSchema instanceof AuthOAuthRevisionSchema) {
            throw new \LogicException('OAuth auth schema is enabled but its revision migration is unavailable.');
        }

        return $this->oauthRevisionSchema;
    }

    /**
     * @throws \LogicException
     */
    private function personalAccessTokenSchema(): Migration
    {
        if (!$this->personalAccessTokenSchema instanceof AuthPersonalAccessTokenSchema) {
            throw new \LogicException(
                'Personal-access-token schema is enabled but its migration is unavailable.',
            );
        }

        return $this->personalAccessTokenSchema;
    }

    /** @return list<array{string,string}> */
    private function requiredColumns(): array
    {
        $requiredColumns = [
            [$this->tables->accounts(), 'security_epoch'],
            [$this->tables->sessions(), 'security_epoch'],
            [$this->tables->rememberTokens(), 'security_epoch'],
            [$this->tables->refreshTokens(), 'security_epoch'],
            [$this->tables->mfaFactors(), 'revision'],
            [$this->tables->mfaFactors(), 'removed'],
            [$this->tables->passkeyCredentials(), 'revision'],
            [$this->tables->passkeyCredentials(), 'credential_record'],
            [$this->tables->passkeyCredentials(), 'credential_id_hash'],
            [$this->tables->lockoutBudgets(), 'account_id'],
            [$this->tables->lockoutBudgets(), 'login_count'],
            [$this->tables->lockoutBudgets(), 'login_until'],
            [$this->tables->lockoutBudgets(), 'mfa_count'],
            [$this->tables->lockoutBudgets(), 'mfa_until'],
            [$this->tables->lockoutBudgets(), 'passkey_count'],
            [$this->tables->lockoutBudgets(), 'passkey_until'],
            [$this->tables->lockoutBudgets(), 'expires_at'],
        ];
        if ($this->oauthEnabled) {
            $requiredColumns[] = [$this->tables->oauthAuthorizations(), 'security_epoch'];
        }
        if ($this->personalAccessTokensEnabled) {
            $requiredColumns[] = [$this->tables->personalAccessTokens(), 'security_epoch'];
        }

        return $requiredColumns;
    }
}
