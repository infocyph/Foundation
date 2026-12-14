-- Foundation Auth target schema — AUTH-DDL-01, 2026-12-13.
-- PostgreSQL reference DDL for design review, not an executable Foundation migration.
-- Do not apply to an existing database. Native DBLayer translations, fixture/adapter
-- alignment, five-engine CI and current-layout readiness required before activation.
-- VARCHAR(64) preserves configured UUIDv7/ULID contracts and exact IDs; compact IDs
-- may be evaluated separately. Binary/C comparison required on security identifiers.
-- All timestamps are UTC Unix seconds. JSON is metadata or protocol-owned payload,
-- not RBAC memberships or verification authority. No automatic cascade destruction.
-- Default root realm/scope and membership seeded by trusted installer; no implicit
-- wildcard grant. Group/scope advanced paths are optional at execution time.
-- See foundation-auth-schema.md for ownership, cross-row rules and open issues.
-- 49 candidate tables, including optional PAT/OAuth/federation.

-- IDENTITY: human profile and login principal are distinct. User can exist without login.

CREATE TABLE auth_users (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    display_name VARCHAR(255),
    status VARCHAR(32) COLLATE "C" NOT NULL,
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    deleted_at BIGINT,
    metadata JSONB,
    CHECK (status IN ('active', 'disabled', 'deleted')),
    CHECK ((status = 'deleted' AND deleted_at IS NOT NULL AND deleted_at >= created_at) OR (status <> 'deleted' AND deleted_at IS NULL))
);


CREATE TABLE auth_realms (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    name VARCHAR(255) COLLATE "C" NOT NULL,
    status VARCHAR(32) COLLATE "C" NOT NULL,
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    UNIQUE (name),
    CHECK (status IN ('active', 'disabled'))
);


CREATE TABLE auth_accounts (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    realm_id VARCHAR(64) COLLATE "C" NOT NULL,
    kind VARCHAR(32) COLLATE "C" NOT NULL,
    status VARCHAR(32) COLLATE "C" NOT NULL,
    security_epoch BIGINT NOT NULL DEFAULT 1 CHECK (security_epoch > 0),
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    deleted_at BIGINT,
    metadata JSONB,
    UNIQUE (id, realm_id),
    FOREIGN KEY (realm_id) REFERENCES auth_realms (id) ON DELETE NO ACTION,
    CHECK (kind IN ('human','service')),
    CHECK (status IN ('active', 'disabled', 'locked', 'suspended', 'pending_verification', 'mfa_enrollment_required', 'password_change_required', 'deleted')),
    CHECK ((status = 'deleted' AND deleted_at IS NOT NULL AND deleted_at >= created_at) OR (status <> 'deleted' AND deleted_at IS NULL))
);
CREATE INDEX ix_accounts_realm_status ON auth_accounts (realm_id, status);

CREATE TABLE auth_user_accounts (
    user_id VARCHAR(64) COLLATE "C" NOT NULL,
    realm_id VARCHAR(64) COLLATE "C" NOT NULL,
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    created_at BIGINT NOT NULL,
    PRIMARY KEY (user_id, realm_id),
    UNIQUE (account_id),
    FOREIGN KEY (user_id) REFERENCES auth_users (id) ON DELETE NO ACTION,
    FOREIGN KEY (account_id, realm_id) REFERENCES auth_accounts (id, realm_id) ON DELETE NO ACTION
);


CREATE TABLE auth_account_identifiers (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    realm_id VARCHAR(64) COLLATE "C" NOT NULL,
    type VARCHAR(32) COLLATE "C" NOT NULL,
    identifier VARCHAR(255) COLLATE "C" NOT NULL,
    normalized_identifier BYTEA NOT NULL,
    normalized_length INTEGER NOT NULL,
    verified_at BIGINT,
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    UNIQUE (realm_id, type, normalized_length, normalized_identifier),
    UNIQUE (id, account_id),
    UNIQUE (id, account_id, type),
    FOREIGN KEY (account_id, realm_id) REFERENCES auth_accounts (id, realm_id) ON DELETE NO ACTION,
    CHECK (type IN ('email','phone','username')),
    CHECK (verified_at IS NULL OR verified_at > 0)
);
CREATE INDEX ix_account_identifiers_account ON auth_account_identifiers (account_id, type);

CREATE TABLE auth_account_primary_identifiers (
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    purpose VARCHAR(32) COLLATE "C" NOT NULL,
    identifier_id VARCHAR(64) COLLATE "C" NOT NULL,
    identifier_type VARCHAR(32) COLLATE "C" NOT NULL,
    PRIMARY KEY (account_id, purpose),
    FOREIGN KEY (identifier_id, account_id, identifier_type) REFERENCES auth_account_identifiers (id, account_id, type) ON DELETE NO ACTION,
    CHECK (purpose IN ('login','recovery_email','recovery_phone')),
    CHECK ((purpose <> 'recovery_email' OR identifier_type = 'email') AND (purpose <> 'recovery_phone' OR identifier_type = 'phone'))
);


CREATE TABLE auth_account_credentials (
    account_id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    password_hash TEXT NOT NULL,
    updated_at BIGINT NOT NULL,
    FOREIGN KEY (account_id) REFERENCES auth_accounts (id) ON DELETE NO ACTION
);


-- AUTHORIZATION: root scopes are explicit, not nullable grant scopes.

