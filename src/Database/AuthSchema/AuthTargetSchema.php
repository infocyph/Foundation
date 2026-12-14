<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * Staged target migration selection and native structural expectations.
 * Not bound to the current production installer.
 *
 * @internal
 */
final readonly class AuthTargetSchema
{
    public function __construct(
        private AuthTables $tables,
        private bool $personalAccessTokensEnabled = false,
        private bool $oauthEnabled = false,
    ) {}

    /**
     * @return array<string, Blueprint>
     * @throws \Throwable
     */
    public function blueprints(SchemaManager $schema): array
    {
        $blueprints = [];
        foreach ($this->migrations() as $migration) {
            foreach ($migration->definitions($schema) as $table => $definition) {
                if (isset($blueprints[$table])) {
                    throw new \LogicException('Duplicate target authentication table: ' . $table);
                }
                $blueprint = new Blueprint($table, true);
                $definition($blueprint);
                $blueprints[$table] = $blueprint;
            }
        }

        return $blueprints;
    }

    /** @return list<AuthTargetMigration> */
    public function migrations(): array
    {
        return [
            new AuthIdentitySchema($this->tables),
            new AuthAuthorizationSchema($this->tables),
            new AuthPermissionSchema($this->tables),
            new AuthSessionSchema($this->tables),
            new AuthRecoverySchema($this->tables),
            new AuthTokenFamilySchema($this->tables),
            new AuthFactorSchema($this->tables),
            new AuthOperationalSecuritySchema($this->tables),
            ...($this->personalAccessTokensEnabled ? [new AuthPersonalAccessV2Schema($this->tables)] : []),
            ...($this->oauthEnabled ? [new AuthOAuthGrantV2Schema($this->tables), new AuthOAuthTokenV2Schema($this->tables)] : []),
        ];
    }
}
