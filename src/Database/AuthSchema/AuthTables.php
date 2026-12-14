<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Database\AuthSchema;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Driver\Support\TablePrefixMapper;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\SchemaManager;

final class AuthTables
{
    /** @throws \Throwable */
    public static function checkName(SchemaManager $schema, Blueprint $table, string $name): string
    {
        $physical = AuthTables::physicalName($schema->connection(), $table->table);

        return 'ck_' . $name . '_' . hash('xxh128', $physical . ':' . $name);
    }

    /** @throws \RuntimeException */
    public static function physicalName(Connection $connection, string $table): string
    {
        $physical = TablePrefixMapper::physicalTable($table, $connection->getTablePrefix());
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $physical) !== 1) {
            throw new \RuntimeException(sprintf('Unsafe authentication table identifier "%s".', $physical));
        }

        return $physical;
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public static function schemaCollation(SchemaManager $schema): string
    {
        return match ($schema->connection()->getDriverName()) {
            'mysql', 'mariadb' => 'utf8mb4_bin',
            'pgsql' => 'C',
            'sqlite' => 'BINARY',
            'mssql' => 'Latin1_General_100_BIN2',
            default => throw new \LogicException('Unsupported authentication schema database driver.'),
        };
    }

    public function accountCredentials(): string
    {
        return 'auth_account_credentials';
    }

    public function accountIdentifiers(): string
    {
        return 'auth_account_identifiers';
    }

    public function accountPermissions(): string
    {
        return 'auth_account_permissions';
    }

    public function accountPrimaryIdentifiers(): string
    {
        return 'auth_account_primary_identifiers';
    }

    public function accountRoles(): string
    {
        return 'auth_account_roles';
    }

    public function accounts(): string
    {
        return 'auth_accounts';
    }

    /** @return list<string> */
    public function all(): array
    {
        return [
            $this->accounts(),
            $this->sessions(),
            $this->passwordResets(),
            $this->emailVerifications(),
            $this->tokenFamilies(),
            $this->rememberTokens(),
            $this->refreshTokens(),
            $this->mfaFactors(),
            $this->passkeyCredentials(),
            $this->roles(),
            $this->permissions(),
            $this->accountRoles(),
            $this->accountPermissions(),
            $this->rolePermissions(),
            $this->grants(),
            $this->devices(),
            $this->auditEvents(),
            $this->lockouts(),
        ];
    }

    public function auditEvents(): string
    {
        return 'auth_audit_events';
    }

    public function challenges(): string
    {
        return 'auth_challenges';
    }

    public function devices(): string
    {
        return 'auth_devices';
    }

    public function emailVerifications(): string
    {
        return 'auth_email_verifications';
    }

    /** @return list<string> */
    public function factorSecurity(): array
    {
        return [
            $this->mfaFactors(),
            $this->passkeyCredentials(),
        ];
    }

    public function grants(): string
    {
        return 'auth_grants';
    }

    public function groupMemberships(): string
    {
        return 'auth_group_memberships';
    }

    public function groupPermissions(): string
    {
        return 'auth_group_permissions';
    }

    public function groupRoles(): string
    {
        return 'auth_group_roles';
    }

    public function groups(): string
    {
        return 'auth_groups';
    }

    /** @return list<string> */
    public function identity(): array
    {
        return [
            $this->users(),
            $this->realms(),
            $this->accounts(),
            $this->userAccounts(),
            $this->accountIdentifiers(),
            $this->accountPrimaryIdentifiers(),
            $this->accountCredentials(),
        ];
    }

    public function impersonations(): string
    {
        return 'auth_impersonations';
    }

    public function lockoutBudgets(): string
    {
        return 'auth_lockout_budgets';
    }

    public function lockouts(): string
    {
        return 'auth_lockouts';
    }

    public function mfaFactors(): string
    {
        return 'auth_mfa_factors';
    }

    /** @return list<string> */
    public function oauth(): array
    {
        return [
            $this->oauthClients(),
            $this->oauthRedirectUris(),
            $this->oauthClientScopes(),
            $this->oauthAuthorizationCodeStates(),
            $this->oauthConsents(),
            $this->oauthAuthorizations(),
            $this->oauthRefreshTokens(),
            $this->oauthRefreshFamilies(),
            $this->oauthAccessStatuses(),
            $this->oauthReplayStates(),
        ];
    }

    public function oauthAccessStatuses(): string
    {
        return 'auth_oauth_access_statuses';
    }

    public function oauthAuthorizationCodeStates(): string
    {
        return 'auth_oauth_authorization_code_states';
    }

    public function oauthAuthorizations(): string
    {
        return 'auth_oauth_authorizations';
    }

    public function oauthClients(): string
    {
        return 'auth_oauth_clients';
    }

    public function oauthClientScopes(): string
    {
        return 'auth_oauth_client_scopes';
    }

    public function oauthConsents(): string
    {
        return 'auth_oauth_consents';
    }

    /** @return list<string> */
    public function oauthGrantV2(): array
    {
        return [
            $this->oauthClients(),
            $this->oauthRedirectUris(),
            $this->oauthClientScopes(),
            $this->oauthAuthorizations(),
            $this->oauthConsents(),
        ];
    }

    public function oauthRedirectUris(): string
    {
        return 'auth_oauth_redirect_uris';
    }

    public function oauthRefreshFamilies(): string
    {
        return 'auth_oauth_refresh_families';
    }

    public function oauthRefreshTokens(): string
    {
        return 'auth_oauth_refresh_tokens';
    }

    public function oauthReplayStates(): string
    {
        return 'auth_oauth_replay_states';
    }

    /** @return list<string> */
    public function oauthTokenV2(): array
    {
        return [
            $this->oauthAuthorizationCodeStates(),
            $this->oauthRefreshFamilies(),
            $this->oauthRefreshTokens(),
            $this->oauthAccessStatuses(),
            $this->oauthReplayStates(),
        ];
    }

    /** @return list<string> */
    public function operationalSecurity(): array
    {
        return [
            $this->impersonations(),
            $this->lockouts(),
            $this->lockoutBudgets(),
            $this->auditEvents(),
        ];
    }

    public function passkeyCredentials(): string
    {
        return 'auth_passkey_credentials';
    }

    public function passwordResets(): string
    {
        return 'auth_password_resets';
    }

    /** @return list<string> */
    public function permissionAuthorization(): array
    {
        return [
            $this->roles(),
            $this->permissions(),
            $this->accountRoles(),
            $this->accountPermissions(),
            $this->rolePermissions(),
            $this->groupRoles(),
            $this->groupPermissions(),
            $this->roleInheritance(),
            $this->grants(),
        ];
    }

    public function permissions(): string
    {
        return 'auth_permissions';
    }

    /** @return list<string> */
    public function personalAccess(): array
    {
        return [
            $this->personalAccessTokenSubjects(),
            $this->personalAccessTokens(),
        ];
    }

    public function personalAccessTokens(): string
    {
        return 'auth_personal_access_tokens';
    }

    public function personalAccessTokenSubjects(): string
    {
        return 'auth_personal_access_token_subjects';
    }

    public function realmRoots(): string
    {
        return 'auth_realm_roots';
    }

    public function realms(): string
    {
        return 'auth_realms';
    }

    /** @return list<string> */
    public function recoverySecurity(): array
    {
        return [
            $this->passwordResets(),
            $this->emailVerifications(),
        ];
    }

    public function refreshTokens(): string
    {
        return 'auth_refresh_tokens';
    }

    public function rememberTokens(): string
    {
        return 'auth_remember_tokens';
    }

    public function roleInheritance(): string
    {
        return 'auth_role_inheritance';
    }

    public function rolePermissions(): string
    {
        return 'auth_role_permissions';
    }

    public function roles(): string
    {
        return 'auth_roles';
    }

    /** @return list<string> */
    public function scopedAuthorization(): array
    {
        return [
            $this->scopes(),
            $this->realmRoots(),
            $this->scopeMemberships(),
            $this->groups(),
            $this->groupMemberships(),
        ];
    }

    public function scopeMemberships(): string
    {
        return 'auth_scope_memberships';
    }

    public function scopes(): string
    {
        return 'auth_scopes';
    }

    public function sessions(): string
    {
        return 'auth_sessions';
    }

    /** @return list<string> */
    public function sessionSecurity(): array
    {
        return [
            $this->devices(),
            $this->sessions(),
            $this->challenges(),
        ];
    }

    public function tokenFamilies(): string
    {
        return 'auth_token_families';
    }

    /** @return list<string> */
    public function tokenSecurity(): array
    {
        return [
            $this->tokenFamilies(),
            $this->rememberTokens(),
            $this->refreshTokens(),
        ];
    }

    public function userAccounts(): string
    {
        return 'auth_user_accounts';
    }

    public function users(): string
    {
        return 'auth_users';
    }
}