CREATE TABLE auth_scopes (
    id VARCHAR(64) COLLATE "C" NOT NULL,
    realm_id VARCHAR(64) COLLATE "C" NOT NULL,
    parent_id VARCHAR(64) COLLATE "C",
    type VARCHAR(32) COLLATE "C" NOT NULL,
    name VARCHAR(255) COLLATE "C" NOT NULL,
    status VARCHAR(32) COLLATE "C" NOT NULL,
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    PRIMARY KEY (id, realm_id),
    UNIQUE (id),
    FOREIGN KEY (realm_id) REFERENCES auth_realms (id) ON DELETE NO ACTION,
    FOREIGN KEY (parent_id, realm_id) REFERENCES auth_scopes (id, realm_id) ON DELETE NO ACTION,
    CHECK (type IN ('global','organization','tenant','team')),
    CHECK ((type = 'global' AND parent_id IS NULL) OR (type <> 'global' AND parent_id IS NOT NULL)),
    CHECK (parent_id IS NULL OR parent_id <> id),
    CHECK (status IN ('active', 'disabled'))
);
CREATE INDEX ix_scopes_parent ON auth_scopes (parent_id, realm_id);

CREATE TABLE auth_realm_roots (
    realm_id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    scope_id VARCHAR(64) COLLATE "C" NOT NULL,
    UNIQUE (scope_id),
    FOREIGN KEY (scope_id, realm_id) REFERENCES auth_scopes (id, realm_id) ON DELETE NO ACTION
);


CREATE TABLE auth_scope_memberships (
    scope_id VARCHAR(64) COLLATE "C" NOT NULL,
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    realm_id VARCHAR(64) COLLATE "C" NOT NULL,
    status VARCHAR(32) COLLATE "C" NOT NULL,
    created_at BIGINT NOT NULL,
    expires_at BIGINT,
    PRIMARY KEY (scope_id, account_id),
    FOREIGN KEY (scope_id, realm_id) REFERENCES auth_scopes (id, realm_id) ON DELETE NO ACTION,
    FOREIGN KEY (account_id, realm_id) REFERENCES auth_accounts (id, realm_id) ON DELETE NO ACTION,
    CHECK (status IN ('active', 'disabled')),
    CHECK (expires_at IS NULL OR expires_at > created_at)
);
CREATE INDEX ix_scope_memberships_account ON auth_scope_memberships (account_id, scope_id);

CREATE TABLE auth_roles (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    scope_id VARCHAR(64) COLLATE "C" NOT NULL,
    realm_id VARCHAR(64) COLLATE "C" NOT NULL,
    name VARCHAR(255) COLLATE "C" NOT NULL,
    description TEXT,
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    metadata JSONB,
    UNIQUE (scope_id, name),
    UNIQUE (id, realm_id),
    FOREIGN KEY (scope_id, realm_id) REFERENCES auth_scopes (id, realm_id) ON DELETE NO ACTION
);


CREATE TABLE auth_permissions (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    name VARCHAR(255) COLLATE "C" NOT NULL,
    description TEXT,
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    metadata JSONB,
    UNIQUE (name)
);


CREATE TABLE auth_groups (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    scope_id VARCHAR(64) COLLATE "C" NOT NULL,
    name VARCHAR(255) COLLATE "C" NOT NULL,
    status VARCHAR(32) COLLATE "C" NOT NULL,
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    metadata JSONB,
    UNIQUE (scope_id, name),
    UNIQUE (id, scope_id),
    FOREIGN KEY (scope_id) REFERENCES auth_scopes (id) ON DELETE NO ACTION,
    CHECK (status IN ('active', 'disabled'))
);


CREATE TABLE auth_group_memberships (
    group_id VARCHAR(64) COLLATE "C" NOT NULL,
    scope_id VARCHAR(64) COLLATE "C" NOT NULL,
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    created_at BIGINT NOT NULL,
    expires_at BIGINT,
    PRIMARY KEY (group_id, account_id),
    FOREIGN KEY (group_id, scope_id) REFERENCES auth_groups (id, scope_id) ON DELETE NO ACTION,
    FOREIGN KEY (scope_id, account_id) REFERENCES auth_scope_memberships (scope_id, account_id) ON DELETE NO ACTION,
    CHECK (expires_at IS NULL OR expires_at > created_at)
);
CREATE INDEX ix_group_memberships_account ON auth_group_memberships (account_id, group_id);

CREATE TABLE auth_account_roles (
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    scope_id VARCHAR(64) COLLATE "C" NOT NULL,
    realm_id VARCHAR(64) COLLATE "C" NOT NULL,
    role_id VARCHAR(64) COLLATE "C" NOT NULL,
    assigned_by VARCHAR(64) COLLATE "C",
    created_at BIGINT NOT NULL,
    expires_at BIGINT,
    FOREIGN KEY (assigned_by) REFERENCES auth_accounts (id) ON DELETE NO ACTION,
    CHECK (expires_at IS NULL OR expires_at > created_at),
    PRIMARY KEY (account_id, scope_id, role_id),
    FOREIGN KEY (scope_id, account_id) REFERENCES auth_scope_memberships (scope_id, account_id) ON DELETE NO ACTION,
    FOREIGN KEY (scope_id, realm_id) REFERENCES auth_scopes (id, realm_id) ON DELETE NO ACTION,
    FOREIGN KEY (role_id, realm_id) REFERENCES auth_roles (id, realm_id) ON DELETE NO ACTION
);
CREATE INDEX ix_account_roles_role ON auth_account_roles (role_id, scope_id, account_id);

CREATE TABLE auth_account_permissions (
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    scope_id VARCHAR(64) COLLATE "C" NOT NULL,
    permission_id VARCHAR(64) COLLATE "C" NOT NULL,
    effect VARCHAR(32) COLLATE "C" NOT NULL CHECK (effect IN ('allow','deny')),
    assigned_by VARCHAR(64) COLLATE "C",
    created_at BIGINT NOT NULL,
    expires_at BIGINT,
    FOREIGN KEY (assigned_by) REFERENCES auth_accounts (id) ON DELETE NO ACTION,
    CHECK (expires_at IS NULL OR expires_at > created_at),
    PRIMARY KEY (account_id, scope_id, permission_id, effect),
    FOREIGN KEY (scope_id, account_id) REFERENCES auth_scope_memberships (scope_id, account_id) ON DELETE NO ACTION,
    FOREIGN KEY (permission_id) REFERENCES auth_permissions (id) ON DELETE NO ACTION
);
CREATE INDEX ix_account_permissions_permission ON auth_account_permissions (permission_id, scope_id, account_id);

CREATE TABLE auth_role_permissions (
    role_id VARCHAR(64) COLLATE "C" NOT NULL,
    permission_id VARCHAR(64) COLLATE "C" NOT NULL,
    effect VARCHAR(32) COLLATE "C" NOT NULL CHECK (effect IN ('allow','deny')),
    assigned_by VARCHAR(64) COLLATE "C",
    created_at BIGINT NOT NULL,
    expires_at BIGINT,
    FOREIGN KEY (assigned_by) REFERENCES auth_accounts (id) ON DELETE NO ACTION,
    CHECK (expires_at IS NULL OR expires_at > created_at),
    PRIMARY KEY (role_id, permission_id, effect),
    FOREIGN KEY (role_id) REFERENCES auth_roles (id) ON DELETE NO ACTION,
    FOREIGN KEY (permission_id) REFERENCES auth_permissions (id) ON DELETE NO ACTION
);
CREATE INDEX ix_role_permissions_permission ON auth_role_permissions (permission_id, role_id);

CREATE TABLE auth_role_inheritance (
    role_id VARCHAR(64) COLLATE "C" NOT NULL,
    parent_role_id VARCHAR(64) COLLATE "C" NOT NULL,
    realm_id VARCHAR(64) COLLATE "C" NOT NULL,
    created_at BIGINT NOT NULL,
    PRIMARY KEY (role_id, parent_role_id),
    FOREIGN KEY (role_id, realm_id) REFERENCES auth_roles (id, realm_id) ON DELETE NO ACTION,
    FOREIGN KEY (parent_role_id, realm_id) REFERENCES auth_roles (id, realm_id) ON DELETE NO ACTION,
    CHECK (role_id <> parent_role_id)
);
CREATE INDEX ix_role_inheritance_parent ON auth_role_inheritance (parent_role_id, role_id);

CREATE TABLE auth_group_roles (
    group_id VARCHAR(64) COLLATE "C" NOT NULL,
    scope_id VARCHAR(64) COLLATE "C" NOT NULL,
    realm_id VARCHAR(64) COLLATE "C" NOT NULL,
    role_id VARCHAR(64) COLLATE "C" NOT NULL,
    assigned_by VARCHAR(64) COLLATE "C",
    created_at BIGINT NOT NULL,
    expires_at BIGINT,
    FOREIGN KEY (assigned_by) REFERENCES auth_accounts (id) ON DELETE NO ACTION,
    CHECK (expires_at IS NULL OR expires_at > created_at),
    PRIMARY KEY (group_id, role_id),
    FOREIGN KEY (group_id, scope_id) REFERENCES auth_groups (id, scope_id) ON DELETE NO ACTION,
    FOREIGN KEY (scope_id, realm_id) REFERENCES auth_scopes (id, realm_id) ON DELETE NO ACTION,
    FOREIGN KEY (role_id, realm_id) REFERENCES auth_roles (id, realm_id) ON DELETE NO ACTION
);
CREATE INDEX ix_group_roles_role ON auth_group_roles (role_id, group_id);

CREATE TABLE auth_group_permissions (
    group_id VARCHAR(64) COLLATE "C" NOT NULL,
    permission_id VARCHAR(64) COLLATE "C" NOT NULL,
    effect VARCHAR(32) COLLATE "C" NOT NULL CHECK (effect IN ('allow','deny')),
    assigned_by VARCHAR(64) COLLATE "C",
    created_at BIGINT NOT NULL,
    expires_at BIGINT,
    FOREIGN KEY (assigned_by) REFERENCES auth_accounts (id) ON DELETE NO ACTION,
    CHECK (expires_at IS NULL OR expires_at > created_at),
    PRIMARY KEY (group_id, permission_id, effect),
    FOREIGN KEY (group_id) REFERENCES auth_groups (id) ON DELETE NO ACTION,
    FOREIGN KEY (permission_id) REFERENCES auth_permissions (id) ON DELETE NO ACTION
);
CREATE INDEX ix_group_permissions_permission ON auth_group_permissions (permission_id, group_id);

CREATE TABLE auth_grants (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    scope_id VARCHAR(64) COLLATE "C" NOT NULL,
    permission_id VARCHAR(64) COLLATE "C" NOT NULL,
    effect VARCHAR(32) COLLATE "C" NOT NULL CHECK (effect IN ('allow','deny')),
    grantor_account_id VARCHAR(64) COLLATE "C",
    resource_type VARCHAR(255) COLLATE "C",
    resource_id VARCHAR(255) COLLATE "C",
    created_at BIGINT NOT NULL,
    expires_at BIGINT,
    revoked_at BIGINT,
    metadata JSONB,
    FOREIGN KEY (scope_id, account_id) REFERENCES auth_scope_memberships (scope_id, account_id) ON DELETE NO ACTION,
    FOREIGN KEY (permission_id) REFERENCES auth_permissions (id) ON DELETE NO ACTION,
    FOREIGN KEY (grantor_account_id) REFERENCES auth_accounts (id) ON DELETE NO ACTION,
    CHECK ((resource_type IS NULL AND resource_id IS NULL) OR (resource_type IS NOT NULL AND resource_id IS NOT NULL)),
    CHECK (expires_at IS NULL OR expires_at > created_at)
);
CREATE INDEX ix_grants_principal ON auth_grants (account_id, scope_id, permission_id);
CREATE INDEX ix_grants_expiry ON auth_grants (expires_at);

-- AUTHENTICATION AND DURABLE SECURITY STATE.

CREATE TABLE auth_devices (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    label VARCHAR(255) COLLATE "C",
    fingerprint VARCHAR(255) COLLATE "C",
    trusted BOOLEAN NOT NULL DEFAULT FALSE,
    created_at BIGINT NOT NULL,
    last_seen_at BIGINT,
    revoked_at BIGINT,
    metadata JSONB,
    UNIQUE (id, account_id),
    FOREIGN KEY (account_id) REFERENCES auth_accounts (id) ON DELETE NO ACTION
);
CREATE INDEX ix_devices_account ON auth_devices (account_id, revoked_at);

CREATE TABLE auth_sessions (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    device_id VARCHAR(64) COLLATE "C",
    security_epoch BIGINT NOT NULL DEFAULT 1 CHECK (security_epoch > 0),
    created_at BIGINT NOT NULL,
    last_seen_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    recent_auth_at BIGINT,
    assurance VARCHAR(32) COLLATE "C" NOT NULL,
    methods JSONB NOT NULL,
    revoked_at BIGINT,
    metadata JSONB,
    UNIQUE (id, account_id),
    FOREIGN KEY (account_id) REFERENCES auth_accounts (id) ON DELETE NO ACTION,
    FOREIGN KEY (device_id, account_id) REFERENCES auth_devices (id, account_id) ON DELETE NO ACTION,
    CHECK (expires_at > created_at),
    CHECK (last_seen_at >= created_at),
    CHECK (revoked_at IS NULL OR revoked_at >= created_at)
);
CREATE INDEX ix_sessions_account ON auth_sessions (account_id, revoked_at, expires_at);
CREATE INDEX ix_sessions_expiry ON auth_sessions (expires_at);

CREATE TABLE auth_challenges (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    purpose VARCHAR(32) COLLATE "C" NOT NULL,
    proof_digest CHAR(64) COLLATE "C" NOT NULL,
    security_epoch BIGINT NOT NULL DEFAULT 1 CHECK (security_epoch > 0),
    session_id VARCHAR(64) COLLATE "C",
    required_assurance VARCHAR(32) COLLATE "C" NOT NULL,
    created_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    consumed_at BIGINT,
    metadata JSONB,
    FOREIGN KEY (account_id) REFERENCES auth_accounts (id) ON DELETE NO ACTION,
    FOREIGN KEY (session_id, account_id) REFERENCES auth_sessions (id, account_id) ON DELETE NO ACTION,
    CHECK (expires_at > created_at),
    CHECK (consumed_at IS NULL OR (consumed_at >= created_at AND consumed_at < expires_at))
);
CREATE INDEX ix_challenges_expiry ON auth_challenges (expires_at);
CREATE INDEX ix_challenges_account ON auth_challenges (account_id, purpose);

CREATE TABLE auth_password_resets (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    identifier_id VARCHAR(64) COLLATE "C" NOT NULL,
    security_epoch BIGINT NOT NULL DEFAULT 1 CHECK (security_epoch > 0),
    requested_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    consumed_at BIGINT,
    context JSONB,
    FOREIGN KEY (identifier_id, account_id) REFERENCES auth_account_identifiers (id, account_id) ON DELETE NO ACTION,
    CHECK (expires_at > requested_at),
    CHECK (consumed_at IS NULL OR (consumed_at >= requested_at AND consumed_at < expires_at))
);
CREATE INDEX ix_password_resets_account ON auth_password_resets (account_id);
CREATE INDEX ix_password_resets_expiry ON auth_password_resets (expires_at);

CREATE TABLE auth_email_verifications (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    identifier_id VARCHAR(64) COLLATE "C" NOT NULL,
    email VARCHAR(255) COLLATE "C" NOT NULL,
    security_epoch BIGINT NOT NULL DEFAULT 1 CHECK (security_epoch > 0),
    requested_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    consumed_at BIGINT,
    context JSONB,
    FOREIGN KEY (identifier_id, account_id) REFERENCES auth_account_identifiers (id, account_id) ON DELETE NO ACTION,
    CHECK (expires_at > requested_at),
    CHECK (consumed_at IS NULL OR (consumed_at >= requested_at AND consumed_at < expires_at))
);
CREATE INDEX ix_email_verifications_account ON auth_email_verifications (account_id);
CREATE INDEX ix_email_verifications_expiry ON auth_email_verifications (expires_at);

CREATE TABLE auth_token_families (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    family_key VARCHAR(64) COLLATE "C" NOT NULL,
    kind VARCHAR(32) COLLATE "C" NOT NULL,
    security_epoch BIGINT NOT NULL DEFAULT 1 CHECK (security_epoch > 0),
    created_at BIGINT NOT NULL,
    revoked_at BIGINT,
    UNIQUE (id, account_id, kind),
    UNIQUE (account_id, family_key, kind),
    FOREIGN KEY (account_id) REFERENCES auth_accounts (id) ON DELETE NO ACTION,
    CHECK (kind IN ('remember','refresh')),
    CHECK (revoked_at IS NULL OR revoked_at >= created_at)
);


CREATE TABLE auth_remember_tokens (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    family_id VARCHAR(64) COLLATE "C" NOT NULL,
    kind VARCHAR(32) COLLATE "C" NOT NULL DEFAULT 'remember' CHECK (kind = 'remember'),
    device_id VARCHAR(64) COLLATE "C" NOT NULL,
    security_epoch BIGINT NOT NULL DEFAULT 1 CHECK (security_epoch > 0),
    selector VARCHAR(255) COLLATE "C" NOT NULL,
    UNIQUE (selector),
    verifier_hash TEXT NOT NULL,
    last_used_at BIGINT,
    issued_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    rotated_at BIGINT,
    revoked_at BIGINT,
    metadata JSONB,
    FOREIGN KEY (family_id, account_id, kind) REFERENCES auth_token_families (id, account_id, kind) ON DELETE NO ACTION,
    FOREIGN KEY (device_id, account_id) REFERENCES auth_devices (id, account_id) ON DELETE NO ACTION,
    CHECK (expires_at > issued_at),
    CHECK (rotated_at IS NULL OR rotated_at >= issued_at),
    CHECK (revoked_at IS NULL OR revoked_at >= issued_at)
);
CREATE INDEX ix_remember_tokens_family ON auth_remember_tokens (family_id, account_id);
CREATE INDEX ix_remember_tokens_account ON auth_remember_tokens (account_id, expires_at);
CREATE INDEX ix_remember_tokens_expiry ON auth_remember_tokens (expires_at);

CREATE TABLE auth_refresh_tokens (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    family_id VARCHAR(64) COLLATE "C" NOT NULL,
    kind VARCHAR(32) COLLATE "C" NOT NULL DEFAULT 'refresh' CHECK (kind = 'refresh'),
    device_id VARCHAR(64) COLLATE "C",
    security_epoch BIGINT NOT NULL DEFAULT 1 CHECK (security_epoch > 0),
    token_hash CHAR(64) COLLATE "C" NOT NULL,
    UNIQUE (token_hash),
    client_id VARCHAR(255) COLLATE "C",
    issued_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    rotated_at BIGINT,
    revoked_at BIGINT,
    metadata JSONB,
    FOREIGN KEY (family_id, account_id, kind) REFERENCES auth_token_families (id, account_id, kind) ON DELETE NO ACTION,
    FOREIGN KEY (device_id, account_id) REFERENCES auth_devices (id, account_id) ON DELETE NO ACTION,
    CHECK (expires_at > issued_at),
    CHECK (rotated_at IS NULL OR rotated_at >= issued_at),
    CHECK (revoked_at IS NULL OR revoked_at >= issued_at)
);
CREATE INDEX ix_refresh_tokens_family ON auth_refresh_tokens (family_id, account_id);
CREATE INDEX ix_refresh_tokens_account ON auth_refresh_tokens (account_id, expires_at);
CREATE INDEX ix_refresh_tokens_expiry ON auth_refresh_tokens (expires_at);

CREATE TABLE auth_mfa_factors (
    id VARCHAR(128) COLLATE "C" PRIMARY KEY,
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    type VARCHAR(255) COLLATE "C" NOT NULL,
    label VARCHAR(255) COLLATE "C",
    enabled BOOLEAN NOT NULL DEFAULT FALSE,
    removed BOOLEAN NOT NULL DEFAULT FALSE,
    created_at BIGINT NOT NULL,
    revision BIGINT NOT NULL DEFAULT 0 CHECK (revision >= 0),
    metadata JSONB,
    FOREIGN KEY (account_id) REFERENCES auth_accounts (id) ON DELETE NO ACTION,
    CHECK (NOT (removed AND enabled))
);
CREATE INDEX ix_mfa_factors_account ON auth_mfa_factors (account_id, type, enabled);

CREATE TABLE auth_passkey_credentials (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    credential_id TEXT NOT NULL,
    credential_id_hash CHAR(64) COLLATE "C" NOT NULL,
    UNIQUE (credential_id_hash),
    credential_record TEXT,
    public_key TEXT NOT NULL,
    sign_count BIGINT NOT NULL CHECK (sign_count >= 0),
    transports JSONB,
    created_at BIGINT NOT NULL,
    last_used_at BIGINT,
    revoked_at BIGINT,
    revision BIGINT NOT NULL DEFAULT 0 CHECK (revision >= 0),
    metadata JSONB,
    FOREIGN KEY (account_id) REFERENCES auth_accounts (id) ON DELETE NO ACTION,
    CHECK (last_used_at IS NULL OR last_used_at >= created_at),
    CHECK (revoked_at IS NULL OR revoked_at >= created_at)
);
CREATE INDEX ix_passkey_credentials_account ON auth_passkey_credentials (account_id, revoked_at);

CREATE TABLE auth_impersonations (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    actor_account_id VARCHAR(64) COLLATE "C" NOT NULL,
    actor_session_id VARCHAR(64) COLLATE "C" NOT NULL,
    target_account_id VARCHAR(64) COLLATE "C" NOT NULL,
    scope_id VARCHAR(64) COLLATE "C" NOT NULL,
    actor_epoch BIGINT NOT NULL,
    target_epoch BIGINT NOT NULL,
    reason TEXT NOT NULL,
    created_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    consumed_at BIGINT,
    revoked_at BIGINT,
    FOREIGN KEY (actor_session_id, actor_account_id) REFERENCES auth_sessions (id, account_id) ON DELETE NO ACTION,
    FOREIGN KEY (scope_id, target_account_id) REFERENCES auth_scope_memberships (scope_id, account_id) ON DELETE NO ACTION,
    FOREIGN KEY (scope_id, actor_account_id) REFERENCES auth_scope_memberships (scope_id, account_id) ON DELETE NO ACTION,
    CHECK (actor_account_id <> target_account_id),
    CHECK (expires_at > created_at),
    CHECK (actor_epoch > 0 AND target_epoch > 0),
    CHECK (consumed_at IS NULL OR (consumed_at >= created_at AND consumed_at < expires_at)),
    CHECK (revoked_at IS NULL OR revoked_at >= created_at)
);
CREATE INDEX ix_impersonations_actor ON auth_impersonations (actor_account_id, expires_at);
CREATE INDEX ix_impersonations_target ON auth_impersonations (target_account_id, expires_at);

CREATE TABLE auth_lockouts (
    account_id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    reason VARCHAR(255) COLLATE "C" NOT NULL,
    until_at BIGINT,
    FOREIGN KEY (account_id) REFERENCES auth_accounts (id) ON DELETE NO ACTION
);
CREATE INDEX ix_lockouts_until ON auth_lockouts (until_at);

CREATE TABLE auth_lockout_budgets (
    account_id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    login_count BIGINT NOT NULL DEFAULT 0 CHECK (login_count >= 0),
    login_until BIGINT,
    mfa_count BIGINT NOT NULL DEFAULT 0 CHECK (mfa_count >= 0),
    mfa_until BIGINT,
    passkey_count BIGINT NOT NULL DEFAULT 0 CHECK (passkey_count >= 0),
    passkey_until BIGINT,
    expires_at BIGINT NOT NULL DEFAULT 0,
    FOREIGN KEY (account_id) REFERENCES auth_accounts (id) ON DELETE NO ACTION
);
CREATE INDEX ix_lockout_budgets_expiry ON auth_lockout_budgets (expires_at);

CREATE TABLE auth_audit_events (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    type VARCHAR(255) COLLATE "C" NOT NULL,
    severity VARCHAR(32) COLLATE "C" NOT NULL,
    account_id VARCHAR(64) COLLATE "C",
    actor_id VARCHAR(64) COLLATE "C",
    scope_id VARCHAR(64) COLLATE "C",
    realm_id VARCHAR(64) COLLATE "C",
    session_id VARCHAR(64) COLLATE "C",
    device_id VARCHAR(64) COLLATE "C",
    correlation_id VARCHAR(64) COLLATE "C",
    occurred_at BIGINT NOT NULL,
    metadata JSONB
);
CREATE INDEX ix_audit_events_account ON auth_audit_events (account_id, occurred_at);
CREATE INDEX ix_audit_events_type ON auth_audit_events (type, occurred_at);
CREATE INDEX ix_audit_events_time ON auth_audit_events (occurred_at);

-- OPTIONAL PAT: subject serialization and authoritative account epoch.

CREATE TABLE auth_personal_access_token_subjects (
    subject_hash CHAR(64) COLLATE "C" PRIMARY KEY,
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    UNIQUE (account_id),
    UNIQUE (subject_hash, account_id),
    revision BIGINT NOT NULL DEFAULT 0 CHECK (revision >= 0),
    FOREIGN KEY (account_id) REFERENCES auth_accounts (id) ON DELETE NO ACTION
);


CREATE TABLE auth_personal_access_tokens (
    token_id VARCHAR(128) COLLATE "C" PRIMARY KEY,
    subject_hash CHAR(64) COLLATE "C" NOT NULL,
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    security_epoch BIGINT NOT NULL DEFAULT 1 CHECK (security_epoch > 0),
    name VARCHAR(255) COLLATE "C" NOT NULL,
    abilities JSONB NOT NULL,
    created_at BIGINT NOT NULL,
    expires_at BIGINT,
    revoked_at BIGINT,
    last_used_at BIGINT,
    FOREIGN KEY (subject_hash, account_id) REFERENCES auth_personal_access_token_subjects (subject_hash, account_id) ON DELETE NO ACTION,
    CHECK (expires_at IS NULL OR expires_at > created_at),
    CHECK (revoked_at IS NULL OR revoked_at >= created_at),
    CHECK (last_used_at IS NULL OR last_used_at >= created_at)
);
CREATE INDEX ix_personal_access_tokens_subject ON auth_personal_access_tokens (subject_hash, revoked_at);
CREATE INDEX ix_personal_access_tokens_expiry ON auth_personal_access_tokens (expires_at);

-- OPTIONAL OAUTH/OIDC: registered client internal IDs distinct from protocol client_id.

CREATE TABLE auth_oauth_clients (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    realm_id VARCHAR(64) COLLATE "C" NOT NULL,
    client_id VARCHAR(128) COLLATE "C" NOT NULL,
    UNIQUE (client_id),
    UNIQUE (id, realm_id),
    client_type VARCHAR(32) COLLATE "C" NOT NULL,
    auth_method VARCHAR(255) COLLATE "C" NOT NULL,
    secret_hash TEXT,
    grants JSONB NOT NULL,
    audiences JSONB NOT NULL,
    enabled BOOLEAN NOT NULL DEFAULT TRUE,
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    disabled_at BIGINT,
    metadata JSONB,
    FOREIGN KEY (realm_id) REFERENCES auth_realms (id) ON DELETE NO ACTION,
    CHECK (disabled_at IS NULL OR disabled_at >= created_at)
);


CREATE TABLE auth_oauth_redirect_uris (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    client_id VARCHAR(64) COLLATE "C" NOT NULL,
    redirect_uri_hash CHAR(64) COLLATE "C" NOT NULL,
    redirect_uri TEXT NOT NULL,
    created_at BIGINT NOT NULL,
    UNIQUE (client_id, redirect_uri_hash),
    FOREIGN KEY (client_id) REFERENCES auth_oauth_clients (id) ON DELETE NO ACTION
);


CREATE TABLE auth_oauth_client_scopes (
    client_id VARCHAR(64) COLLATE "C" NOT NULL,
    scope VARCHAR(191) COLLATE "C" NOT NULL,
    created_at BIGINT NOT NULL,
    PRIMARY KEY (client_id, scope),
    FOREIGN KEY (client_id) REFERENCES auth_oauth_clients (id) ON DELETE NO ACTION
);
CREATE INDEX ix_oauth_client_scopes_scope ON auth_oauth_client_scopes (scope, client_id);

CREATE TABLE auth_oauth_authorizations (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    client_id VARCHAR(64) COLLATE "C" NOT NULL,
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    realm_id VARCHAR(64) COLLATE "C" NOT NULL,
    security_epoch BIGINT NOT NULL DEFAULT 1 CHECK (security_epoch > 0),
    scopes JSONB NOT NULL,
    audiences JSONB NOT NULL,
    created_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    revoked_at BIGINT,
    metadata JSONB,
    UNIQUE (id, client_id, account_id),
    FOREIGN KEY (client_id, realm_id) REFERENCES auth_oauth_clients (id, realm_id) ON DELETE NO ACTION,
    FOREIGN KEY (account_id, realm_id) REFERENCES auth_accounts (id, realm_id) ON DELETE NO ACTION,
    CHECK (expires_at > created_at),
    CHECK (revoked_at IS NULL OR revoked_at >= created_at)
);
CREATE INDEX ix_oauth_authorizations_account ON auth_oauth_authorizations (account_id, client_id);
CREATE INDEX ix_oauth_authorizations_expiry ON auth_oauth_authorizations (expires_at);

CREATE TABLE auth_oauth_consents (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    client_id VARCHAR(64) COLLATE "C" NOT NULL,
    realm_id VARCHAR(64) COLLATE "C" NOT NULL,
    scope_fingerprint CHAR(64) COLLATE "C" NOT NULL,
    scopes JSONB NOT NULL,
    audiences JSONB NOT NULL,
    granted_at BIGINT NOT NULL,
    revoked_at BIGINT,
    metadata JSONB,
    UNIQUE (account_id, client_id, scope_fingerprint),
    FOREIGN KEY (client_id, realm_id) REFERENCES auth_oauth_clients (id, realm_id) ON DELETE NO ACTION,
    FOREIGN KEY (account_id, realm_id) REFERENCES auth_accounts (id, realm_id) ON DELETE NO ACTION,
    CHECK (revoked_at IS NULL OR revoked_at >= granted_at)
);
CREATE INDEX ix_oauth_consents_client ON auth_oauth_consents (client_id, account_id);

CREATE TABLE auth_oauth_authorization_code_states (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    authorization_id VARCHAR(64) COLLATE "C" NOT NULL,
    expires_at BIGINT NOT NULL,
    state_digest CHAR(64) COLLATE "C" NOT NULL,
    consumed_at BIGINT,
    FOREIGN KEY (authorization_id) REFERENCES auth_oauth_authorizations (id) ON DELETE NO ACTION,
    CHECK (consumed_at IS NULL OR consumed_at < expires_at)
);
CREATE INDEX ix_oauth_authorization_code_states_expiry ON auth_oauth_authorization_code_states (expires_at);
CREATE INDEX ix_oauth_authorization_code_states_authorization ON auth_oauth_authorization_code_states (authorization_id);

CREATE TABLE auth_oauth_refresh_families (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    authorization_id VARCHAR(64) COLLATE "C" NOT NULL,
    expires_at BIGINT NOT NULL,
    revision BIGINT NOT NULL DEFAULT 0 CHECK (revision >= 0),
    revoked_at BIGINT,
    UNIQUE (id, authorization_id),
    FOREIGN KEY (authorization_id) REFERENCES auth_oauth_authorizations (id) ON DELETE NO ACTION
);
CREATE INDEX ix_oauth_refresh_families_authorization ON auth_oauth_refresh_families (authorization_id);
CREATE INDEX ix_oauth_refresh_families_expiry ON auth_oauth_refresh_families (expires_at);

CREATE TABLE auth_oauth_refresh_tokens (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    token_hash CHAR(64) COLLATE "C" NOT NULL,
    UNIQUE (token_hash),
    family_id VARCHAR(64) COLLATE "C" NOT NULL,
    client_id VARCHAR(64) COLLATE "C" NOT NULL,
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    device_id VARCHAR(64) COLLATE "C",
    authorization_id VARCHAR(64) COLLATE "C" NOT NULL,
    scopes JSONB NOT NULL,
    audiences JSONB NOT NULL,
    issued_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    rotated_at BIGINT,
    revoked_at BIGINT,
    idle_expires_at BIGINT,
    dpop_jkt CHAR(64) COLLATE "C",
    metadata JSONB,
    FOREIGN KEY (family_id, authorization_id) REFERENCES auth_oauth_refresh_families (id, authorization_id) ON DELETE NO ACTION,
    FOREIGN KEY (authorization_id, client_id, account_id) REFERENCES auth_oauth_authorizations (id, client_id, account_id) ON DELETE NO ACTION,
    FOREIGN KEY (device_id, account_id) REFERENCES auth_devices (id, account_id) ON DELETE NO ACTION,
    CHECK (expires_at > issued_at),
    CHECK (rotated_at IS NULL OR rotated_at >= issued_at),
    CHECK (revoked_at IS NULL OR revoked_at >= issued_at)
);
CREATE INDEX ix_oauth_refresh_tokens_family ON auth_oauth_refresh_tokens (family_id);
CREATE INDEX ix_oauth_refresh_tokens_expiry ON auth_oauth_refresh_tokens (expires_at);

CREATE TABLE auth_oauth_access_statuses (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    issuer TEXT NOT NULL,
    token_id VARCHAR(128) COLLATE "C" NOT NULL,
    subject VARCHAR(255) COLLATE "C" NOT NULL,
    client_id VARCHAR(128) COLLATE "C" NOT NULL,
    authorization_id VARCHAR(64) COLLATE "C",
    expires_at BIGINT NOT NULL,
    revoked_at BIGINT,
    FOREIGN KEY (authorization_id) REFERENCES auth_oauth_authorizations (id) ON DELETE NO ACTION
);
CREATE INDEX ix_oauth_access_statuses_expiry ON auth_oauth_access_statuses (expires_at);
CREATE INDEX ix_oauth_access_statuses_subject ON auth_oauth_access_statuses (subject, client_id);
CREATE INDEX ix_oauth_access_statuses_authorization ON auth_oauth_access_statuses (authorization_id);

CREATE TABLE auth_oauth_replay_states (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    namespace_hash CHAR(64) COLLATE "C" NOT NULL,
    token_id VARCHAR(128) COLLATE "C" NOT NULL,
    expires_at BIGINT NOT NULL,
    UNIQUE (namespace_hash, token_id)
);
CREATE INDEX ix_oauth_replay_states_expiry ON auth_oauth_replay_states (expires_at);

-- OPTIONAL FEDERATION: approved OIDC relying-party integration only; no stored provider access token by default.

CREATE TABLE auth_federation_providers (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    realm_id VARCHAR(64) COLLATE "C" NOT NULL,
    issuer TEXT NOT NULL,
    issuer_hash CHAR(64) COLLATE "C" NOT NULL,
    client_id VARCHAR(255) COLLATE "C" NOT NULL,
    status VARCHAR(32) COLLATE "C" NOT NULL,
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    metadata JSONB,
    UNIQUE (realm_id, issuer_hash, client_id),
    UNIQUE (id, realm_id),
    FOREIGN KEY (realm_id) REFERENCES auth_realms (id) ON DELETE NO ACTION,
    CHECK (status IN ('active', 'disabled'))
);


CREATE TABLE auth_external_identities (
    id VARCHAR(64) COLLATE "C" PRIMARY KEY,
    provider_id VARCHAR(64) COLLATE "C" NOT NULL,
    realm_id VARCHAR(64) COLLATE "C" NOT NULL,
    account_id VARCHAR(64) COLLATE "C" NOT NULL,
    subject TEXT NOT NULL,
    subject_hash CHAR(64) COLLATE "C" NOT NULL,
    created_at BIGINT NOT NULL,
    last_used_at BIGINT,
    UNIQUE (provider_id, subject_hash),
    FOREIGN KEY (provider_id, realm_id) REFERENCES auth_federation_providers (id, realm_id) ON DELETE NO ACTION,
    FOREIGN KEY (account_id, realm_id) REFERENCES auth_accounts (id, realm_id) ON DELETE NO ACTION
);
CREATE INDEX ix_external_identities_account ON auth_external_identities (account_id);
