# Foundation production remediation and ecosystem integration

Updated 2026-12-13. Baseline Foundation 4.0.1 / `250456f49339331b9115e8e1874066f70b967bef`. Target version unassigned; no merge, tag or publication authorized.


## Current execution queue — B17F maintainer feedback (2026-12-13)

**Status: AUTH implementation started; AUTH-DDL native implementation started; DBLayer 6.41.1 floor committed; hosted acceptance pending.** This section is the authoritative active queue and supersedes older status summaries. Completed execution batches are archived by immutable Git reference in the evidence register below; only reopen impacted paths. The existing FS ledger remains the hash inventory. Additional maintainer feedback will be recorded here before implementation scope is finalized.

### Accepted baseline and scope decisions

- B17 mandatory acceptance verified at branch `11ca07eb538640234655bedb42461bdf099298a0`: [Security & Standards 49077432324](https://github.com/infocyph/Foundation/actions/runs/49077432324), completed success; actual job inventory 26 success, 0 failure, 8 skipped (five extended jobs plus benchmark, security-report and release jobs gated separately). Earlier 25/5 count was a subset, not the complete run inventory. HTTP extended workflow deferred. B17 must be revalidated after feedback changes; no blanket production certification.
- FS84–86/88–89 and active B16R09 reconciliation closed at baseline: 1,115 exact-reviewed active paths, 2 deferred documentation paths, 2 tracker metadata paths; individual partial engineering dispositions retained. FS87, B18, B19 and B20 remain deferred until maintainer feedback is resolved. Published playground main stays independent and is synchronized after Foundation and Infbyte releases; intentional HTTP/3, SFTP and other clean-break migrations are not defects.
- Native specialist ownership: DBLayer for relational schema/transactions/querying, Epicrypt for cryptography and protocol primitives, OTP/WebAuthn for factors, CacheLayer for shared coordination, UID for identifiers, TalkingBytes for delivery, Webrick/Runwire/InterMix for execution boundaries. No duplicate engines, unnecessary wrappers or mandatory optional dependencies. Follow PHPForge principles, performance first with bounded scalable behavior; one coherent batch per commit; hosted GitHub Actions only; no gate weakening, skips, vendor edits, auto merge or release. Current code and data integrity required, previous-version API compatibility not required; never silently destroy data.
- Design decisions below are proposed refinements, not final approval of every optional capability. Establish contract and schema design before implementing dependent changes; prefer the smallest coherent IAM surface. Maintainer authorized starting batches on 2026-12-13; optional protocol extensions still require explicit scope decisions.

### B17F-AUTH — Auth completion and refinement

Source audit at `11ca07eb538640234655bedb42461bdf099298a0` covers Auth services, managers, adapters, HTTP middleware, four Auth migrations, schema installer and representative security/contention tests. It is targeted source evidence, not a new exhaustive security audit or runtime reproduction.

**Existing implementation to preserve:** account states and password lifecycle, verification and passwordless, sessions and remember-me, access/refresh/PAT, security epochs, OTP/recovery/WebAuthn, trusted devices, lockouts/risk, step-up, impersonation, direct and role-derived permissions, wildcard matching, policies/gates, scoped grants, authorization denial audit, OAuth authorization code/client credentials/refresh, OIDC, protocol state and replay/revocation. Auth core remains usable without optional production modules. OAuth server support does not imply external federation. Application owns business resources and profile data.

**Source-confirmed gaps and boundaries:**
- Authenticator::login issues a full authenticated session after successful password for an eligible active account. MfaManager satisfaction and MfaRequiredMiddleware are separate controls; LoginStatus enum alone is not a unified assurance flow. Design consistent partial/full authentication and enforcement across password, passwordless, passkey, remember, refresh, PAT and OAuth entry points. Do not assume remotely exploitable bypass without reproduction. Preserve legitimate single-factor policy and trusted-caller boundaries.
- Account model has one unique identifier, password hash, status, epoch, metadata; verification timestamp lives in metadata. AccountManager lacks comprehensive identity change, deletion and administration operations. Define normalized identifiers/verification, secure lifecycle transitions and session/device/credential inventory and revocation without moving arbitrary business profile data into core. Check current contracts before adding duplicate operations.
- RoleManager exposes create/assign/revoke/forAccount; PermissionManager exposes create, direct/role assign/revoke and direct/role lookup. No complete catalog CRUD/search/pagination, reverse memberships, assignment synchronization or effective-permission administration. PermissionManager::forAccount is direct-only. PermissionAuthorizer separately resolves direct and role permissions and grants, with global and colon-prefix wildcards. No native role hierarchy, deny precedence or tenant-scoped RBAC; application resource policies own tenant checks. Middleware is any-of; design explicit any/all and safe missing resource behavior. Retain deny-by-default and exact identity checking.
- DelegationManager grants trusted caller requests, revokes by grant ID (optional principal is audit context, not storage ownership). ImpersonationManager validates actor session and target epoch/status but does not itself check actor's authority to impersonate; server-owned session has no separate expiry/revocation record. StepUpManager::markSatisfied trusts caller's prior proof. Establish explicit authorization, grantor bounds, resource scopes, actor/target audit, proof and expiry/revocation; distinguish trusted administrative operations from request-facing ones. These are source-confirmed design limitations, not proven external exploits.
- Role/permission mutations lack dedicated audit events; audit changes with actor, target, action, outcome, reason and safe metadata. Define consistency of revocation and audit publication on failure. Preserve existing redaction.
- Permission hot path currently loads direct permissions, role memberships, role permissions and grants; assess native existence/join/bounded projection, request-scoped reuse and revocation-safe invalidation. No process-global principal/permission cache; no remote cache staleness that permits revoked authority.
- Schema: 19 core tables (18 base plus lockout budgets), 10 optional OAuth tables and 2 optional PAT tables, total 31 (excluding migration and browser session infrastructure). AuthSchema, AuthOAuthRevisionSchema, AuthPersonalAccessTokenSchema and AuthLockoutBudgetSchema declare no foreign keys. Assignment tables have composite unique and reverse indexes but can insert without parent existence validation; exact identity checking is not referential integrity. Add deliberate FK/parent checks, appropriate compound keys/indexes, exact collation/ID width, nullability/default/check rules, lifecycle fields, explicit deletion and retained audit policies. Polymorphic resource refs and historical records may need documented exceptions; no indiscriminate cascade.
- AuthSchemaInstaller::readiness checks tables and selected columns, not complete types/widths/constraints/defaults/indexes. Base migration ID is unchanged from 4.0.1 despite layout changes. Establish fresh/current layout version, detect incompatible and partial schemas fail-closed, define explicit migration/reset/export policy, verify repeat install, optional feature add/remove, rollback and interrupted DDL. No silent migration skip or destructive reset; schema and data retention decisions explicit. Cross-engine DDL and DML on SQLite/MySQL/MariaDB/PostgreSQL/SQL Server; transactional and nontransactional DDL recovery.
- Federation, service accounts, optional organizations/tenant membership, bounded role inheritance, explicit deny and temporary grants are proposed capabilities; evaluate need and minimal model before implementation. SAML/LDAP extension boundaries, SCIM/device flow and admin UI are not mandatory; avoid a new policy language or broad permutations.

### B17F-AUTH batch queue (AUTH-01 in progress; others pending)

| Batch | Priority | Deliverable and acceptance |
| --- | --- | --- |
| AUTH-01 | P1 | Identity/account contracts and lifecycle: identifiers, verification, state, secure mutations, ownership and logical schema design; preserve stable identity and epoch semantics. |
| AUTH-02 | P1 | Authentication orchestration: policy, assurance, partial challenges and full authentication, proof binding, cross-entry-point consistency, replay/expiry/lockout and negative tests. |
| AUTH-03 | P1 | Session/device/credential administration: bounded list, individual/all revocation, active session rotation, trusted device and recovery lifecycle. |
| AUTH-04 | P1 | Role/permission catalog CRUD, search and bounded pagination, atomic assignment/sync, reverse lookup, direct and effective permissions, validated exact identities; account/group/role assignment contracts. |
| AUTH-05 | P1 | Authorization semantics: route name/method/group/controller/service policy, explicit any/all and role-or-permission checks, deployment-time discovery/sync, validated hierarchical wildcard names, bounded inheritance, deny precedence and resource policies. |
| AUTH-06 | P1 | Optional organizations/tenants/teams, groups and memberships, scope-bound roles/permissions, explicit security realms and execution-scoped context; no cross-scope authority leakage; zero additional scope work when unselected. |
| AUTH-07 | P1 | Delegation, impersonation, temporary role/permission/group assignments and step-up authority/proof/expiry/revocation; bounded grantor authority and no privilege amplification. |
| AUTH-08 | P1 | Account, catalog, role/permission, inheritance, membership, scope and delegation mutation audit; actor/target/scope, outcome, failure policy and redaction. |
| AUTH-09 | P1 | Compile selected route authorization through native Webrick graph; native DBLayer existence/join/projection, bounded hierarchy and request-local effective-permission reuse, revocation-safe invalidation; no public-route RBAC queries or performance claim before B18. |
| AUTH-10 | P1 | Final relational schema reflecting AUTH-01/04–07 design; optional scope/group/inheritance ownership, FK/parent integrity, exact identities, scoped uniqueness, expiry, indexes, delete rules and timestamps. |
| AUTH-11 | P1 | Versioned schema/readiness, structural drift and partial install detection, safe reset/migration policy, scoped membership and assignment integrity, fresh/repeat/rollback/feature transitions. |
| AUTH-12 | P2 | External OIDC federation and service-account refinement if approved; explicit provider trust/linking policy, no duplicate protocol engine. |
| AUTH-13 | P1 | Hosted security and schema regressions across five SQL engines, memory/native parity, concurrency, method/group/policy precedence, tenant/team/group/realm and token boundaries, expiry/revocation, persistent worker isolation; separate extended B20 remains deferred. |
| AUTH-14 | P1 | Update affected ledger rows, reconcile approved requirements and PHPForge evidence, mandatory exact-head QA/analysis green, no unresolved actionable findings; record remaining deferred evidence. |

**Acceptance discipline:** no new mandatory feature justified solely by product-completeness labels; agree on security semantics, storage and API design before implementation. Preserve existing successful and negative regressions, use targeted new tests for each contract, record exact input/output hashes for changed paths and hosted evidence. Keep immutable historical evidence; maintain this compact active queue and update impacted ledger paths.


### AUTH-DDL — Schema-first gate (maintainer direction 2026-12-13)

Pause deeper AUTH-01c–09 implementation until the complete DDL design is reviewed. [Reference DDL](foundation-auth-schema.sql) and [ownership/DBLayer handoff](foundation-auth-schema.md) cover 49 candidate tables including a distinct auth_users, linked human/service accounts, identifiers, credentials, scope/group RBAC and existing/optional protocol/security stores. Physical SQL is PostgreSQL reference, not a production migration; five-engine native DBLayer translation and qualification remain pending. User requests notification of required DBLayer changes: DBL-AUTH-01 CHECK, DBL-AUTH-02 exact collations, DBL-AUTH-03 schema inspection are native capability gaps to address/verify; DBL-AUTH-04/05 verify existing native behavior first. No DBLayer edit or raw SQL workaround authorized. See design for detailed gate order, explicit defaults and application-enforced cross-row invariants. Retain clean-break safe data transfer, no destructive reset. AUTH-DDL-01 reference drafted; AUTH-DDL-02 native capability/design freeze and AUTH-DDL-03 implementation pending. AUTH-10/11 move forward in dependency order with AUTH-01/04–07; existing queue remains acceptance register.

Latest AUTH-01b [Security & Standards 49082098597](https://github.com/infocyph/Foundation/actions/runs/49082098597) reports failures in all 3 analysis and all 6 QA lanes; diagnosis and repair still pending. Do not represent AUTH-01 as green. No migration changes in this design commit.

### B17F-AUTHZ — Maintainer-approved authorization scope expansion (2026-12-13)

Functional reference: [Spatie Laravel Permission v8](https://spatie.be/docs/laravel-permission/v8/introduction), not an implementation dependency or a commitment to copy Laravel/Eloquent/guard-global internals. Foundation should meet the useful RBAC, team and middleware use cases and extend them with native scoped authorization. Source baseline: `38cafaedadca48d356f557164190fe1011b7fab5`; existing RoleMiddleware and PermissionMiddleware match any of their configured names; PolicyMiddleware reads matched route resource parameters and delegates to AuthorizerInterface. Native Webrick Registrar supports route names and middleware options; a direct permissions option, controller attributes and discovery CLI are proposed Foundation contracts, not existing Webrick APIs. Verify native integration before settling final syntax. No code in this planning batch.

#### AZ-01 — Permission and role catalogs (AUTH-04)

- Application-defined, validated, case-sensitive colon-separated ability names; exact names, terminal namespace wildcard (users:roles:*, users:*) and global * within the authorized scope. Specify grammar, segment boundaries, wildcard matching, canonicalization and rejection of malformed patterns; do not reinterpret a stored literal silently. A requested ability is concrete, not a wildcard query. No fixed numeric permission bitmask or hardcoded catalog.
- Complete role/permission create/read/update/delete, find by ID/name, search, bounded pagination, reverse membership queries, assign/revoke and explicit atomic sync/replace, with idempotence, concurrency and referential integrity. Distinguish direct permissions from effective permissions with provenance and scoped queries. Role definitions are bundles of authority, not privileged identities.
- Direct account and group permissions, account/group role assignments and role-derived permissions; optional bounded role inheritance with cycle rejection at write time and safe bounded resolution. Do not implicitly treat scope hierarchy as role hierarchy. Explicitly document all-of, any-of and role-or-permission semantics. Empty requirements fail closed unless explicitly public.

#### AZ-02 — Route, method and operation authorization (AUTH-05/09)

- One authoritative authorizer for global application policy, route groups, matched route names/IDs and HTTP methods, controller methods, services and resource policies (including field-level permissions). Use explicit route declarations or controller attributes where supported. Examples: GET /users → users:list, GET /users/{id} → users:read, POST → users:create, PUT/PATCH → users:update, DELETE → users:delete, POST /users/{id}/roles → users:roles:assign. Authorization must bind to the actual matched route and effective HTTP method; define HEAD fallback, OPTIONS/preflight, method override and unmatched/ambiguous route semantics. Do not infer authority from raw URL, path parameter, client-provided name or untrusted method override.
- Group restrictions accumulate with child route/controller restrictions (AND across independent boundaries); an inner declaration cannot silently weaken a parent policy. Explicit public routes do not bypass global mandatory security requirements. Resolve principal before role/permission checks; retain auth/CSRF order, trusted proxy semantics and existing 401/403 behavior. A route permission is not ownership of the resource; missing or malformed required resource/context fails closed. Service and field authorization must remain callable outside HTTP; no HTTP dependency in core authorizer.
- Compile immutable declarations into existing Webrick/Foundation route generation. No second router, runtime reflection scan or DB lookup for route mapping by default. Verify native support for extension metadata or use existing middleware composition; change Webrick separately only if required. Protected policy changes require a coherent compiled generation; any optional dynamic overrides require explicit policy, audit and revision, never weaken mandatory compiled restrictions.
- Explicit deployment-time discovery and synchronization of declared permissions from route/method/controller/service catalogs. Candidate CLI names auth:permission:discover, auth:permission:sync --dry-run, auth:permission:list (final names follow existing command conventions). Deterministic deduplication, validate conflicting declarations, preview create/update/unreferenced entries; never auto-grant, silently rename, or delete permissions/assignments because a route disappears. Mutation requires authorized explicit execution, bounded atomic writes and audit. Discovery is build/CLI-plane only, not runtime.

#### AZ-03 — Scope, organization, tenant, team, group and realm model (AUTH-06/10/11)

- Account = stable identity; role = permission bundle; group = account collection for bulk role/permission assignment; organization = organizational security boundary; tenant = data isolation boundary; team = collaborative membership scoped to an organization/tenant; realm = security trust partition. Prefer one unified typed authorization scope model over parallel tables for every scope kind. Organization and tenant are not assumed identical; establish explicit mapping and parent rules. Groups may be independent or team-bound, not necessarily nested under teams. Roles may be global catalog definitions or scope-owned; global definition is not a global grant.
- Support optional organizations, tenants, teams and groups, membership administration, scope switching and scoped assignment. Same account can be administrator in A, auditor in B, developer in team X and viewer in team Y. Membership alone does not imply authority; a role or group assignment must be applicable to an active membership and selected scope. Define explicit inheritance of scope permissions (default no cross-scope propagation); global authority must be deliberate, not inferred from missing/null scope. Resolve membership/scope from trusted request/execution state and verify exact ownership; route/body/header scope is a selector only, never evidence. Reject unknown, inactive, missing required or foreign scope; no accidental fallback to global authority. No cross-tenant group membership or assignment references.
- Authentication mechanism (password/session/JWT/PAT/OAuth/passkey) differs from security realm (customer/admin/service/partner) and authorization scope. Reuse permission catalog across compatible mechanisms, no duplicate guard-name definitions solely for transport; realm and credential audience/abilities restrict rather than expand authority. Specify realm membership, principal/credential binding, explicit realm switching and realm-local identity rules before implementation. Service principals must use explicit authority, not implicit account privileges.
- Active scope/realm/principal and memoized results live in InterMix execution scope, compatible with Runwire concurrency. No mutable process-global team selector, singleton-held principal, stale loaded membership or cross-request leakage. Scope switch invalidates local authority; nested operations restore original context, cancellation/exception cleanup clears it. Keep single-app mode simple and optional features off by default where feasible; no additional membership queries when no scoped policy is selected.

#### AZ-04 — Decision, delegation and audit semantics (AUTH-05/07/08)

1. Validate current principal/credential, account status, epoch and selected realm. Resolve trusted tenant/team/resource scope and validate membership and applicable policy context.
2. Collect applicable direct, role-derived, inherited, group-derived and scoped/delegated grants and denies; ignore expired/revoked/inactive assignments. Explicit deny overrides any applicable allow, including wildcard, inherited, group or delegated allow. Absent applicable allow denies. Invalid/failed backend or missing required scope denies.
3. Enforce resource ownership/policies, realm, credential audience/abilities, MFA/step-up assurance and other mandatory constraints as intersections; neither wildcard * nor super-admin bypasses them. Super-admin is explicit configured policy, not magic role-name or unconditional before-hook. Gates/hooks cannot grant around mandatory boundaries. Document policy/deny precedence and reason codes consistently across HTTP, CLI/services and OAuth.
4. Temporary role/permission/group assignments and scoped grants use bounded validity, exact scope, trusted time and explicit revocation. Delegation must be narrower than the grantor's current effective authority (including expiry/realm/resource and token/assurance limits); define revalidation/revocation when underlying authority is lost, prevent cyclic or transitive escalation. Impersonation remains explicit authorized actor/target-bound policy. No client-provided actor attribution.
5. Audit role/permission/catalog, inheritance, group membership, scope membership, assignment/sync, delegation, scope/realm switching and administrative revocation with safe actor/target/scope, action, outcome and reason; do not leak credentials. Define atomic durable mutation/audit semantics or explicit reliable delivery ownership; denied authorization auditing remains bounded.

#### AZ-05 — Relational model and performance (AUTH-09/10/11)

Candidate logical tables: existing auth_roles, auth_permissions, auth_account_roles, auth_account_permissions, auth_role_permissions, auth_grants; optional auth_role_inheritance, auth_scopes, auth_scope_memberships, auth_groups, auth_group_memberships, auth_group_roles, auth_group_permissions. Names and physical model remain subject to coordinated schema design; avoid redundant tables, polymorphic unchecked foreign keys or duplication of application-owned organization/team business records. Assignment edges carry appropriate allow/deny effect, scope/realm, validity/expiry and attribution where needed. Model uniqueness for global vs scoped identities across five engines (do not rely on nullable unique keys to prevent duplicates); indexes for account→effective authority, reverse lookup and active/expiry paths; parent and same-scope integrity, safe deletion, retained audit and clear optional feature ownership. Route-to-permission mappings compiled by default, not a mandatory DB table.

Resolve lazily with native indexed DBLayer existence/semi-joins and bounded projections rather than materializing all role/permission metadata. Bounded cycle-safe traversal only when inheritance enabled; benchmark alternatives rather than premature recursive wrappers or closure tables. Efficient wildcard lookup and execution-local memoization keyed by account/principal, epoch, realm, scope, relevant policy/credential and authority revision; invalidate on mutations and scope switches. No cross-request cache unless authoritative revision/atomic invalidation and failure policy guarantee required revocation semantics. Never retain stale allow on store failure. Public routes incur zero RBAC database queries; unscoped default avoids optional membership overhead. Preserve existing native owner/capability boundaries.

#### AZ-06 — Acceptance and sequencing (AUTH-13/14)

Design logical identity/scope/assignment contracts before dependent schema or API changes. Roll coherent sub-batches (catalog, route policy, scope/group, decision semantics, relational changes, query optimization, tests); one batch one commit; review affected files and synchronized plan/ledger evidence; mandatory hosted CI before claiming acceptance. Test direct/role/group inheritance and deny conflicts (including wildcard), invalid names and cycles, any/all/role-or-permission, method/path/HEAD/OPTIONS matching, inherited route group and controller restrictions, service/field policies, no silent sync deletion/grant, resource mismatch, unauthorized scope switching, same-account multi-tenant/team, realm/credential separation, absent/global scope uniqueness, expired/revoked assignments, delegation authority loss, concurrent grant/revoke/sync, cross-engine FK/collation/constraint behavior, worker/fiber isolation and query budgets (public zero, no unused optional scope resolution). Preserve current negative and successful regressions. No generic policy DSL, arbitrary ABAC interpreter, admin UI or Laravel dependency. Advanced OAuth protocol extensions remain separately approved; FS87 and B18–20 remain deferred. This expands the active AUTH queue, not a parallel implementation track.


### AUTH-01a — Account verification evidence on destination change

- Incoming `d64fc1fbe4bfbfd5bdfab472beaf0171bc249444`. Identity model direction: stable account ID, typed independent identifiers and verification evidence, explicit account lifecycle and security epochs, credentials and optional memberships separated logically. Preserve lightweight single-identity path; no destructive schema changes until coordinated AUTH-10/11. Trusted import/store operations distinct from public request-bound proof. Define account status versus verified identity semantics, identifier ownership, normalization/collation, uniqueness and atomic mutations before broader model changes.
- Source finding: a recovery address change advanced the epoch but accepted caller-supplied old verified_at/email_verified metadata, including address restoration through save. Clear both markers on changed authoritative email in account value mutation and both persistence stores. Same address retains supplied metadata and unchanged epoch. Explicit password update epoch invalidation predicate made clear without altering intended behavior. Regression assertions for memory and the existing five-engine PAT/account persistence dataset. Does not yet normalize verification evidence, make VerifiedMiddleware proof-based, or prevent trusted same-address metadata import; those remain AUTH-01b/02 and OIDC claims review. No claim of external exploit.
- AUTH-01a implemented; hosted acceptance pending. Impacted paths (baseline ledger entries remain historical until verified):
  - `src/Auth/Account/Account.php`: `1fc07f79908817516811ee66567a094d8dab7bdb` → `984bfbf51ced42dbf55a7767f8b1f4fe18d80bc8`
  - `src/Auth/Support/InMemoryAccountStore.php`: `b954fb29a449aaea055da37b968e0f2b0764d212` → `795348996523f0dcad06a17d3d40b7cb7cbe4849`
  - `src/Auth/Adapter/DBLayer/DBLayerAccountStore.php`: `f51e1cc00a61bd3c8001d22556828ee1db8f604c` → `401c0419898dc1ef7bc68bc0a8bf1fe5a9102bc9`
  - `tests/Feature/Foundation4SecurityBoundariesTest.php`: `872675af846c50a6f9e25c46efce66ed5091bf4a` → `e5d6d1a0bdb4d1530a938c1257bc2f2652b0efd5`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `403c43a2fffc65d6eb9d53743e8b1492657208c3` → `3bea849d81b64ca5c24f489e6b34ce37193b0da5`
- Next: complete typed identity and verification model, account status transitions and account administration; integrate proof-bound verification and OIDC claims consistently. No additional optional protocols or release actions authorized.

### AUTH-01b — Destination-bound verification evidence

- Incoming `13865c67fca360d3d3e47550667e386f7c52c689`. AUTH-01a run [49081105341](https://github.com/infocyph/Foundation/actions/runs/49081105341) passed three analysis and four QA lanes; two QA lanes cancelled by newer head, no full acceptance claim.
- Reserve verified_at, verified_email and email_verified against ordinary account creation/profile updates and existing-record save; preserve authoritative stored evidence on same-destination mutations, clear it on destination change. Store verification binds canonical email plus positive verified_at; imported unbound timestamps/booleans do not satisfy verification. Raw initial store imports remain trusted; final typed relational storage and import validation are pending AUTH-10/11. AccountManager::markVerified remains trusted admin operation, not request proof. VerifiedMiddleware requires active account and bound email evidence; OIDC projection uses the same canonical email and evidence, omits unverified boolean claim. Existing per-account epoch/replay contracts retained. No new migration or unrelated optional features.
- Added memory and native SQLite regressions for forged metadata, same-destination preservation, changed destination invalidation and consistent OIDC claims. Hosted acceptance pending; middleware end-to-end and full typed identity contracts remain open. Changed paths:
  - `src/Auth/Account/Account.php`: `984bfbf51ced42dbf55a7767f8b1f4fe18d80bc8` → `e7a25bd933a037a7b85b7e093b7f3d5dddd4f688`
  - `src/Auth/Support/InMemoryAccountStore.php`: `795348996523f0dcad06a17d3d40b7cb7cbe4849` → `c5c7760060947668fe0779329234211fc865b82b`
  - `src/Auth/Adapter/DBLayer/DBLayerAccountStore.php`: `401c0419898dc1ef7bc68bc0a8bf1fe5a9102bc9` → `75eb4a425609bc58018dde9d170b7c4ba9ed841d`
  - `src/Auth/Account/AccountManager.php`: `f90385f8dfbaa0d730c630ec4d8b7bdf1f1d1d13` → `e34e2133dcb591b989ad68595b044c8678b22243`
  - `src/Http/Middleware/VerifiedMiddleware.php`: `f6b78a8c123e5be1510126e9c515dee7c39b8bb0` → `869d290aabcced2f8e61672b58e09b773891cdc1`
  - `src/Auth/Adapter/Epicrypt/Oidc/FoundationOpenIdClaimsProvider.php`: `8d18a8e61aa0e58e3f36337dc99aa482b9821125` → `022d52b6db480baff287af748c2042d5bb028516`
  - `tests/Feature/Foundation4SecurityBoundariesTest.php`: `e5d6d1a0bdb4d1530a938c1257bc2f2652b0efd5` → `c904d18e1abe9e2e8cad1e3ecfc91519e08fec31`
  - `tests/Feature/EmailVerificationDestinationRaceTest.php`: `766c795bf0611e114a644efbf3882956468ca5eb` → `dc98c548710af9dd5840b00700199c459ca47eb3`

### AUTH-01b-R1 — Restore verification regression parity

- Incoming `08929b96f9eef51cfcdcd39374507a0812030b0f`. [Failed run 49082924418](https://github.com/infocyph/Foundation/actions/runs/49082924418): PHPStan complexity 13 in updateExact; three Pest failures (native verification idempotence, request consumption rollback, OAuth verified middleware fixture). Native JSON object ordering can differ; compare sorted top-level metadata keys with strict values before declaring a no-op. Extract the existing metadata-preservation operation to keep the transaction method bounded. Positive OAuth fixture supplies explicit destination-bound evidence; mismatched identity regression retained. Existing repeated-verification and request-consumption integration tests remain intact.
- Changed paths: `src/Auth/Adapter/DBLayer/DBLayerAccountStore.php` `75eb4a425609bc58018dde9d170b7c4ba9ed841d` → `14e320389f8cfd0f98206f1bfc8dc45171768ac1`; `tests/Feature/OAuth21PrincipalCompatibilityTest.php` `e7615d742d3cd5e5b2b338e78667d7143d7d9170` → `2712234b8e394228143f3f7a2fade67dd64ab10d`. Hosted acceptance pending; no analyzer suppression or gate changes.
- DBLayer 6.41.1 published. Released docs and CheckPredicate/Blueprint/ColumnDefinition/SchemaManager APIs inspected; AUTH-DDL-02 must account for SQLite explicit row-lock rejection, stricter claim eligibility, ordinary table introspection, exact native CHECK text and binary length semantics. Do not blindly raise floor until compatibility changes are understood.

### AUTH-DDL-02a — DBLayer 6.41.1 mutation-lock compatibility

- Incoming `52a717c3eb43c9ed4ec012bd8e3da3ae740d0e0f`. Released DBLayer 6.41.1 rejects SQLite row lock clauses. Auth's existing native network row locks must remain; on SQLite explicitly reserve the writer in the owning managed transaction using a zero-row UPDATE on the accounts table before mutation reads. No row is updated or trigger fired. Keep previous early account reservations, exact row checks and transactional CAS/replay. A stale snapshot or competing writer fails/retries the owning transaction; no unlocked check-then-write. PHP 8.4 retained; DBLayer's native immediate/exclusive PDO transaction modes require PHP 8.5+, so not assumed. The helper is internal, Auth persistence only, not a generic SQL layer. SQLite incurs an additional reservation statement per selected mutation read until contention tests qualify eliminating redundant reservations.
- Screened all 27 Auth DBLayer adapter files for lockForUpdate. Routed 22 affected files' mutation reads through the helper (native network locks unchanged). Added SQLite owning-transaction and unchanged-epoch regression, preserve existing real contention tests. Hosted evidence pending. Remaining compatibility: dependency floor (currently ^6.4), stricter atomic claim eligibility, native constraint session enforcement, query alias/prefix semantics, migration recovery; inspect non-Auth DBLayer callers and fixture assumptions. No live new schema activated.
  - `src/Auth/Adapter/DBLayer/DBLayerStore.php`: `06dade5d9b350a3ba0af94682b8a3ded61926784` → `585ba0647aaabdc4e81b5edfc649e9a51cb29ecc`
  - `src/Auth/Adapter/DBLayer/ClockedDBLayerStore.php`: `688d8d07ccc2e7cb7b2b0901fc07c4ecfea45551` → `f16dd58f690fa42edcdc6f2248028e308e53a2c2`
  - `src/Auth/Adapter/DBLayer/DBLayerAccountStore.php`: `14e320389f8cfd0f98206f1bfc8dc45171768ac1` → `9d19a810804cc2c24d752db3e3f257990f54ee23`
  - `src/Auth/Adapter/DBLayer/DBLayerConsumableStore.php`: `11cf5379390392a1c79d8a003531136bf22a6d1a` → `e742b918238697baad86226ea14e6155557b034f`
  - `src/Auth/Adapter/DBLayer/DBLayerDeviceStore.php`: `efa80fd4e172957cba29095f3eb96ccb6072eddf` → `0aa97bfc8036cd0d9edaa84411f27269dfee390f`
  - `src/Auth/Adapter/DBLayer/DBLayerEmailVerificationStore.php`: `408e48de9f5eb3844bbe77a976e09ca640202a33` → `bdec61f17efe3aa84924b9fc37efd33e09edb982`
  - `src/Auth/Adapter/DBLayer/DBLayerEpicryptPersonalAccessTokenStore.php`: `a8eaf7f9f60393a9421ee5d267807a93957e9b53` → `bd6d66f76a21cc063251353107e9140653ecb16a`
  - `src/Auth/Adapter/DBLayer/DBLayerFamilyTokenStore.php`: `930dd6fd43acd92b6056158eecfd5a0258050b9a` → `7a85b1f4eb53d94a63030d8d10f4c5295fd2eb39`
  - `src/Auth/Adapter/DBLayer/DBLayerGrantStore.php`: `cff10d578d02157160a045cbe3df3127cc99f414` → `3d101d0b85039523080e465cf29c9508558abe58`
  - `src/Auth/Adapter/DBLayer/DBLayerLockoutStore.php`: `259c6d4a9fa5c2c43084c1f2aa2ca6b116d93057` → `de0601c272a920ea7cb8037ead071d3a3e3ebc6a`
  - `src/Auth/Adapter/DBLayer/DBLayerMfaFactorStore.php`: `7903ac22e91e9dc988d8b1eaf58d8629fe4e3d46` → `3ad07863b59aee245d74a529d433aa133959f946`
  - `src/Auth/Adapter/DBLayer/DBLayerPasskeyCredentialStore.php`: `8fe56558b21b46d09d7214bed45f01528813e3c9` → `d9595dd8896f23ef7d507e283b4fd432ba37b824`
  - `src/Auth/Adapter/DBLayer/DBLayerPasswordResetStore.php`: `5d4b0efef98b281ab263706758e1ae77e90ecd02` → `dad02b0cf4102b21ea3e0c56a6ab4f34ec41fd7f`
  - `src/Auth/Adapter/DBLayer/DBLayerRefreshTokenStore.php`: `1460c5df03f717bfaacdd90c9c58d69a3c65ec3d` → `240a880b6b62e3a79b00d07cfebec38fa17e3d03`
  - `src/Auth/Adapter/DBLayer/DBLayerRememberTokenStore.php`: `7b0933d53879dd0b6ed7fd6b4b8520c4fc2418fe` → `971e7a95936dc19caebabc3c838230451f5e70a6`
  - `src/Auth/Adapter/DBLayer/DBLayerSessionStore.php`: `c56bbf2b486c6870d5fdd61bd396885e14b54247` → `ce34a80d94cfe809677bffd09cc6fc5176a836e6`
  - `src/Auth/Adapter/DBLayer/OAuth/DBLayerEpicryptAccessTokenStatusStore.php`: `c1ff8e6033e85f074cc6ffec21289eadedec2bdc` → `60a0cb99e36892650b0134acf45c7595674b1efd`
  - `src/Auth/Adapter/DBLayer/OAuth/DBLayerEpicryptAuthorizationCodeStore.php`: `fd04e25798a629770678cad7a01c09c3d360dc9f` → `03f9492b1aa16692813eef27b60ecbeb41d7474b`
  - `src/Auth/Adapter/DBLayer/OAuth/DBLayerEpicryptOAuthAuthorizationStore.php`: `132d98ad21f5891be152a80d8a27015b8d4dd3fd` → `88e112ae30508f0253204e17790e29e0c73ae4dc`
  - `src/Auth/Adapter/DBLayer/OAuth/DBLayerEpicryptRefreshTokenStore.php`: `d7e5ed0310a117b53c064c203fae8be03e6e54a8` → `32733d70f62debb167ddab14f0aa9243e69149e7`
  - `src/Auth/Adapter/DBLayer/OAuth/DBLayerOAuthClientStore.php`: `c4cde7a7d12802da54fe9e6d884ad299b7f99c7d` → `dbc2252b7c9c955160d7a059e30ff41db817c681`
  - `src/Auth/Adapter/DBLayer/OAuth/DBLayerOAuthConsentStore.php`: `7f96832e4ce4e0f3cfd25ac4351fd91b913da6bd` → `ff54afa1d33c155a9a5024dcb3b2b151e13e36fb`
  - `tests/Feature/Foundation4AtomicAuthFeedbackTest.php`: `79c95c10dbac84c1469d67f7a3b5460f3b3d1692` → `b0b7f5162be6c9d0186808808d83824c1745b3d6`

### AUTH-DDL-02b — Adopt DBLayer 6.41.1 floors and native schema contracts

- Incoming `6ed07ab94815608c5a00acc1c1316b934af5af5d`. [AUTH-01b-R1 run 49208631434](https://github.com/infocyph/Foundation/actions/runs/49208631434): all three analysis lanes success, PHP 8.6 lowest Pest passed, Pint ordered_class_elements in DBLayerAccountStore; reorder private helper alphabetically. Stable QA exposed SQLite row-lock rejection (addressed in 02a); superseded run not acceptance. No gate weakened.
- Composer dev/conflict, module catalog and architecture, consumer workflow package requirements, active module docs and version-dependent test fixtures synchronized to ^6.41.1. DBLayer still optional in core. Historical FS87 migration guide remains deferred. [Native capability intake](foundation-auth-schema.md) maps released CHECK/collation/binary/inspection/recovery APIs and limitations; no further DBLayer feature blocker confirmed. Verify remaining compatibility in mandatory hosted suite and complete native DDL before schema activation.
  - `composer.json`: `a0def342d792ff5a0bcb3d646267552a76ead1c5` → `9c9bb417991ce5b81b6527dfb401388db1447bdf`
  - `src/Module/ModuleCatalog.php`: `35c455466254a2d88e5b9e1e71d9046aaa69d6cb` → `43cf6fa37a9be65be8c2249b5401269a6be3367c`
  - `src/Module/ModuleArchitectureCatalog.php`: `6af16e7c10aec41bf2d62392c03fe1a468c8903b` → `2c853f18a9dcac28b2ce00ca953a14c3eba1d375`
  - `tests/Feature/ModuleCatalogModelTest.php`: `d9ad3ad7227697556ebae90fc34699e4d9a1771f` → `175be28c071f3424065766716dcde26edbc94ba3`
  - `tests/Feature/ModuleFeaturePlannerTest.php`: `11fdbb69b2ce7113b068999d6d1d47a1a5817a3a` → `a1e6998a748607469aec808b6bf77507b9796877`
  - `tests/Feature/ModuleLifecycleIntegrationTest.php`: `4708a095d1e6341629bd7ad5af4d2f6ddaafa6e6` → `b937c648947d7fa457b7349d43a0e46bb643b13e`
  - `tests/Feature/ModuleSpecialistDataGraphTest.php`: `c9ebb5c8ec97027de7ad05f1d5583b0597bd315d` → `ed20e57395ccf7d1002061bd0d2db9ed7821cfdb`
  - `.github/workflows/security-standards.yml`: `27234db256545f34a73a5d7c4e3e86f11341b559` → `504a3a2e62832547666804632eb25bfab5828c1a`
  - `docs/modules.rst`: `668e5e0fa8464834a1c9fd1b6f4ddf9ac45685b5` → `8ba7a3eee0243e9646f7fdd0abf3650d62b6bad3`
  - `tests/Feature/ModuleFeatureCommandSnapshotTest.php`: `f3edc57797c7de63aff84b24d8f4f63da2c8fe00` → `0295c215d063ec469b4d4fd4533cdd99c7fc2b3e`
  - `tests/Feature/ModuleFeatureLifecycleExecutorTest.php`: `fe3ba1d8d439e57770f9c4d0a2049aafb03f7d9d` → `bd017660845f952400e5249aa7684723f0581541`
  - `tests/Feature/ModuleStateResolverTest.php`: `a96538b6721a7d54e554cebf38930c2763fa2d96` → `0e6d96815e1c736d7ebd9a5302c781fcf13c298a`
  - `tests/Feature/Foundation4ComposerPublicationRaceTest.php`: `b437d514c98d7ef646777ac6e18d91b96821a639` → `78f0364548b161c2bff1c352c5996aecaac4a6c3`
  - `src/Auth/Adapter/DBLayer/DBLayerAccountStore.php`: `9d19a810804cc2c24d752db3e3f257990f54ee23` → `7440b880d658704a3f8a0251e0a6b8fdd9f0d7d5`
  - `docs/data/database.rst`: `d426dcf8f6060164494f1c7ba9e668a0ca751426` → `f706e67989b2b0f1c03fdf083cdf95e94c805edf`
  - `qa/plans/foundation-auth-schema.md`: `833f1f0144da16b87abf43f64f7ad493acba90ee` → `900f85249613f48ccd57b0956019c6292090f1aa`

### AUTH-DDL-02c — Reservation test type correctness

- [02a run 49209243544](https://github.com/infocyph/Foundation/actions/runs/49209243544) reported one PHPStan diagnostic in all three analysis lanes: Connection::transaction returns mixed; assert array before offset inspection in the SQLite regression. No cast/suppression. QA jobs cancelled by newer head. `tests/Feature/Foundation4AtomicAuthFeedbackTest.php` `b0b7f5162be6c9d0186808808d83824c1745b3d6` → `ee776ee916ca75889238f0d0a5312b0295266bc6`. Remaining exact-head qualification pending.

### AUTH-DDL-03a — Native identity DDL

- Incoming `02cd33d6dd64056448b587940501640d9ad7ffc3`. Seven of 49 candidate tables now declared via native DBLayer 6.41.1 Migration/Blueprint: auth_users, auth_realms, auth_accounts, auth_user_accounts, auth_account_identifiers, auth_account_primary_identifiers, auth_account_credentials. Existing live installer remains unchanged; isolated qualification first. Named CHECKs, compound PK/FK ownership, NO ACTION, explicit collation for canonical text keys and bounded binary normalized identity bytes with length discriminator; source/reference SQL synchronized. No unverified claim of exact character collation or DB-wide cross-row graph policy. Five-engine integration tests create isolated prefixed namespace, exercise native constraints and rollback; hosted acceptance pending. Next: finish compatibility QA and remaining authorization/authentication/security/PAT/OAuth/federation DDL batches, structural readiness, then coordinated live activation and stores. No destructive data reset.
  - `src/Database/AuthSchema/AuthIdentitySchema.php`: `new` → `8205153bfaecd82beb0c3a8e0d6628b7f29bd3e3`
  - `src/Database/AuthSchema/AuthTables.php`: `9c2fe23b7f865cf6c8b43586a6694330768fcd5a` → `ac716b361d8a8c8e9645f7c9816c7f74a39f2d42`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `3bea849d81b64ca5c24f489e6b34ce37193b0da5` → `b97f830bb5919ef49bb8d972b46a8170da67265e`
  - `qa/plans/foundation-auth-schema.md`: `900f85249613f48ccd57b0956019c6292090f1aa` → `d7ef1d541e2e1f22ffb7b07ee788511e4249f946`
  - `qa/plans/foundation-auth-schema.sql`: `6b039f324fb354be3221b718f43c2bde7bec9eca` → `90c04c8bcafa9d6a3796e198068823dcc26d28e0`

### AUTH-DDL-02d — Restore mandatory gate and isolated SQLite OAuth mutation ownership

- Incoming `5580048fff8fbeea9d1202e2cdadfe7899c1edf7`. [Security & Standards 49210141839](https://github.com/infocyph/Foundation/actions/runs/49210141839): 16 success, nine failed, five extended skips in observed job inventory. Representative PHP 8.4/8.5 QA logs show stale DBLayer floor and isolated OAuth consent failure; Psalm reports missing ConnectionException declaration in identity collation; Pint reports DBLayerStore ordering/braces.
- CORE-01 / FLOW-02 / SEC / DATA: retain native network row locks and SQLite owning transaction, reserve writer on actual concrete mutation table instead of assuming accounts exists. Zero-row DELETE uses validated prefix-aware table identity and a fixed false predicate; no row changes or row triggers. Existing isolated OAuth regression explicitly asserts absence of accounts table; existing account epoch/transaction regression remains. PHP 8.4 support preserved. Raw fixed SQLite reservation is necessary for current deferred transaction API; no generic SQL engine. Native immediate mode remains PHP 8.5+ only. No throughput claim.
- COMPAT / TYPE / CONFIG: align stale Composer floor assertion and declare native exception; reorder protected methods and normalize multiline control braces. No gate or fixture relaxation.
- EXEC-03: source reviewed, mandatory hosted verification pending. Ledger records touched paths with current reviewed blob; unrelated stale paths remain for AUTH-14. No live schema activation, release or merge.
  - `src/Auth/Adapter/DBLayer/DBLayerStore.php`: `585ba0647aaabdc4e81b5edfc649e9a51cb29ecc` → `740d9e8bdbb070e84cca861b649eb98fd2f2428d`
  - `src/Database/AuthSchema/AuthIdentitySchema.php`: `8205153bfaecd82beb0c3a8e0d6628b7f29bd3e3` → `09f42c96bfd7173b8147a3f4d6fb98256296457b`
  - `tests/Feature/ConfigCacheIntegrationTest.php`: `c9ac652bd50abacd980a005fc3103c020ca865ac` → `5038695b4c8135df099a2349f2721f1282ecd598`
  - `tests/Feature/OAuth21PersistenceAtomicityTest.php`: `9742ccada9cefe91cbfecfe0666ac519babda164` → `68cb3df9a88fa20293c78edf1c20d795653067e9`

### AUTH-DDL-03b — Native scopes and membership foundations

- Incoming `0883d9682ff3b7efe5ebeab8cd35eb70989f6a8e`; CORE-01 / STRUCT / DATA / SEC / COMPAT: share native collation and deterministic CHECK names in AuthTables, declare three scope tables in isolated migration; retain existing installer and data. Same-realm composite FKs, explicit root, status/expiry checks, reverse rollback and five-engine positive/negative tests. Graph cycles and root policy remain service-owned. Hosted acceptance pending (EXEC-03). 10/49 declared.
  - `src/Database/AuthSchema/AuthTables.php`: `ac716b361d8a8c8e9645f7c9816c7f74a39f2d42` → `0264bf1c19d7da466420acc90a521e57b84622a4`
  - `src/Database/AuthSchema/AuthIdentitySchema.php`: `09f42c96bfd7173b8147a3f4d6fb98256296457b` → `1e9a3e6d146737c16eb044d52833a6df33f8276e`
  - `src/Database/AuthSchema/AuthAuthorizationSchema.php`: `new` → `d2923ed3417f380f2c6194c5c61a70d6819391a4`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `b97f830bb5919ef49bb8d972b46a8170da67265e` → `682691ab4c5d3fb5c967f6c5e184711fe61e783c`
  - `qa/plans/foundation-auth-schema.md`: `d7ef1d541e2e1f22ffb7b07ee788511e4249f946` → `2e737d60318cfd818d0eccc601b98aefdaca49e8`

### AUTH-DDL-03c1 — Group membership constraints

- Incoming `ac3ac3c3ecdd34ec5ffeebdefc75d05667741b2c`; DATA / SEC / STRUCT: scope-bound groups and membership composite FKs, unique names, status/expiry checks, reverse rollback; five-engine fixture now exercises missing membership and mismatched scope. Service-level activity intersection remains open. 12/49 declared; hosted acceptance pending; live installer unchanged.
  - `src/Database/AuthSchema/AuthTables.php`: `0264bf1c19d7da466420acc90a521e57b84622a4` → `ef924223583e0fb4deef3d365a4cb5efb68ea408`
  - `src/Database/AuthSchema/AuthAuthorizationSchema.php`: `d2923ed3417f380f2c6194c5c61a70d6819391a4` → `b2012bb838b58b909aa8867b803bd513276c7210`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `682691ab4c5d3fb5c967f6c5e184711fe61e783c` → `b8dde06137fa70af2c9f1ac4f8658ffdfa8df4bf`
  - `qa/plans/foundation-auth-schema.md`: `2e737d60318cfd818d0eccc601b98aefdaca49e8` → `152a6a3bcaa5f840dfc47b1cdecac035fda7a8db`

### AUTH-DDL-03c2 — stage scoped role and permission catalogs

- Incoming `6541062bb5944f8a456071f2b42e6fbc8cd9198a`; CORE-01 / DATA / SEC / STRUCT: native catalog migration owns role/permission tables separately from scope graph; scoped role names, global permission names, realm-bound FK, reverse reset; five-engine fixture verifies duplicate and cross-realm rejection. Prior recovery run 49211593742 completed success with all six QA and three analysis jobs green. 14/49 declared. Hosted exact-head acceptance pending. No live installer change (EXEC-03).
  - `src/Database/AuthSchema/AuthTables.php`: `ef924223583e0fb4deef3d365a4cb5efb68ea408` → `213635704d07dff2d035234cec5ccf7447bedfcd`
  - `src/Database/AuthSchema/AuthPermissionSchema.php`: `new` → `7a7165bef12e605e4f6e77a67b0fef3b0cd254e7`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `b8dde06137fa70af2c9f1ac4f8658ffdfa8df4bf` → `9af180065350b5951667e88dc97dff2df258a60c`
  - `qa/plans/foundation-auth-schema.md`: `152a6a3bcaa5f840dfc47b1cdecac035fda7a8db` → `147492a790d73963472ca9473f817009cfa697cc`

### AUTH-DDL-03c3a — stage direct account and role permission assignments

- Incoming `6ae57f0b361b918f76235de9d8b893249b693d36`; DATA / SEC: three assignment tables, same-realm role FK, exact scope membership, allow/deny constraints, expiry checks, reverse indexes. Allow and deny may coexist; evaluation precedence and role provenance remain service rules. Fixture rejects invalid effect, expiry and missing scope membership. 17/49 declared. Hosted exact-head acceptance pending. No live installer change (EXEC-03).
  - `src/Database/AuthSchema/AuthTables.php`: `213635704d07dff2d035234cec5ccf7447bedfcd` → `a17353a2a9388f5da4eff94cc67377533de16f36`
  - `src/Database/AuthSchema/AuthPermissionSchema.php`: `7a7165bef12e605e4f6e77a67b0fef3b0cd254e7` → `4b38c392c026f8f658f02b5eabd1342339f1ce3c`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `9af180065350b5951667e88dc97dff2df258a60c` → `f386d3d17acd0380eb3f44db32489d3dc28d2178`
  - `qa/plans/foundation-auth-schema.md`: `147492a790d73963472ca9473f817009cfa697cc` → `08e1d99371d0223581c4c6b7baae9da45ba3dc7b`

### AUTH-DDL-03c3b — stage group role and permission assignments

- Incoming `d51f14eb3fe47c021833ed900da603f66844c6bb`; DATA / SEC: native group-role and group-permission joins, composite realm/scope FK, effect and expiry predicates, reverse indexes. Group activity, effective membership, grant authority and deny precedence remain service-owned. Fixture exercises scope/realm mismatch and invalid effect. 19/49 declared. Hosted exact-head acceptance pending. No live installer change (EXEC-03).
  - `src/Database/AuthSchema/AuthTables.php`: `a17353a2a9388f5da4eff94cc67377533de16f36` → `25a7697548b352be37639b9bca41a62aae66a627`
  - `src/Database/AuthSchema/AuthPermissionSchema.php`: `4b38c392c026f8f658f02b5eabd1342339f1ce3c` → `d8a45a396c4f3460d62ffabc2b9cfee8b7b1b524`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `f386d3d17acd0380eb3f44db32489d3dc28d2178` → `8518979554989865ba371d64f8e6c9959d5b654e`
  - `qa/plans/foundation-auth-schema.md`: `08e1d99371d0223581c4c6b7baae9da45ba3dc7b` → `24f787b8dbac0cb2aa305c51ef1e9c22a27bfca9`

### AUTH-DDL-03c4 — Role inheritance and resource grants

- Incoming `f9c6c06aef04fc9e3e53e7f2d34d8dedc77e2e89`; DATA / SEC / STRUCT: same-realm inheritance edges with self-edge rejection, resource grants with paired nullable resource selector and membership FK, reverse and expiry indexes. Multi-edge cycle prevention, compatible scope provenance, grant authority and bounded effective evaluation remain atomic service rules. Authorization DDL 14/14 declared; 21/49 overall. Hosted exact-head acceptance pending. No live installer change (EXEC-03).
  - `src/Database/AuthSchema/AuthTables.php`: `25a7697548b352be37639b9bca41a62aae66a627` → `0b2a2caae30b6b1c79ad323d1cacdb5ca286aea3`
  - `src/Database/AuthSchema/AuthPermissionSchema.php`: `d8a45a396c4f3460d62ffabc2b9cfee8b7b1b524` → `bac4474c63253aee78a47f1e7c895983fa1f2f47`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `8518979554989865ba371d64f8e6c9959d5b654e` → `b38f01dc8aeaa87342c9283408fece0686657cc5`
  - `qa/plans/foundation-auth-schema.md`: `24f787b8dbac0cb2aa305c51ef1e9c22a27bfca9` → `e58d903bc4ac4a272a5973dae6240b2ff0158be8`

### AUTH-DDL-03d1 — Native device, session and challenge schema

- Incoming `0a0529357ff15a8b9b08f2e0bfbcd04f0ed310cd`; DATA / SEC / STRUCT: dedicated session migration owns dependent device, session and assurance challenge state; positive epoch and expiry checks, composite account ownership FKs, reverse/expiry indexes, reverse reset, five-engine positive/negative fixture. Current epoch validation, proof consumption, purpose and assurance transitions remain service-owned. 24/49 declared. Hosted exact-head acceptance pending. No live installer change (EXEC-03).
  - `src/Database/AuthSchema/AuthTables.php`: `0b2a2caae30b6b1c79ad323d1cacdb5ca286aea3` → `ee80b5fc66d39c654e8620b8a74b2a72c2d941c9`
  - `src/Database/AuthSchema/AuthSessionSchema.php`: `new` → `55d40fe1fb954f58a059067b3a6b84bd13b7e2d9`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `b38f01dc8aeaa87342c9283408fece0686657cc5` → `a2b4466cf7652871a9a7bf09bcc2eab472030f38`
  - `qa/plans/foundation-auth-schema.md`: `e58d903bc4ac4a272a5973dae6240b2ff0158be8` → `153a77f524822bc850c87daee59519e7826f5fed`

### AUTH-DDL-03d1r — Scope self-reference portability and ordering

- Incoming `a8473d19b9f40520635e7fd445126cfd2757e28a`; [run 49213750195](https://github.com/infocyph/Foundation/actions/runs/49213750195), jobs 151399487245/151399487310: four network-engine DDL failures at self FK CREATE, SQLite passed, Pint AuthTables ordering failed; analysis passed. DBLayer 6.41.1 SchemaGrammar::compileCreate emits unique indexes after CREATE; inline composite primary key supplies the referenced key at CREATE, with globally unique id retained. DATA / SEC / FLOW-02: no weakened FK or detector, no raw DDL, fixture adds PK and global uniqueness assertions, reference SQL aligned. Hosted acceptance pending (EXEC-03).
  - `src/Database/AuthSchema/AuthTables.php`: `ee80b5fc66d39c654e8620b8a74b2a72c2d941c9` → `2d9a98d5ebce10fb8f45b5de91f177a64bf267a5`
  - `src/Database/AuthSchema/AuthAuthorizationSchema.php`: `b2012bb838b58b909aa8867b803bd513276c7210` → `9e9172a3dcc4b938d82e1a768f2784d66f027607`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `a2b4466cf7652871a9a7bf09bcc2eab472030f38` → `4c8a5a506ab25a67ef373035efb127ca6a3a7856`
  - `qa/plans/foundation-auth-schema.sql`: `90c04c8bcafa9d6a3796e198068823dcc26d28e0` → `fb0aaa96720ec67886b44ee929fdbd71dd48e944`
  - `qa/plans/foundation-auth-schema.md`: `153a77f524822bc850c87daee59519e7826f5fed` → `c75643039fb23db13f8265fd3ae28ba854e69e6e`

### AUTH-DDL-03d2 — Recovery and verification state

- Incoming `0cae29c790c3194aab79d62e227fc84fe38eb24a`; DATA / SEC / STRUCT: native recovery migration owns two destination-bound tables with composite identifier/owner FK, positive epoch and expiry checks, bounded lookup indexes, reverse reset and five-engine fixture. Destination type, proof, current epoch and consumption remain service rules. 26/49 declared; hosted acceptance pending; no installer activation.
  - `src/Database/AuthSchema/AuthTables.php`: `2d9a98d5ebce10fb8f45b5de91f177a64bf267a5` → `ce13443906dbd9d6ad5bffac1b449133efd1643e`
  - `src/Database/AuthSchema/AuthRecoverySchema.php`: `new` → `a66990b3f6cb03fc00fd86182236f8b07451bbf2`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `4c8a5a506ab25a67ef373035efb127ca6a3a7856` → `0559ffe42d485c26a8223ccce4b34e38c86a9670`
  - `qa/plans/foundation-auth-schema.md`: `c75643039fb23db13f8265fd3ae28ba854e69e6e` → `a6f86765f73b9c06f73d2bd13f6493cac086106e`

### AUTH-DDL-03d3 — Token families and rotation records

- Incoming `9b98bd47599e620e9efcfbdcf3c6341c7e3b8c3d`; DATA / SEC / STRUCT: native family/token tables bind account, kind, device, positive epoch, expiration and unique selector/digest; indexed cleanup/reverse lookup, reverse reset, five-engine wrong-kind, invalid expiry and duplicate tests. Rotation/replay and current epoch validation remain atomic service invariants. 29/49 declared; hosted acceptance pending; installer unchanged.
  - `src/Database/AuthSchema/AuthTables.php`: `ce13443906dbd9d6ad5bffac1b449133efd1643e` → `b66984256a34b97c6f3269b678c7dd37869ab09f`
  - `src/Database/AuthSchema/AuthTokenFamilySchema.php`: `new` → `516b435b0a5de19937c04f0d1810a50ec2b704b9`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `0559ffe42d485c26a8223ccce4b34e38c86a9670` → `721a715fcd429432b4c1de2fd1e5cd50bfc1cd17`
  - `qa/plans/foundation-auth-schema.md`: `a6f86765f73b9c06f73d2bd13f6493cac086106e` → `2e0cf92bbeebe5edacd0cbccd22f37d911296f3a`

### AUTH-DDL-03d4 — MFA and passkey persistence

- Incoming `3ba6f860930702968a2bfc10651eb88d14c3e07c`; DATA / SEC / STRUCT: native factor/passkey tables, 128-character MFA identity, account FK, valid revision/counter/removed state and credential digest uniqueness; indexes and reverse reset; five-engine fixture. Exact credential proof and CAS remain service-owned. 31/49 declared; hosted acceptance pending; installer unchanged.
  - `src/Database/AuthSchema/AuthTables.php`: `b66984256a34b97c6f3269b678c7dd37869ab09f` → `333fcb0ae391d5d3e93eed510328b61b2f4c2866`
  - `src/Database/AuthSchema/AuthFactorSchema.php`: `new` → `025d5ab9aacc39aac9b9947a1ffca1ad830ad34d`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `721a715fcd429432b4c1de2fd1e5cd50bfc1cd17` → `aa6b71de22791d41d6a07baf813038a14548dbbf`
  - `qa/plans/foundation-auth-schema.md`: `2e0cf92bbeebe5edacd0cbccd22f37d911296f3a` → `c7b6a1fb054244e7049e0736a40dd25285a49772`

### AUTH-DDL-03d5 — Operational security persistence

- Incoming `d9ff652e14cc8ddadf95f749ed2020bc9d19816e`; DATA / SEC / OBS / STRUCT: four native staged tables for impersonation, lockouts, lockout budgets and audit. Composite session/scope ownership, positive epochs, distinct actor/target, expiry and nonnegative budget; audit intentionally detached for historical retention. Five-engine fixture includes positive/negative writes and reverse rollback. Authority, proof and budget transitions, redaction and retention remain service-owned. Core 35/35 declared; overall 35/49. Hosted acceptance pending; installer unchanged.
  - `src/Database/AuthSchema/AuthTables.php`: `333fcb0ae391d5d3e93eed510328b61b2f4c2866` → `138d7727ba7d026bf5d2a949717d6d09d123d8d9`
  - `src/Database/AuthSchema/AuthOperationalSecuritySchema.php`: `new` → `cb905032963ef55481abf5e1a62ca37251a6f128`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `aa6b71de22791d41d6a07baf813038a14548dbbf` → `feb3332ae0f0190364394d0b3e942e9505337f54`
  - `qa/plans/foundation-auth-schema.md`: `c7b6a1fb054244e7049e0736a40dd25285a49772` → `a6c0e6b150c12984e8e4213796b98531896d8da1`

### AUTH-DDL-03e1 — Optional personal access token persistence

- Incoming `969ec01153234699f2a0061c9d3a725da2783236`; DATA / SEC / STRUCT: two native staged optional PAT tables, unique subject/account, composite owner FK, positive epoch and nonnegative revision; reverse rollback and five-engine fixture. Digest verification, epoch revalidation, revision claim and ability intersection remain atomic service rules. 37/49 declared; hosted acceptance pending; live installer unchanged.
  - `src/Database/AuthSchema/AuthPersonalAccessV2Schema.php`: `new` → `39c247e138cd14509220cbf965b003174e9bd4d4`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `feb3332ae0f0190364394d0b3e942e9505337f54` → `9e94d7763e001e92b6350b20175db779e3167ddf`
  - `qa/plans/foundation-auth-schema.md`: `a6c0e6b150c12984e8e4213796b98531896d8da1` → `3c7ee9e46e8502b0738bac52616a9ca0204dbe67`

### AUTH-DDL-03e2 — Optional OAuth registration and grants

- Incoming `30897395bc3e5da5fa6b920d24e3febe0f8e9085`; DATA / SEC / STRUCT: five native staged OAuth registration/grant tables, separate internal/client protocol IDs, same-realm ownership, unique redirect/consent keys, positive epoch/expiry; five-engine tests and reverse reset. Exact digest/redirect, client auth, consent authority and scope intersection remain service-owned. 42/49 declared; hosted acceptance pending; installer unchanged.
  - `src/Database/AuthSchema/AuthTables.php`: `138d7727ba7d026bf5d2a949717d6d09d123d8d9` → `ad19f3b99cb79c93b0c86086e40c8eabc4d4b711`
  - `src/Database/AuthSchema/AuthOAuthGrantV2Schema.php`: `new` → `0e19cc61995d461ff6acb2acac49bc5944ad7f1e`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `9e94d7763e001e92b6350b20175db779e3167ddf` → `d273e5eaf9f9f73fbdb09232c59a1ca02354666b`
  - `qa/plans/foundation-auth-schema.md`: `3c7ee9e46e8502b0738bac52616a9ca0204dbe67` → `38495d010cddfa84fe76799f4a1a36f9238ccd9e`

### AUTH-DDL-03e3 — Optional OAuth code, token and replay state

- Incoming `2546b9d26425f615108df12df16c03349ebd1671`; DATA / SEC / STRUCT: five native staged OAuth code/token/replay tables complete OAuth 10/10; composite authorization/family/client/account/device ownership, digest/replay uniqueness, expiry and revision checks; five-engine regression and reverse rollback. Exact issuer/digest, DPoP, proof consumption, current epoch and rotation/replay remain atomic service contracts. 47/49 declared; optional federation 2 tables remain AUTH-12 approval-gated. Hosted acceptance pending; installer unchanged.
  - `src/Database/AuthSchema/AuthTables.php`: `ad19f3b99cb79c93b0c86086e40c8eabc4d4b711` → `d8dc7ace6ed6bbfbb910607cb9a6c56140c76c8e`
  - `src/Database/AuthSchema/AuthOAuthTokenV2Schema.php`: `new` → `95c5beb37a4886b7b4e1d9523e7e82b695d27abb`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `d273e5eaf9f9f73fbdb09232c59a1ca02354666b` → `c7043912e150f88107ad41c581b967989d27fd9c`
  - `qa/plans/foundation-auth-schema.md`: `38495d010cddfa84fe76799f4a1a36f9238ccd9e` → `5d647b16dbccf6d8ba4bf150d2eecf3d038c7115`

### AUTH-DDL-04a — Single-source native schema definitions (identity and authorization)

- Incoming `b45bdfab91667498d227a056b6ff295b5d3a4cff`; [49215379531](https://github.com/infocyph/Foundation/actions/runs/49215379531): 25 executed jobs success, five skipped. CORE-01 / STRUCT-02/04 / DATA-01: native Blueprint closures shared between staged migrations and future readiness; internal contract justified by eleven independent migration owners and no duplicate schema engine. First 21 declarations converted without changing body, table order, checkpoint or rollback. No request path, no live binding. Hosted acceptance pending (EXEC-03).
  - `src/Database/AuthSchema/AuthIdentitySchema.php`: `1e9a3e6d146737c16eb044d52833a6df33f8276e` → `33f4e39b4c5bfb76678a01cf4376a53caeacc759`
  - `src/Database/AuthSchema/AuthAuthorizationSchema.php`: `9e9172a3dcc4b938d82e1a768f2784d66f027607` → `cd486697c16b5cd09fc538b7435356e1f9cc8470`
  - `src/Database/AuthSchema/AuthPermissionSchema.php`: `bac4474c63253aee78a47f1e7c895983fa1f2f47` → `f2bf29aac1f261073bea85501bf05cbbd402ccd9`
  - `src/Database/AuthSchema/AuthTargetMigration.php`: `new` → `3ce2f3811966471214936dda639b516432a2039b`
  - `qa/plans/foundation-auth-schema.md`: `5d647b16dbccf6d8ba4bf150d2eecf3d038c7115` → `d0309f221f496665dcc5d99e23d12ea82d173e9b`

### AUTH-DDL-04b — Core security declaration reuse

- Incoming `619b08a10bde4f5cc4c50ea51c163c247dbe83a5`; STRUCT-02/04 / DATA-01 / SEC: fourteen durable security tables share native migration declarations with staged readiness; unchanged DDL bodies, dependency order, checkpoint and rollback. 35/47 reusable; no request path or installer change; hosted acceptance pending (EXEC-03).
  - `src/Database/AuthSchema/AuthSessionSchema.php`: `55d40fe1fb954f58a059067b3a6b84bd13b7e2d9` → `a6a28d39d85f3d49115957df7499d760d5011341`
  - `src/Database/AuthSchema/AuthRecoverySchema.php`: `a66990b3f6cb03fc00fd86182236f8b07451bbf2` → `cc44937832dde1424f3ab94c39f9b2015181e528`
  - `src/Database/AuthSchema/AuthTokenFamilySchema.php`: `516b435b0a5de19937c04f0d1810a50ec2b704b9` → `1216254d56a59258106aa0417c271ac354dfc9c6`
  - `src/Database/AuthSchema/AuthFactorSchema.php`: `025d5ab9aacc39aac9b9947a1ffca1ad830ad34d` → `2ee6195dc4c734dd3e1b5146f8df06313db280f8`
  - `src/Database/AuthSchema/AuthOperationalSecuritySchema.php`: `cb905032963ef55481abf5e1a62ca37251a6f128` → `b90191fc54a11098ea01ce762be04cb359f5c8f4`
  - `qa/plans/foundation-auth-schema.md`: `d0309f221f496665dcc5d99e23d12ea82d173e9b` → `8cbc7df74279e51110b31ac2f1a061511b5c2ea4`

### AUTH-DDL-04c — Optional protocol declaration reuse

- Incoming `20420c41e309d6f2d0a206e041a0a6fc0a0d5626`; STRUCT-02/04 / DATA-01 / SEC: all twelve optional PAT/OAuth declarations expose the same native closure contract, preserving table bodies/order/checkpoints/rollback. All 47 authorized declarations reusable; federation remains approval-gated. No production binding; hosted acceptance pending.
  - `src/Database/AuthSchema/AuthPersonalAccessV2Schema.php`: `39c247e138cd14509220cbf965b003174e9bd4d4` → `6db90a04bdb5720844b6c79cf3823cd1c5357aed`
  - `src/Database/AuthSchema/AuthOAuthGrantV2Schema.php`: `0e19cc61995d461ff6acb2acac49bc5944ad7f1e` → `04f87b3295042fac815fd33125f29e0903dc571b`
  - `src/Database/AuthSchema/AuthOAuthTokenV2Schema.php`: `95c5beb37a4886b7b4e1d9523e7e82b695d27abb` → `8bfe5a4ae61bed4c8d018281fa3724ff9eebe94e`
  - `qa/plans/foundation-auth-schema.md`: `8cbc7df74279e51110b31ac2f1a061511b5c2ea4` → `9a3a63b3e903f941b856d17bf6f36f30d456877a`

### AUTH-DDL-04d — Staged target migration catalog and feature selection

- Incoming `7942ea483883f85acaa914d373f585c32acb01fc`; CORE-01 / STRUCT-04 / DATA-01: AuthTargetSchema owns ordered selection and inspection from shared native Blueprints, rejects duplicate names, no second SQL compiler; mandatory 35 and optional 2/10 independently selected, five-engine count/order assertions. New internal type justified by migration/inspection ownership, not request path. No live installer binding. Hosted acceptance pending.
  - `src/Database/AuthSchema/AuthTargetSchema.php`: `new` → `4242d5eec39950b412cc22ade1c8b0f342ed5ab9`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `c7043912e150f88107ad41c581b967989d27fd9c` → `7a55be7159df50bbdc476cd355ee927cec7c98a6`
  - `qa/plans/foundation-auth-schema.md`: `9a3a63b3e903f941b856d17bf6f36f30d456877a` → `10791c9772af7513fb21669486428a5432ac9a04`

### AUTH-DDL-04e — Column/primary key and writer session verification

- Incoming `cdda38252dca421ef7205d74453c6d50d39b1f46`; DATA-01 / SEC / CORE-01: staged native catalog compares exact table/column order and membership, nullability and PK, checks observable applicable session flags (unknown required flag fails), detects missing tables and added nullable column; five-engine fixture. SQL Server session flags unavailable by native design; table-level checks still required. Partial readiness only, types/defaults/collation, indexes/FKs/CHECK expression comparison pending. No runtime binding or request path. Hosted acceptance pending.
  - `src/Database/AuthSchema/AuthTargetSchema.php`: `4242d5eec39950b412cc22ade1c8b0f342ed5ab9` → `4cc45423205f0c6cdf5cfbf12ebb67a3d3e98b58`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `7a55be7159df50bbdc476cd355ee927cec7c98a6` → `b3608ed4f0664ceebbb4602ba2396d66d4e2ebba`
  - `qa/plans/foundation-auth-schema.md`: `10791c9772af7513fb21669486428a5432ac9a04` → `00a8b9ac0fe05c5e4719e30626cb8737e2f5d96d`

### AUTH-DDL-04f — Foreign-key structural integrity

- Incoming `80f48a9e5b0adc867027b2045416ef65168c1337`; DATA-01 / SEC / CORE-01: native catalog checks exact local and referenced ordered members, prefix-aware physical target and native namespace, actions and enforcement state; rejects missing, ambiguous or unexpected FKs. MySQL-family immediate RESTRICT/NO ACTION normalized only for that family, PG validation and SQL Server enable/trust required. Five-engine fixture asserts clean definitions. No request path or production binding. Index and CHECK expression verification pending; hosted acceptance pending.
  - `src/Database/AuthSchema/AuthTargetSchema.php`: `4cc45423205f0c6cdf5cfbf12ebb67a3d3e98b58` → `7420b73dcf737a1ef7f4bfafa53dd8215952839d`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `b3608ed4f0664ceebbb4602ba2396d66d4e2ebba` → `7413f029343ef6465b3b3ea3d84c0872c4b1e54a`
  - `qa/plans/foundation-auth-schema.md`: `00a8b9ac0fe05c5e4719e30626cb8737e2f5d96d` → `2fb129586a51adb2e425c4407d89fa54859c4523`

### AUTH-DDL-05a — Native feature activation and retained data qualification

- Incoming `392d5d49c6c5ca3af27bd871b175cac121f7a920`; DATA / SEC / CORE-01: five-engine staged fixture exercises actual core-only install and repeat, absence of optional tables, PAT-only addition, OAuth addition, narrower selection no-op and preserved core row; explicit full-catalog rollback. Native migration ledger retained and same namespace. No production activation or destructive legacy upgrade. OAuth-only actual install, interrupted recovery and legacy rejection pending; hosted acceptance pending.
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `7413f029343ef6465b3b3ea3d84c0872c4b1e54a` → `fd1da083186a4201355a53368e027504ad916c7a`
  - `qa/plans/foundation-auth-schema.md`: `2fb129586a51adb2e425c4407d89fa54859c4523` → `89360222851a5b48a55df1af0009ff4ea8ca09e8`

### AUTH-DDL-04e-r — Column inspection complexity remediation

- Incoming `6ae78637bfc39ce3e14fd3b44396133de7e114c1`; [49217135071](https://github.com/infocyph/Foundation/actions/runs/49217135071) PHPStan complexity 19/31, Psalm pass; FLOW-02 / STRUCT-02: separate traversal and per-table comparison, no changed thresholds or skips. Foreign-key remediation separate. Hosted acceptance pending.
  - `src/Database/AuthSchema/AuthTargetSchema.php`: `7420b73dcf737a1ef7f4bfafa53dd8215952839d` → `b2e5d0c8198f89536e0305249b30a9f661f68fc6`
  - `qa/plans/foundation-auth-schema.md`: `89360222851a5b48a55df1af0009ff4ea8ca09e8` → `1d3258575a6552013f2a56a188079b6e85fab7f8`

### AUTH-DDL-04f-r — Foreign-key inspection complexity remediation

- Incoming `1d9d24b8ae2e5177b71892ecf48e73f3ff750f23`; FLOW-02 / STRUCT-02 / SEC: split per-table matching and enforcement checks, preserve ordered target identity and flags, no detector changes. Hosted acceptance pending.
  - `src/Database/AuthSchema/AuthTargetSchema.php`: `b2e5d0c8198f89536e0305249b30a9f661f68fc6` → `de6218878d82efd41359da636e7f5ca688ffc4cc`
  - `qa/plans/foundation-auth-schema.md`: `1d3258575a6552013f2a56a188079b6e85fab7f8` → `094d780aa54ec02cad9c7f0465bedb0729fcfd4c`

### AUTH-DDL-04g — Native index verification

- Incoming `bbc1a18b3a5a2c981392a4df0095fc08864bf9b7`; DATA-01 / SEC / FLOW-02: compare declared ordered unique/nonunique full-width index members and observable usable flags, tolerate engine-owned implicit indexes; no raw SQL or duplicate schema. Index collation/operator class not certified. Five-engine fixture asserts clean layout; hosted acceptance pending.
  - `src/Database/AuthSchema/AuthTargetSchema.php`: `de6218878d82efd41359da636e7f5ca688ffc4cc` → `f66ce81fd2adf6494c6ec78300ed2a0768b84fd9`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `fd1da083186a4201355a53368e027504ad916c7a` → `2587754e40683895048606772db4bf692c3b5d28`
  - `qa/plans/foundation-auth-schema.md`: `094d780aa54ec02cad9c7f0465bedb0729fcfd4c` → `d85bd7a1029e190f67fb4fa39f87c7ebc80d4ec4`

### AUTH-DDL-04h1 — Native storage metadata

- Incoming `fc9e432d14f3becdd208f1f3f9e60a4f33b770a1`; DATA-01 / SEC / COMPAT: verify explicit collation, native character widths where supported, non-generated/non-identity storage using DBLayer catalog comparisons; unknown required attribute is a difference. SQLite character length remains application-enforced; binary widths, types/defaults and exact CHECK expressions pending. Five-engine fixture added; hosted acceptance pending.
  - `src/Database/AuthSchema/AuthTargetSchema.php`: `f66ce81fd2adf6494c6ec78300ed2a0768b84fd9` → `5cff747b5d53d1df186ac7c34025158001cd190e`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `2587754e40683895048606772db4bf692c3b5d28` → `fac4e81a931a6ed9c999651119a7d4abf753f24f`
  - `qa/plans/foundation-auth-schema.md`: `d85bd7a1029e190f67fb4fa39f87c7ebc80d4ec4` → `ffb8851868d276e63cea3e3802dd5ffc54a68fc5`

### AUTH-DDL-04i1 — Named CHECK inventory and state

- Incoming `74b7c4bc2bd1b9e7b701f4b2e1f9da1d00d27be0`; DATA-01 / SEC / COMPAT: native named CHECK inventory, unambiguous presence and engine-appropriate observable enforcement/validation; session flags remain separate. Extra implicit compiler/engine checks tolerated, exact predicate and implicit byte-length semantics remain open; no full-readiness claim. Five-engine fixture added; hosted acceptance pending.
  - `src/Database/AuthSchema/AuthTargetSchema.php`: `5cff747b5d53d1df186ac7c34025158001cd190e` → `c295b9842202097ad055ff2d1e7c6d04fad187ad`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `fac4e81a931a6ed9c999651119a7d4abf753f24f` → `577d50d5e80c8f925a464600bb886e2a9bde3609`
  - `qa/plans/foundation-auth-schema.md`: `ffb8851868d276e63cea3e3802dd5ffc54a68fc5` → `be9dc96ffaa20110da8bbf9cc7ebdd1a92986fed`

### AUTH-DDL-04g-r — Constraint inspection ownership and analyzer remediation

- Incoming `92a26e136e7afa896e7d0023bc96acba4468bdcf`; [49218157340](https://github.com/infocyph/Foundation/actions/runs/49218157340): PHPStan class 82/80, index method 13/12; Psalm four closed-shape mismatches. STRUCT-02/04 / FLOW-02 / TYPE / SEC: separate independently owned native constraint verification from catalog/column selection, preserve all checks, complete row types, split index declaration enumeration. No suppression. Hosted acceptance pending.
  - `src/Database/AuthSchema/AuthTargetSchema.php`: `c295b9842202097ad055ff2d1e7c6d04fad187ad` → `595b13dbef215bbab2c082a87c0108553bef2166`
  - `src/Database/AuthSchema/AuthTargetConstraints.php`: `new` → `5257a1e1f1a94dce1fa26cd141dd241af254c922`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `577d50d5e80c8f925a464600bb886e2a9bde3609` → `93b1daa546064b9d465b5f0b67a976436aabfe50`
  - `qa/plans/foundation-auth-schema.md`: `be9dc96ffaa20110da8bbf9cc7ebdd1a92986fed` → `349b3b081a74a3b4d9234e2b5c20989c1aa5187c`

### AUTH-DDL-04h2 — Native type and binary storage comparison

- Incoming `2cd47d9df00dae2cebd2709e4af7f2337a7927db`; DATA-01 / COMPAT / SEC: native compiler type expectations, narrow catalog spelling adaptations, SQL Server bounded binary and MAX width checks; SQLite/PG binary bounds still require CHECK qualification. No SQL parsing. Existing five-engine storage assertion exercises changes. Hosted acceptance pending.
  - `src/Database/AuthSchema/AuthTargetSchema.php`: `595b13dbef215bbab2c082a87c0108553bef2166` → `6b346974cdb0f05b00ef6cc45b7ff3d599b02b4c`
  - `qa/plans/foundation-auth-schema.md`: `349b3b081a74a3b4d9234e2b5c20989c1aa5187c` → `b235b313529ac6936388e852842eaf557b232a99`

### AUTH-DDL-04h3 — Scalar default comparison

- Incoming `84c3fe3b0285f8148fc64d60821102b1ecff5f1a`; DATA-01 / SEC / COMPAT: compare explicit supported native scalar spellings, absent default and nullable MariaDB NULL metadata, unsupported expressions fail closed, no evaluation or arbitrary stripping. Five-engine fixture added; hosted acceptance pending.
  - `src/Database/AuthSchema/AuthTargetSchema.php`: `6b346974cdb0f05b00ef6cc45b7ff3d599b02b4c` → `f4a873176f86f0b94570bf7f725b35b5260beb34`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `93b1daa546064b9d465b5f0b67a976436aabfe50` → `bcaba00f316bf288bb45991ddba4ffac8bebed21`
  - `qa/plans/foundation-auth-schema.md`: `b235b313529ac6936388e852842eaf557b232a99` → `7fae789c5d63c70fa2b34d4f946f81e960b73475`

### AUTH-DDL-04i2a — Exact SQLite CHECK expressions

- Incoming `3db94495e9f45cc61ed4c72c0962cb96c22ba131`; DATA-01 / SEC / COMPAT: exact named native compiler expressions and implicit bounded-binary CHECK inventory compared against SQLite stored expression bytes, including extra/missing declarations. Network dialect rewrites remain explicitly unsupported, block complete readiness. No SQL parsing or evaluation. Five-engine fixture exercises exact SQLite result and explicit other-engine limitations. Hosted acceptance pending.
  - `src/Database/AuthSchema/AuthTargetConstraints.php`: `5257a1e1f1a94dce1fa26cd141dd241af254c922` → `9ea1b48653bd20d7d47c08fdb313e3e140c61752`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `bcaba00f316bf288bb45991ddba4ffac8bebed21` → `867c575dc65a882be0167c4ebd49374c058791e7`
  - `qa/plans/foundation-auth-schema.md`: `7fae789c5d63c70fa2b34d4f946f81e960b73475` → `1e6d211d39dcf9b3af665e89f071420b1ba77073`

### AUTH-DDL-04j — Consolidated staged readiness diagnostics

- Incoming `1407a05e7a3c843f637f84245420f2ec7a9f2d52`; DATA-01 / SEC / CORE-01: read-only report separates observed drift and unresolved certification blockers, explicitly not ready until index semantic and network CHECK equivalence qualify. Existing five-engine fixture consumes combined report. No live installer change, no migration or request-path inspection. Hosted acceptance pending.
  - `src/Database/AuthSchema/AuthTargetSchema.php`: `f4a873176f86f0b94570bf7f725b35b5260beb34` → `dc2bfdc77236ef688ec1e029502061467acbeba3`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `867c575dc65a882be0167c4ebd49374c058791e7` → `f65c48371542d171eb66001d445cd21c264292a4`
  - `qa/plans/foundation-auth-schema.md`: `1e6d211d39dcf9b3af665e89f071420b1ba77073` → `be4ff54ad64395f356c12fa418ca56a24031de20`

### AUTH-DDL-05b1 — Staged migration ownership diagnostics

- Incoming `84c8435961e786f9f18f42d27af6930377b68852`; DATA-01 / SEC / STRUCT-04: independent migration-ledger inspection owner, native interrupted/applied reads, unknown IDs, unowned/missing tables and selected pending IDs. Disabled optional migrations recognized without deletion. Read-only snapshot, not lock or write authorization; no auto recovery or live binding. Hosted acceptance pending.
  - `src/Database/AuthSchema/AuthTargetMigrationState.php`: `new` → `1d7f28e18457b64fd7d8f60f94fbaef3597ee62d`
  - `qa/plans/foundation-auth-schema.md`: `be4ff54ad64395f356c12fa418ca56a24031de20` → `4181d1c2b747b6f4a8f32e38c941af46ba1bd74a`

### AUTH-DDL-05b2 — Migration ownership negative qualification

- Incoming `80bcbca377eda178bed209254a2b42652d96ed84`; DATA / SEC / EXEC-03: five-engine synthetic marker, legacy collision and unknown ledger ID tests; fresh inspection leaves no ledger, owned tables and disabled features remain recognized. No production mutation, fixture-only marker cleanup. Actual interrupted DDL qualification remains separate. Hosted acceptance pending.
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `f65c48371542d171eb66001d445cd21c264292a4` → `7855b75067a2ad0cb62b4a8483e856b2473a9f27`
  - `qa/plans/foundation-auth-schema.md`: `4181d1c2b747b6f4a8f32e38c941af46ba1bd74a` → `912dae180ff124985297e6407eabb02f383cc40b`

### AUTH-DDL-05a2 — OAuth-only and missing-owned qualification

- Incoming `5f837639de3f445f2c5823c7a0afcca8e235a010`; DATA / SEC / EXEC-03: independent OAuth-only staged installation, absent PAT, repeat no-op and missing-owned table detection. No silent repair, no production binding. Hosted acceptance pending.
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `7855b75067a2ad0cb62b4a8483e856b2473a9f27` → `f95dbf4678cb0feb6395ed7ea8605f0389764e92`
  - `qa/plans/foundation-auth-schema.md`: `912dae180ff124985297e6407eabb02f383cc40b` → `7172f7ba8b01e264cca3ce211372370723a06058`

### AUTH-DDL-05c1 — Ownership-first staged readiness

- Incoming `8c5c12080def7ea923a4800888c2d85289b5aa47`; DATA-01 / SEC / CORE-01: combine migration ownership and native structure, short circuit incomplete/interrupted/unowned layouts, preserve explicit semantic blockers. No production write path or concurrency guarantee. Five-engine fresh/installed diagnostics assertions; hosted acceptance pending.
  - `src/Database/AuthSchema/AuthTargetMigrationState.php`: `1d7f28e18457b64fd7d8f60f94fbaef3597ee62d` → `b3e91168945f611ec988ce0a7261388dd51fd4c3`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `f95dbf4678cb0feb6395ed7ea8605f0389764e92` → `d6ca1f22efe8d74947118fb88299fd8bf99135af`
  - `qa/plans/foundation-auth-schema.md`: `7172f7ba8b01e264cca3ce211372370723a06058` → `0dcada575bf74911ef22289e1053efaa8f8046b7`

### AUTH-DDL-04i2a-q — Negative structural drift qualification

- Incoming `720e9260e13ae4375666e8ee4f7dae8be6e4dc1d`; SEC / DATA / EXEC-03: assert added-column drift in combined report, and SQLite exact CHECK inventory rejects an extra predicate despite clean ledger ownership. Isolated fixture only, no production DDL; hosted acceptance pending.
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `d6ca1f22efe8d74947118fb88299fd8bf99135af` → `7a6c76d9230004b96931813237c5779ac434b2ee`
  - `qa/plans/foundation-auth-schema.md`: `0dcada575bf74911ef22289e1053efaa8f8046b7` → `633bfb17365877c92980c98fcd3dfa4969834aa7`

### AUTH-DDL-04h3-r — Scalar default analyzer remediation

- Incoming `ece5d2e7bacfabe16231d94920f0b4cbffa30b05`; [49220357365](https://github.com/infocyph/Foundation/actions/runs/49220357365) PHPStan defaultForms complexity 19/12, Psalm missing LogicException throws. FLOW-02 / TYPE / SEC: split bounded literal formatting, retain accepted forms and exception; no thresholds or suppressions altered. Hosted acceptance pending.
  - `src/Database/AuthSchema/AuthTargetSchema.php`: `dc2bfdc77236ef688ec1e029502061467acbeba3` → `f7bf5b8e7f4dceb343c8db739fca5cfc9d888cdf`
  - `src/Database/AuthSchema/AuthTargetConstraints.php`: `9ea1b48653bd20d7d47c08fdb313e3e140c61752` → `93da261d374368f9f38d94f8db69ca377311b661`
  - `qa/plans/foundation-auth-schema.md`: `633bfb17365877c92980c98fcd3dfa4969834aa7` → `e670cce2b7b394e8d71f942cb5db459986199b80`

### AUTH-DDL-04h2-r — SQL Server native catalog alias and QA remediation

- Incoming `d19ddc02a6b0622a73e68acd65908ff70cfeaddc`; [49220357365](https://github.com/infocyph/Foundation/actions/runs/49220357365), job 151420531095: 1474 tests passed, one SQL Server normalized_length nativeType mismatch; other four target engines passed. DATA / COMPAT / FLOW: normalize INTEGER to int only on SQL Server, exact Rector new-call fix, Pint closure/literal layout. No weakened comparison. Hosted acceptance pending.
  - `src/Database/AuthSchema/AuthTargetSchema.php`: `f7bf5b8e7f4dceb343c8db739fca5cfc9d888cdf` → `3bcd7ea6fc72d468deaf72abefbb9df5bd7b9f05`
  - `src/Database/AuthSchema/AuthTargetConstraints.php`: `93da261d374368f9f38d94f8db69ca377311b661` → `49d29b56cbe5d29b57039ece78945d18d2512405`
  - `qa/plans/foundation-auth-schema.md`: `e670cce2b7b394e8d71f942cb5db459986199b80` → `98e65f6de708a0c4effed16ea3939f87bf525b41`

### AUTH-DDL-05b3 — Actual partial DDL failure and recovery qualification

- Incoming `f3267f4042e9588fe38551d4a0bcd8ebe86cb8da`; DATA / SEC / EXEC-03: execute native first identity DDL then injected failure after checkpoint; transactional rollback versus nontransactional interrupted marker, blocked rerun and explicit authorized absence-proof resolution. Isolated fixture only; hard termination/concurrent external writer not certified. Hosted acceptance pending.
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `7a6c76d9230004b96931813237c5779ac434b2ee` → `803faa92ab6d901ee5a6a113dbcc177bbc9d0819`
  - `qa/plans/foundation-auth-schema.md`: `98e65f6de708a0c4effed16ea3939f87bf525b41` → `4d02ab9ef927f1b34195a3772f08139a23edbf80`

### AUTH-DDL-05c2 — Migration dependency ordering

- Incoming `ff6cdc92ba7b46c8b70b8d276bb588fdba0a4f38`; DATA / SEC / FLOW: detect applied migration with missing prior core or selected protocol prerequisites; PAT and OAuth independent. Native catalog order, out-of-order token ledger regression, no automatic repair. Hosted acceptance pending.
  - `src/Database/AuthSchema/AuthTargetMigrationState.php`: `b3e91168945f611ec988ce0a7261388dd51fd4c3` → `8734e9f0120a374d4a8c20592df43e405cb30f74`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `803faa92ab6d901ee5a6a113dbcc177bbc9d0819` → `c191b76b5e86292443dbdcb6b1cd71fe030f3e55`
  - `qa/plans/foundation-auth-schema.md`: `4d02ab9ef927f1b34195a3772f08139a23edbf80` → `370d3c6fd21ffc4f9709412e4106e5cad93a57ad`

### AUTH-DDL-04k-handoff — Native semantic dependency handoff

- Incoming `e3ea42b31bc0a661871af628b8b995c606aea0ca`; DBLayer main `6004f892f212f63bfd67ae6d7e1605c42acdcae3`; native CHECK and index catalogs reviewed, DBLayer branch creation returned 403. Retain [dependency plan](dblayer-schema-semantic-handoff.md) in Foundation until write access available. DBL-SEM-01–06 open; no cross-repository mutation, no unsupported readiness bypass. Planning batch only; implementation/hosted acceptance pending.
  - `qa/plans/dblayer-schema-semantic-handoff.md`: `new` → `8332c4d1d2bf8a5c99dc8cd8776af00822445c54`
  - `qa/plans/foundation-auth-schema.md`: `370d3c6fd21ffc4f9709412e4106e5cad93a57ad` → `136ea84f37caecda827041c0b65f666a58849fce`


### AUTH-DDL-05b3-r — Fault-injected migration fixture analyzer remediation

- Incoming `70721e68b9937e1f30276a905ef59cdc68f5aceb`; [49221721146](https://github.com/infocyph/Foundation/actions/runs/49221721146): all six QA and 16 other executed jobs succeeded; three analysis jobs failed, five extended jobs skipped. PHP 8.5 Psalm log reports 19 diagnostics (three missing Override attributes, sixteen missing throws annotations). FLOW-02 / COMPAT / TYPE: add explicit override attributes to all three interface methods and declare propagated Throwable on the two migration callbacks, preserving the native failure injection and recovery assertions. No detector or production source changes. Exact-head hosted acceptance pending (EXEC-03).
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `c191b76b5e86292443dbdcb6b1cd71fe030f3e55` → `cd62a718f8f16b7f3acde31c471b82b84a5edc66`
  - `qa/plans/foundation-auth-schema.md`: `136ea84f37caecda827041c0b65f666a58849fce` → `263f2718a7bddcb09eecf25477da32a71c08f612`


### AUTH-DDL-05c3 — Migration batch chronology

- Incoming `71eeab08f045a6b89db0bd197988d91836bd6bc1`; [49223422015](https://github.com/infocyph/Foundation/actions/runs/49223422015) observed all 25 executed jobs successful, including six QA and three analysis lanes; five deferred skips. DATA-01 / SEC-01: reject applied prerequisite chronology inversion, retain same-batch native order and independent optional branches. Five-engine isolated ledger corruption regression. No live installer binding or migration repair. EXEC-03 exact-head acceptance pending.
  - `src/Database/AuthSchema/AuthTargetMigrationState.php`: `8734e9f0120a374d4a8c20592df43e405cb30f74` → `a4a474f146aaec2e5a56331953e7e99f69ae5638`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `cd62a718f8f16b7f3acde31c471b82b84a5edc66` → `50e01808c92da082eea2beb2bd5cc5fb1e3b0294`
  - `qa/plans/foundation-auth-schema.md`: `263f2718a7bddcb09eecf25477da32a71c08f612` → `5bb27a26e62ee992308fbaeb89cf0b3439bda1e5`


### AUTH-DDL-04g2 — Unexpected unique index drift

- Incoming `b9fbb9231cdbfeef956e4a28767a90213230fc09`; DATA-01 / SEC-01: report undeclared non-primary unique index membership, preserving extra nonunique operational/implicit indexes. Five-engine isolated audit leaf table regression; native semantic equivalence remains DBLayer-owned. No live schema activation. EXEC-03 hosted acceptance pending.
  - `src/Database/AuthSchema/AuthTargetConstraints.php`: `49d29b56cbe5d29b57039ece78945d18d2512405` → `6423ff1fa2ec97c8d7d9150cdc892a7b66ca171c`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `50e01808c92da082eea2beb2bd5cc5fb1e3b0294` → `011730e514b6a6f8b89d70a2365e76b7cfb91e62`
  - `qa/plans/foundation-auth-schema.md`: `5bb27a26e62ee992308fbaeb89cf0b3439bda1e5` → `17f1b6a758bcbcbe8e584bc1ead8b24193dd018a`


### AUTH-DDL-05c3-r — Correct fixture exception references

- Incoming `e9efc0eb891c48314972fc4cdfb194b2abfece73`; [49224495655](https://github.com/infocyph/Foundation/actions/runs/49224495655) PHPStan four diagnostics, Psalm two, PHPProbe two, all trace to two namespace-relative LogicException references. FLOW-02 / TYPE / COMPAT: correct to global PHP exception without weakening gates or assertions. Hosted acceptance pending (EXEC-03).
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `011730e514b6a6f8b89d70a2365e76b7cfb91e62` → `c7a7b3ee5128cfb6dea2869295777c61c3c25228`
  - `qa/plans/foundation-auth-schema.md`: `17f1b6a758bcbcbe8e584bc1ead8b24193dd018a` → `2925ba818497fbeb08eee5a2bca7e37b4d077a46`


### AUTH-DDL-03a2 — Identity deletion state consistency

- Incoming `f739f330f06fe0077bf139bdfe82b7efad5d5bc5`; DATA-01 / SEC-01 / TYPE: Human user and account lifecycle rows require a deletion timestamp exactly when their status is deleted; deletion cannot predate creation. Add native portable CHECKs, keep the reference DDL synchronized and qualify both inconsistent and consistent states on five engines. Staged schema only; no historical data or live installer mutation. EXEC-03 hosted acceptance pending.
  - `src/Database/AuthSchema/AuthIdentitySchema.php`: `33f4e39b4c5bfb76678a01cf4376a53caeacc759` → `04396a4ce44775bf6778f6572ce678e65e2040b6`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `c7a7b3ee5128cfb6dea2869295777c61c3c25228` → `842e1952a79a8623e9798350400196e218a19a81`
  - `qa/plans/foundation-auth-schema.sql`: `fb0aaa96720ec67886b44ee929fdbd71dd48e944` → `50ca5093e8d9488e286147ee73470daf4adba3f9`
  - `qa/plans/foundation-auth-schema.md`: `2925ba818497fbeb08eee5a2bca7e37b4d077a46` → `d723cd81172671c21f37bc5890930262364ce902`


### AUTH-DDL-03d1a — Session chronology and challenge consumption

- Incoming `bb0f1f3f49e9c0267d82b543d74c9a1c16953234`; DATA-01 / SEC-01 / TYPE: Native staged sessions reject activity and revocation before creation; challenge consumption must occur within the issuance/expiry interval or remain NULL. Revocation after expiry remains permitted. Reference SQL and five-engine negative fixtures synchronized. Proof, current epoch and concurrent consumption remain service-owned. No live installer change. EXEC-03 hosted acceptance pending.
  - `src/Database/AuthSchema/AuthSessionSchema.php`: `a6a28d39d85f3d49115957df7499d760d5011341` → `90f1ab8e9cecd5eccef6307b5f7057c714c1dfa5`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `842e1952a79a8623e9798350400196e218a19a81` → `e34b4cee9e9d230f71149ad65651f1f660b80524`
  - `qa/plans/foundation-auth-schema.sql`: `50ca5093e8d9488e286147ee73470daf4adba3f9` → `89b822e946ae1bcaf4addeaf465ce644d4a150b0`
  - `qa/plans/foundation-auth-schema.md`: `d723cd81172671c21f37bc5890930262364ce902` → `d86694ca1ab6d1f8ba814d764fd7509e44146186`


### AUTH-DDL-03d2a — Recovery consumption chronology

- Incoming `88508c4b749c2991539ce11feadd824a27c28c22`; DATA-01 / SEC-01 / TYPE: Password reset and email verification rows reject consumption before request or at/after expiry; NULL remains unconsumed. Native CHECKs, reference SQL and five-engine negative fixtures synchronized. Proof, destination type, current epoch and atomic consumption remain service-owned. No live installer change. EXEC-03 hosted acceptance pending.
  - `src/Database/AuthSchema/AuthRecoverySchema.php`: `cc44937832dde1424f3ab94c39f9b2015181e528` → `1e76978a52e915650afd9678ca4caa757c5f871c`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `e34b4cee9e9d230f71149ad65651f1f660b80524` → `af50e1316487b834be02d625f0534df468c2a8aa`
  - `qa/plans/foundation-auth-schema.sql`: `89b822e946ae1bcaf4addeaf465ce644d4a150b0` → `31fd9534700abf6522de84aad5bc84e5a7903b12`
  - `qa/plans/foundation-auth-schema.md`: `d86694ca1ab6d1f8ba814d764fd7509e44146186` → `d957475ecf075d2a9718a5340c8c277c2acb9d5c`


### AUTH-DDL-03d3a — Token lifecycle chronology

- Incoming `5817ca116b992a3cc7413def5654b606d0535d24`; DATA-01 / SEC-01 / TYPE: Reject pre-issuance token rotation/revocation and pre-creation family revocation; revocation after expiry remains permitted for retention and replay reconciliation. Native CHECKs, reference SQL and five-engine negative fixtures synchronized. Current epoch and atomic rotation/replay remain service-owned. No live installer change. EXEC-03 hosted acceptance pending.
  - `src/Database/AuthSchema/AuthTokenFamilySchema.php`: `1216254d56a59258106aa0417c271ac354dfc9c6` → `1fe6bf3fc856bf06bb75d50f735d1de67348ac6c`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `af50e1316487b834be02d625f0534df468c2a8aa` → `90f326550c4680a0c3fceeca659181e7c537b4d8`
  - `qa/plans/foundation-auth-schema.sql`: `31fd9534700abf6522de84aad5bc84e5a7903b12` → `fb10989eaa18877636479a93396de986d8ed3705`
  - `qa/plans/foundation-auth-schema.md`: `d957475ecf075d2a9718a5340c8c277c2acb9d5c` → `e20c2f391aca5252a9056a855e700399977e313c`


### AUTH-DDL-03d4-lifecycle — Passkey lifecycle integrity

- Incoming `28748a9d28720b8fe218cf4e9b0d5775fccaff60`; [49225727182](https://github.com/infocyph/Foundation/actions/runs/49225727182) observed 25 successful executed jobs (all six QA and three analysis lanes), five extended skips. DATA-01 / SEC-01: Passkey credential rows reject last-use or revocation timestamps preceding creation; NULL remains allowed. Five-engine negative fixture and reference DDL synchronized. No change to specialist WebAuthn verification, sign-counter CAS, or live storage. EXEC-03 exact-head acceptance pending.
  - `src/Database/AuthSchema/AuthFactorSchema.php`: `2ee6195dc4c734dd3e1b5146f8df06313db280f8` → `122c5ac50cda769a6e1e300eab9fe6459e4d4ef3`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `90f326550c4680a0c3fceeca659181e7c537b4d8` → `ea31ed474b03c76b64676d3cc675c7e25e5da78f`
  - `qa/plans/foundation-auth-schema.sql`: `fb10989eaa18877636479a93396de986d8ed3705` → `540bd0182200650b96fc76d90edeba0d808e0cfd`
  - `qa/plans/foundation-auth-schema.md`: `e20c2f391aca5252a9056a855e700399977e313c` → `6725c6ed63fb6186d276c7e56c93eb4ed55aefc5`


### AUTH-DDL-03d5-lifecycle — Impersonation lifecycle integrity

- Incoming `7d6ca0586da3b2235db5db61ada8005dd5f3647e`; DATA-01 / SEC-01: Staged impersonation records reject consumption before issuance or at/after expiry and revocation before issuance. Five-engine regression and reference SQL synchronized. Revocation after expiry remains allowed; actor authorization, proof, current epochs and one-time consumption still require service-level enforcement. EXEC-03 exact-head acceptance pending.
  - `src/Database/AuthSchema/AuthOperationalSecuritySchema.php`: `b90191fc54a11098ea01ce762be04cb359f5c8f4` → `1d0188e01061df665650c3701c36f6872d0d564a`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `ea31ed474b03c76b64676d3cc675c7e25e5da78f` → `9d88131e35a215379251a9d573367dbe7adb2527`
  - `qa/plans/foundation-auth-schema.sql`: `540bd0182200650b96fc76d90edeba0d808e0cfd` → `196852ce724ed9161dace61aadc3f204b01d8cfe`
  - `qa/plans/foundation-auth-schema.md`: `6725c6ed63fb6186d276c7e56c93eb4ed55aefc5` → `8bd07ea69da1e38ac8012372ca325b271a314dc2`


### AUTH-DDL-03e-pat-lifecycle — Personal access token lifecycle integrity

- Incoming `d8bb1494ee684ed4e487e01eeeaeb0f133ce2147`; DATA-01 / SEC-01: Staged PAT records reject expiry at or before creation and pre-issuance revocation or last-use. Nonexpiring tokens remain permitted by the nullable expiry design, subject to application policy. Reference SQL and five-engine negative fixtures synchronized; no change to current token validation or live schema. EXEC-03 exact-head acceptance pending.
  - `src/Database/AuthSchema/AuthPersonalAccessV2Schema.php`: `6db90a04bdb5720844b6c79cf3823cd1c5357aed` → `00f8464d49a57f55ea71e774db8bd0bcb7584685`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `9d88131e35a215379251a9d573367dbe7adb2527` → `ff3825ef1f745e4707a7da29b79409f7dfb29abd`
  - `qa/plans/foundation-auth-schema.sql`: `196852ce724ed9161dace61aadc3f204b01d8cfe` → `7e55bd773ddda5f44338a6448b89965bde8b73e2`
  - `qa/plans/foundation-auth-schema.md`: `8bd07ea69da1e38ac8012372ca325b271a314dc2` → `3fa2c10fd738133745b7a8ebb87c3828cfdbfb5b`


### AUTH-DDL-03f-grant-lifecycle — OAuth grant and consent lifecycle integrity

- Incoming `1e99e9579cd654e2c84a176da0a29ec5b423b983`; DATA-01 / SEC-01: Reject revocation before OAuth grant creation or consent grant time, and client disablement before registration. Preserve nullable lifecycle markers and post-expiry revocation. Five-engine negative fixture and reference SQL synchronized; no change to native protocol behavior or authorization policy. EXEC-03 exact-head acceptance pending.
  - `src/Database/AuthSchema/AuthOAuthGrantV2Schema.php`: `04f87b3295042fac815fd33125f29e0903dc571b` → `f6790f8bf2fef8459e439ceb573c6fc7c834edfa`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `ff3825ef1f745e4707a7da29b79409f7dfb29abd` → `e19b14d66dd33adc366a1d72f8759ee01de574b5`
  - `qa/plans/foundation-auth-schema.sql`: `7e55bd773ddda5f44338a6448b89965bde8b73e2` → `f289f284e21c9b8f2adde8261290f5e2ca3c2c60`
  - `qa/plans/foundation-auth-schema.md`: `3fa2c10fd738133745b7a8ebb87c3828cfdbfb5b` → `722c1644cddee54734ce9fff982cd46fbc3dc170`


### AUTH-DDL-03g-token-lifecycle — OAuth code and refresh token lifecycle integrity

- Incoming `36d5b40f9c8f171849a52bf143d4981f1975895b`; DATA-01 / SEC-01: Reject OAuth code consumption at or after expiry and refresh rotation/revocation before issuance. Code state has no issuance column; a lower bound is not invented and authorization validity/atomic consumption remain service-owned. Revocation after expiry remains allowed. Reference DDL and five-engine fixture synchronized; no live installer or protocol change. EXEC-03 exact-head acceptance pending.
  - `src/Database/AuthSchema/AuthOAuthTokenV2Schema.php`: `8bfe5a4ae61bed4c8d018281fa3724ff9eebe94e` → `d06ec277fb2018de461991b692a0a026ecac8053`
  - `tests/Feature/Foundation4PersistedAuthContentionTest.php`: `e19b14d66dd33adc366a1d72f8759ee01de574b5` → `66467e185729ff64415dbf0da3cbe590f22095e1`
  - `qa/plans/foundation-auth-schema.sql`: `f289f284e21c9b8f2adde8261290f5e2ca3c2c60` → `3e91a5b3b67e968b953cf679535f5ea60d010e4a`
  - `qa/plans/foundation-auth-schema.md`: `722c1644cddee54734ce9fff982cd46fbc3dc170` → `400933f76d5c6471499badcea0cb5f9523b067fa`


### AUTH-05a — Concrete ability validation at authorization boundaries

- Incoming `eacc34459213db0c8c188f589c318d0452c7b499`; AUTH-05 / SEC-01 / TYPE: Reject empty, wildcard, malformed or oversized requested abilities before direct permissions, grants, guest allowances or Gate callbacks. Case-sensitive ASCII segments separated by colons; existing dot/hyphen/underscore literal names remain valid, with no dot-based hierarchy. No schema dependency, and no claim of scoped deny precedence or catalog validation yet. Existing valid wildcard grant behavior preserved. Hosted exact-head acceptance pending. DBLayer 6.41.1 semantic certification remains blocked, but this runtime contract is independent of staged schema activation.
  - `src/Auth/Authorization/Gate/Ability.php`: `8975a37cf590cf0930b4c08b6082499edb308b0f` → `295dca8340b395846a4d0ac805145109ebadb267`
  - `src/Auth/Authorization/Gate/Gate.php`: `b41d200b3002ef273db26c6665dffe03295d3d5c` → `95f429bb6f4d4f49e3ff48ae72b628d357bedea5`
  - `src/Auth/Authorization/Gate/PermissionAuthorizer.php`: `27122cb7390ab6b40236e63a12c8ee24f828ab8a` → `b8565f35db369e07bd18da02004c02fa3fd2f62c`
  - `tests/Feature/AuthDomainIntegrationTest.php`: `8788697ccf3d4b86c796c95e874661b407415fee` → `b3625b7f98622f488707966bd914615160b84f8b`


### AUTH-05b — Explicit all-of route permissions and roles

- Incoming `c1dfb75a21b651d69e6c7471ac252901612c9d43`; AUTH-05 / SEC-01 / FLOW-02: Existing Webrick parameterized aliases retain any-of semantics; new role-all and permission-all aliases require every listed item. Empty requirements fail closed, malformed permission names deny even in an any-of list, and role duplicates do not multiply requirements. Existing request-local resolution preserved. Runtime resolver regression covers allow/deny, empty and revocation. No scope/deny hierarchy or compiled route qualification claim; hosted acceptance pending.
  - `src/Http/Middleware/PermissionMiddleware.php`: `695d5dc90b4ee705de6fab806dcfa80df7acd963` → `4d7b53f03cd4149db768587b8becaffd3d1c0aad`
  - `src/Http/Middleware/RoleMiddleware.php`: `588277d564d900c70c6dce688142839030a779a4` → `863d0e414a2eba2794267729bf518f3317deccbe`
  - `src/Routing/RouteMiddlewareRegistrar.php`: `da0721a65de16e585672e06bb69127932bd88f84` → `a2041989bd2f1a15534b727cd48a05c0a1f44f15`
  - `src/Routing/RouteMiddlewareRuntimeResolver.php`: `4cd2f0d6d53b0c792452c09cc1a350d84469e00e` → `da4b8b4bf46cf2069f0716b8a97b429c280f78a5`
  - `tests/Feature/AuthDomainIntegrationTest.php`: `b3625b7f98622f488707966bd914615160b84f8b` → `932e021c36cbd0359148dd98879f1caa2aed495f`
  - `docs/security/authorization.rst`: `6ffd8f67826b42d39b1ec36b621373f580f58938` → `067875a80c3ac8681a9d285f971239aa6c25304c`


### AUTH-05b-r — Remove unused fixture callback parameter

- Incoming `a1900d57f69a7077da939e7c536cc322b45731b0`; [49228584669](https://github.com/infocyph/Foundation/actions/runs/49228584669) Psalm UnusedClosureParam on all analysis lanes. FLOW-02 / TYPE: use a zero-argument terminal fixture callback rather than declaring an unused request. No production behavior, assertions or detector changes. Hosted acceptance pending.
  - `tests/Feature/AuthDomainIntegrationTest.php`: `932e021c36cbd0359148dd98879f1caa2aed495f` → `9b2fcc08ed596c2095acddab4fa510232fca3b8f`


### AUTH-05c — Required policy route resource fail-closed

- Incoming `afa7571d5e31f363b4b5a7df118509872be44c85`; AUTH-05 / SEC-01 / TYPE: configured resource keys require a nonempty string or integer matched route parameter before any policy/gate invocation. Reject absent, null, array and boolean values; preserve exact string and typed integer IDs, including zero. Resource-less policies remain supported. Regression uses an otherwise allowing gate. Hosted acceptance pending.
  - `src/Http/Middleware/PolicyMiddleware.php`: `08c306253dc87ff79bebcae80898470f158941a1` → `e9a09c7ca7667687ee710c921b3184ce6f539dbb`
  - `tests/Feature/AuthDomainIntegrationTest.php`: `9b2fcc08ed596c2095acddab4fa510232fca3b8f` → `27e18dcfc95eb93a3b9debc21b3be858cded5113`


### AUTH-05d — Typed resource identity preservation

- Incoming `96483cc86cde8cf77f879236436679a5d64f7f77`; AUTH-05 / SEC-01 / TYPE: map integer resource IDs to their exact decimal string, preserve nonempty strings without folding or trimming, reject boolean/float/empty resource identities. Covers scalar, object and array extraction; typed route IDs no longer disappear in delegated authorization. Regression tests exact string distinction and cross-type rejection. Hosted acceptance pending.
  - `src/Auth/Authorization/Gate/Ability.php`: `295dca8340b395846a4d0ac805145109ebadb267` → `95eb57db6bcf0262204ab7cd12b857e2c62c46f8`
  - `tests/Feature/AuthDomainIntegrationTest.php`: `27e18dcfc95eb93a3b9debc21b3be858cded5113` → `7161c5ad91d7a18b2084d1194fcf4d304f2e13df`


### AUTH-04a — Permission catalog and explicit gate declaration grammar

- Incoming `b4f1b508e7268517e7d361d653624fb2ebf05fab`; AUTH-04 / AUTH-05 / SEC-01 / TYPE: validate permission names at application-facing creation and concrete Gate definitions before registration. Shared bounded grammar, global and terminal wildcard grants only, case-sensitive exact names; no normalization of persisted names. Documentation and negative/positive regression included. Raw adapter import remains trusted; new target storage and catalog CRUD are separate. Hosted acceptance pending.
  - `src/Auth/Authorization/Gate/Ability.php`: `95eb57db6bcf0262204ab7cd12b857e2c62c46f8` → `1a4e0b77cba1d457146a3d30867d56e0b88cd9f4`
  - `src/Auth/Authorization/Permission/PermissionManager.php`: `a94d67d101ca7a93004526869676ce051830b991` → `4f798b7d9b2c8404f456f22ea8a18ccf8642304a`
  - `src/Auth/Authorization/Gate/Gate.php`: `95f429bb6f4d4f49e3ff48ae72b628d357bedea5` → `8bfb7461ef5338eba1ed6d8e10e78788fe19e611`
  - `tests/Feature/AuthDomainIntegrationTest.php`: `7161c5ad91d7a18b2084d1194fcf4d304f2e13df` → `7b04722c8b4224143a088ad8d6c79b27b7970248`
  - `docs/security/authorization.rst`: `067875a80c3ac8681a9d285f971239aa6c25304c` → `1476dcb372771d5b54ee9f680a8212cd22bc0b17`


### AUTH-07a — Delegation input validation before persistence

- Incoming `a258afb1d65c889a8b4bb5ab3ccc1662e56ccc46`; AUTH-07 / SEC-01 / TYPE: reject empty principal/resource identities and malformed permission patterns before ID generation, storage or success audit. Preserve nullable resource scope, exact zero identity and valid wildcard grants. The existing trusted administrative grant API remains trusted; grantor authorization, cross-scope delegation and atomic revocation require further implementation. Hosted acceptance pending.
  - `src/Auth/Authorization/Grant/DelegationManager.php`: `c275d728644ef34741f0faf4a3bc2a3ebd4453d9` → `27f408bd200d2e775c4804cd014fc36ab3b8725e`
  - `tests/Feature/AuthDomainIntegrationTest.php`: `7b04722c8b4224143a088ad8d6c79b27b7970248` → `e046dec37423f8dbeb99001a9e049c3785c3319e`

### B17F-AUTH-DOC — Documentation-disclosed limitations and contract inventory

Screened all 84 files under docs/ at `20ad618414cc9f912e0c405edd76ee4b99056348` (including guides, release/migration notes, examples, reference and tooling; targeted text/contract screening rather than a full new semantic audit). No documentation edits in deferred FS87. Source links below point to reviewed revision. Classifications: G = candidate functional/design gap; D = separately approved extension or deferred qualification; X = intentional exclusion/security boundary to preserve; O = operator/application responsibility; C = stale/contradictory documentation for later reconciliation. No unsupported protocol is promoted to implemented or required by this inventory.

#### OAuth/OIDC extensions and interaction (AUTH-02/05/06/07/12)

Source: [OAuth guide, supported and unsupported features](https://github.com/infocyph/Foundation/blob/20ad618414cc9f912e0c405edd76ee4b99056348/docs/oauth-2.1.rst#L435-L489).

| ID | Documented limitation | Disposition |
| --- | --- | --- |
| AD-01 | Dynamic client registration not provided; explicit insert-only client administration is supported. | D: assess controlled registration, authentication, metadata validation and lifecycle policy; not automatically required. |
| AD-02 | OAuth Device Authorization Grant not provided. | D: assess native Epicrypt support and user-code/rate/expiry/consent requirements; optional. |
| AD-03 | Resource Owner Password Credentials/password grant and implicit grant excluded. | X: keep excluded; use Authorization Code + PKCE or appropriate client credentials. |
| AD-04 | Pushed Authorization Requests (PAR) not provided. | D: evaluate with native protocol owner; require one-use request binding and client policy. |
| AD-05 | OIDC public subject identifiers only; pairwise subjects absent. | G/D: evaluate privacy-preserving pairwise identity and sector/client mapping before changing subjects. |
| AD-06 | No generic social-login/provider abstraction; existing OIDC is authorization-server side, not federation. | G: AUTH-12 candidate external OIDC relying-party/login/link/unlink, explicit trust, state/nonce/PKCE and identity ownership; do not duplicate Epicrypt. |
| AD-07 | Built-in consent controller cannot perform interactive fresh login/account selection; max_age=0 returns login_required, direct issuance rejects zero-age without current interaction proof. | G: AUTH-02/12 interactive proof contract, prompt/login/account selection/consent continuity, no reusable timestamp shortcut. UI remains application-owned. |
| AD-08 | JAR/JARM, richer client authentication, token exchange, Rich Authorization Requests and new proof-of-possession profiles not implicitly supported. | D: separate design/threat model/native capability review; no blanket extensions promise. DPoP on current token/resource path, registered private_key_jwt and existing grants are already supported. |
| AD-09 | No application replacement of Epicrypt protocol/crypto mechanics. | X: preserve specialist ownership. |
| AD-10 | Project protocol tests are not external conformance; OAuth 2.1 draft terminology and exact RFC references in docs require current verification at release. | D/C: independent interoperability/conformance when approved; no final-RFC or certification claim from internal tests. |

#### Authentication, credential assurance and application boundaries (AUTH-01/02/03/07/08)

Sources: [advanced authentication](https://github.com/infocyph/Foundation/blob/20ad618414cc9f912e0c405edd76ee4b99056348/docs/security/advanced-authentication.rst), [authentication](https://github.com/infocyph/Foundation/blob/20ad618414cc9f912e0c405edd76ee4b99056348/docs/security/authentication.rst), [OTP](https://github.com/infocyph/Foundation/blob/20ad618414cc9f912e0c405edd76ee4b99056348/docs/otp.rst), [authorization](https://github.com/infocyph/Foundation/blob/20ad618414cc9f912e0c405edd76ee4b99056348/docs/security/authorization.rst), [notifications](https://github.com/infocyph/Foundation/blob/20ad618414cc9f912e0c405edd76ee4b99056348/docs/services/notifications.rst).

- AD-11 (G): Core starter does not ship complete enrollment/login/passkey HTTP/UI ceremonies; passwordless admission consumes proof but does not itself create a session. Pre-auth MFA verifies identity/epoch but does not create account-wide satisfaction. Unify trusted continuation and final session establishment, enforce applicable MFA/step-up on every intended entry point; avoid forcing UI or optional packages on Core.
- AD-12 (G/O): PAT issuance requires original authorized account snapshot; callers currently authorize requested abilities, enforce recent-auth/CSRF. StepUpManager trusts caller's successful method verification. Passkey registration requires original account snapshot, application-owned ceremony policy/RP/origin. Make safe high-level proof/authorization composition available; keep trusted low-level operations distinct; do not auto-grant authority from raw payloads.
- AD-13 (G): Impersonation has no built-in authority grant, independent persistence or single-use guarantee; actor/target revalidation and auditing exist. Design bounded revocable server-owned lifecycle and explicit policy. Resource authorization and tenant ownership remain explicit; route parameters are not ownership.
- AD-14 (G/O): OTP selection does not provide out-of-band delivery or a finished enrollment route. Auth notification sender defaults to null/collect; application must select native delivery, trusted destinations, verify configured sender and handle required delivery failures. Evaluate secure delivery adapters and coherent challenge/recovery flow, not duplicate SMTP or OTP engines. Delayed reset/verification notifications require original epoch and destination recheck; custom notifier/store atomic contracts must remain enforceable.
- AD-15 (X/O): Memory/simple drivers, local array TTL/counters and fake passkey/notifier are development-only for distributed security; shared durable atomic replay/consumption required. Passkey selection does not enable MFA; OTP driver requires explicit crypto feature. Keep optionality, production guards and fail-closed behavior. Development TTL/counter incremental reclamation is not hard capacity; review bounded memory in AUTH-09 rather than advertise production suitability.
- AD-16 (G/X): Temporary login/MFA lockout does not revoke already accepted session/MFA satisfaction; fixed window does not reset counters on success. Explicitly decide policy for new admission vs existing credentials, preserve original-window accounting, monotonic restrictions and epoch invalidation. Unknown/unbound challenge does not charge account budget. Native admission uses fresh owning transaction, custom stores must honor same atomicity; no caller snapshot substitution.
- AD-17 (X/O): Passwordless cache consumption and SQL admission are not a distributed transaction; failure after consumption needs a fresh link. Preserve fail-closed single use and document recovery; do not restore consumed proof or fake distributed atomicity. OTP CAS, replay, passkey credential record revision, cancellation and recovery-secret protection remain native ownership boundaries.

#### Browser sessions, CSRF, risk and operational readiness (AUTH-02/03/09/11/13)

Sources: [sessions/CSRF](https://github.com/infocyph/Foundation/blob/20ad618414cc9f912e0c405edd76ee4b99056348/docs/security/sessions-csrf.rst), [secure browser tutorial](https://github.com/infocyph/Foundation/blob/20ad618414cc9f912e0c405edd76ee4b99056348/docs/tutorials/secure-browser-session.rst), [risk admission](https://github.com/infocyph/Foundation/blob/20ad618414cc9f912e0c405edd76ee4b99056348/docs/security/risk-admission.rst), [production](https://github.com/infocyph/Foundation/blob/20ad618414cc9f912e0c405edd76ee4b99056348/docs/security/production.rst), [database migrations](https://github.com/infocyph/Foundation/blob/20ad618414cc9f912e0c405edd76ee4b99056348/docs/tutorials/database-migrations.rst).

- AD-18 (G/O): BrowserSession and AuthSession are separate. Application currently rotates browser session after login or authority change and invalidates on logout; evaluate coherent high-level lifecycle integration to prevent missed rotation, preserve stateless route cold path. CSRF never uses query/cookie alone; origin checking uses trusted proxy context. Session finalizes before stream emission, no mutation afterward; finite lock ownership and failure propagation required.
- AD-19 (O/X): Risk protection is opt-in selected login route, not authentication/authorization replacement. JA4/ASN/IP provenance requires measured trusted edge and sanitized headers, no header-based identity. Trusted device relief needs independent host-verified possession plus current session/device, never client ID. Shadow mode observes only. Native provider proof/clearance one-use, exact identity and shared non-evicting consistency authority. Bulkhead bounds capacity but does not launch or interrupt workers; dedicate bounded blocking-hash pool/service, never block shared loop and claim isolation. Operator config and real native host/provider/soak qualification remain necessary, not a request for Foundation to implement edge fingerprinting or process supervisor.
- AD-20 (G/O): Core Auth and separate DB browser-session schemas provision via typed installers, not module:schema:sync. Readiness must distinguish configured/installed from correct operational topology and verify migration integrity (AUTH-10/11). Shared auth cache/file/database backends require correct ownership, TTL, lock/atomic consistency; no implicit cross-host file or in-memory state.
- AD-21 (D/O): Fakes/in-process HTTP cannot certify TLS/proxy/FastCGI, distributed replay, live host cancellation, actual backend or multi-node permission revocation. Preserve production qualification gates, persistent principal isolation and same-generation state/secret restore; no new claims from documentation. Auth-specific focused tests under AUTH-13; broader B20 later.

#### Clean-break and historical documentation (AUTH-10/11; FS87/B19 later)

Sources: [migration guide](https://github.com/infocyph/Foundation/blob/20ad618414cc9f912e0c405edd76ee4b99056348/docs/foundation-4-migration.rst), [retained-data rehearsal](https://github.com/infocyph/Foundation/blob/20ad618414cc9f912e0c405edd76ee4b99056348/docs/foundation-4-retained-data-rehearsal.rst), [release notes](https://github.com/infocyph/Foundation/blob/20ad618414cc9f912e0c405edd76ee4b99056348/docs/foundation-4.0-release-notes.rst), [module guide](https://github.com/infocyph/Foundation/blob/20ad618414cc9f912e0c405edd76ee4b99056348/docs/modules.rst).

- AD-22 (X/G): Historical MFA/passkey and OAuth upgrades/family backfills unsupported; current-layout schema required. Historical application refresh digests and epoch-0 credentials must be invalidated/reissued, not bound retroactively. Retain family state as required, no independent unsafe prune; do not mix old/new writers. Explicit safe migration/reset/export decision and full schema drift detection remain AUTH-11; previous-version compatibility not mandated.
- AD-23 (C/D): Historic cross-major data rehearsal, older library floors and release-note HTTP/3 edge parity are historical, not current guarantees. Performance described as discontinued conflicts with current deferral. Existing passkey readiness language implying index verification is stronger than current selected-column implementation. Reconcile during deferred documentation work; never imply supported HTTP/3 or certified performance.
- AD-24 (O/D): Code pointer rollback cannot reverse credentials/schema/queue formats; selected historical SQLite/Redis backup evidence does not certify full production disaster recovery, external secrets/objects or customer migration. Operator-coordinated consistent recovery point and backup verification retained. No automatic destructive rollback.

The doc inventory extends AUTH-01–14 acceptance; do not create parallel implementation batches for duplicates. Before implementation decide AD-01/02/04/05/08 optional protocol extensions with maintainer, and scope native federation/service accounts; keep AD-03/09 deliberate exclusions. Record each AD item as approved implementation, retained boundary, deferred or rejected once scope is settled.

## Remaining release work (deferred until maintainer feedback closes)

| Phase | Status | Remaining acceptance |
| --- | --- | --- |
| FS87 | Deferred | Two unreconciled documentation paths (migration and OAuth guide); broader doc consistency and all AD-23 corrections after implementation. Mandatory strict Sphinx stays enabled. |
| B18 | Deferred | Correct benchmark callback/result validation, CacheLayer true operation percentiles and soak methodology, Epicrypt UserInfo/PAT/password fixture parity, cleanup/legacy report names; hosted A/A then A/B FPM/Runwire, successful RPM, p95/p99, errors, memory/soak and variance budgets. |
| B19 | Deferred | Final docs, public contract verifier, migration/reset and distribution review, remove unnecessary files, release version and artifacts; no publication authorized. |
| B20 | Deferred | Exact-head native Runwire serving, Redis Cluster, SMTP/Mailpit, gRPC, published Infbyte candidate module lifecycle default/no-dev; frozen 158 HTTP tuples plus two native controls, candidate fixture migrations (including security epoch AccessTokenClaims in HttpOrders), previous CSRF/multipart/producer cleanup failures retest; FND-005 external concurrent relay/SIGKILL/uncertain commit, storage links, remaining external risk/host and browser/tenant paths. Post-publication separate playground sync and 2,177 routine tuples plus native gRPC; preserve retired scenarios as historical evidence. |

Outstanding historical follow-ups remain traceable in the archived plan (including account memory/native predicate parity, PAT malformed timeline and subject revision growth, worker pipe deadlines/fixture cleanup, lockout race aging, command catalog duplicate detection, and other per-file follow-ups). Review impacted ones during feedback and others at appropriate acceptance; archiving is not closure.

## Historical evidence and retained engineering dispositions

- [Immutable full remediation history, including all earlier batch commits, per-file input/output hashes and unresolved follow-ups](https://github.com/infocyph/Foundation/blob/20ad618414cc9f912e0c405edd76ee4b99056348/qa/plans/foundation-production-remediation.md). Completed sections removed from the active file by maintainer authorization; no evidence erased from Git. Earlier scope decisions and superseded historical statuses are not live queues.
- [Exact B17 baseline plan](https://github.com/infocyph/Foundation/blob/11ca07eb538640234655bedb42461bdf099298a0/qa/plans/foundation-production-remediation.md), [FS ledger](https://github.com/infocyph/Foundation/blob/20ad618414cc9f912e0c405edd76ee4b99056348/qa/plans/foundation-fs-ledger.tsv), [hosted B17](https://github.com/infocyph/Foundation/actions/runs/49077432324). FS ledger tracks baseline source content, metadata excluded from self-hash; re-review changed paths only.
- [Playground feedback](https://github.com/infocyph/infbyte-app-experiment/tree/main/feedbacks), [Foundation feedback](https://github.com/infocyph/infbyte-app-experiment/blob/main/feedbacks/foundation.md), [defect register](https://github.com/infocyph/infbyte-app-experiment/blob/main/qa/production-defect-register.md), [PHPForge principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md) reviewed blob c1f68be02b22a4d3377b7be91f563b12e7f68955. All 13 first-party library floors aligned at baseline: ArrayKit 5.4.0, CacheLayer 4.2, InterMix 11.3, Runwire 4.1.1, UID 6.0.2, Webrick 6.2, DBLayer 6.4, Epicrypt 3.4, Omnibus 4.1, OTP 7.1, Pathwise 4.3, ReqShield 3.4, TalkingBytes 2.4.
- Structural baseline 4.0.1 → B17: 680→634 PHP files, 572→532 named classes, 3831→3818 methods, 76120→78685 physical lines, 2200→2226 public methods, zero by-reference foreach. Not a performance claim. Historical rule register below intentionally retains partial conditions; later B16R09 reconciled active paths and B17 passed, but not universal independent rule certification.

| Rule | Family | Required evidence | Historical disposition (see archive for subsequent evidence) |
| --- | --- | --- | --- |
| EXEC-01 | Before Implementation | Track each disposition, batch and exact-head verification | Partial: EP01 exact inventory, PHPForge blob pin and 101 rule-group register maintained before subsequent batches; remaining per-condition dispositions open |
| EXEC-02 | During Implementation And Context Recovery | Track each disposition, batch and exact-head verification | Partial: each EP batch committed with synchronized evidence; exact-head diagnostics and native release source rechecked; final sweep not closed |
| EXEC-03 | Before Reporting Completion | Track each disposition, batch and exact-head verification | Partial: 2e91e62 exact mandatory run 24/24 passed, zero unresolved threads; exact inventory source tree and deferred gates recorded. New-head and final full acceptance pending. |
| CORE-01 | Core Policy And Change Discipline | Check boundaries and contract ownership | Partial: EP03e–h remove forwarding and preserve explicit boundary ownership, EP07d–f correct trust and lifecycle issues; remaining source review open |
| CORE-02 | Universal Applicability | Check boundaries and contract ownership | Partial: whole-tree declaration inventory and EP01e named boundary audit extend beyond individual feature batches; complete per-condition semantic review still open |
| FLOW-01 | Tooling And Workflow | Inspect existing gates and review diagnostics | Verified mandatory tooling at a2f8f1f (48536312458): 24/24 mandatory checks passed. Extended and benchmark gates remain deferred. |
| FLOW-02 | Quality-Gate Issue Resolution | Inspect existing gates and review diagnostics | Verified known mandatory diagnostics at a2f8f1f: six QA and three analysis lanes passed, zero unresolved threads. EP12ae corrections accepted. New test/doc head requires revalidation. |
| FLOW-03 | Agent Execution, Tool And Token Efficiency | Inspect existing gates and review diagnostics | Partial: targeted exact-ref reads, batched tool retrieval and existing hosted inventory; no separate QA workers or local test runs |
| FLOW-04 | PHPForge Command Preference | Inspect existing gates and review diagnostics | Verified hosted PHPForge QA and analysis at a2f8f1f; no local/manual validation. Deferred tools not certified. |
| FLOW-05 | Repository And System Command Preference | Inspect existing gates and review diagnostics | Partial: exact GitHub tree/commit/log retrieval and existing hosted inventory used; broader semantic review remains |
| FLOW-06 | Search And Inspection Efficiency | Inspect existing gates and review diagnostics | Partial: exact-branch targeted source reads and default-branch caller searches; current branch reference integrity remains hosted |
| FLOW-07 | Command And Tool Output Discipline | Inspect existing gates and review diagnostics | Partial: compact job failure extraction and exact diagnostic comparisons; no broad logs stored in production |
| FLOW-08 | Implementation Efficiency | Inspect existing gates and review diagnostics | Partial: coherent batches, existing owners and focused regressions instead of new workers or generic abstractions |
| FLOW-09 | Reasoning And Context Efficiency | Inspect existing gates and review diagnostics | Partial: deterministic AST inventory delegated to existing PHP 8.5 job; human semantic review retained for collision, ownership and migration decisions |
| FLOW-10 | Verification Efficiency | Inspect existing gates and review diagnostics | Partial: 2e91e62 retained until all 24 mandatory jobs completed; current changes require fresh exact-head proof. Extended qualification remains deferred. |
| FLOW-11 | Response Efficiency | Inspect existing gates and review diagnostics | Partial: tracker and PR report separate exact hosted results, cancelled jobs and unmeasured source improvements; final closure pending |
| FLOW-12 | Efficiency Safety Rule | Inspect existing gates and review diagnostics | Partial: result/clock/provider boundaries retained where reduction changes guarantees; no detector weakening or performance claim |
| PERF-01 | Sustained Throughput Objective | Review source cost; measured acceptance deferred | Deferred by maintainer: sustained successful RPM acceptance requires extended performance runs; EP05/06 source cost changes are not measured |
| PERF-02 | Application And Library Throughput | Review source cost; measured acceptance deferred | Deferred by maintainer: application and specialist throughput measurement disabled until source sweep closure; no RPM claim |
| PERF-03 | Performance Measurement | Review source cost; measured acceptance deferred | Deferred by maintainer: source-level review continues, no measured RPM acceptance |
| PERF-04 | Benchmark Diagnostics | Review source cost; measured acceptance deferred | Deferred by maintainer: benchmark diagnostics not executed |
| PERF-05 | Required Benchmark Coverage | Review source cost; measured acceptance deferred | Deferred by maintainer: required benchmark coverage not executed |
| PERF-06 | Optimization Rules | Review source cost; measured acceptance deferred | Partial: EP05a–f/EP06b–f remove redundant scans, maps, forwarding and repeated work; measured cost acceptance deferred |
| PERF-07 | Acceptance And Regression Budgets | Review source cost; measured acceptance deferred | Deferred by maintainer: regression budgets not measured |
| COMPAT-01 | Runtime Support And Upgrade Policy | Inspect supported runtime, public callers and migration | Verified mandatory PHP 8.4/8.5/8.6 stable/lowest QA, consumer and analyzer lanes at a2f8f1f. Native host and full consumer workload qualification remain open. |
| COMPAT-02 | Public API And Language Compatibility | Inspect supported runtime, public callers and migration | Partial: 2e91e62 mandatory matrix green; refresh-family forward migration/backfill and stopped-writer contract, rollback approval, numeric CLI validation and fresh-project capture covered. Downstream published graph and later consent change pending. |
| COMPAT-03 | Coding Style And File Basics | Inspect supported runtime, public callers and migration | Verified mandatory style and syntax checks at a2f8f1f. New test/doc head requires exact verification. |
| COMPAT-04 | Comments, PHPDoc And Documentation Examples | Inspect supported runtime, public callers and migration | Partial: migration and OTP configuration documentation updated alongside affected code; Sphinx and downstream docs acceptance deferred |
| COMPAT-05 | PHP-FIG Standards Selection And Status | Inspect supported runtime, public callers and migration | Partial: EP04f documents directly consumed accepted PSRs and PHPForge PER style; interface versions align with native package constraints; complete public interoperability verification pending |
| TYPE-01 | Type Safety And Data Boundaries | Inspect input boundaries and typed control paths | Partial: 2e91e62 PHPStan and Psalm passed across all three runtimes; EP12ab precise optional-field assertions, EP11l strict integer parsing and EP08ad string identities. Semantic boundary audit not certified. |
| TYPE-02 | Control Flow, Branching And Exceptions | Inspect input boundaries and typed control paths | Partial: EP07d independent redirect checks, EP09c failed initialization refusal and EP08c primary-exception recovery; full control-flow review pending |
| STRUCT-01 | Cohesion, Size And Complexity | Inventory declarations, callers, cohesion and redundant hops | Partial: 2e91e62 all mandatory analysis and complexity gates passed at existing limits; EP12x cohesive replacement-policy extraction and new EP03m consolidation. Remaining large owner cohesion review open. |
| STRUCT-02 | Default Ownership Rule | Inventory declarations, callers, cohesion and redundant hops | Partial: EP03d/e/g/h consolidate existing Webrick/Ability/normalizer/enrollment ownership; retain meaningful provider contracts |
| STRUCT-03 | Source-File And Type-Count Review | Inventory declarations, callers, cohesion and redundant hops | Measured on hosted a2f8f1f PR merge d741acb6, job 149116738366: 650 files, 546 classes, 3706 methods vs 680/572/3831; physical lines 76373 vs 76120. Counts do not certify semantic simplification. |
| STRUCT-04 | New Type Justification | Inventory declarations, callers, cohesion and redundant hops | Partial: one new migration type AuthOAuthRefreshFamilySchema justified by independent durable family identity, forward/backfill/rollback ownership; EP07ab and EP03m add no type. Retain legitimate adapter and lifecycle boundaries. |
| STRUCT-05 | Remove Unnecessary Abstractions | Inventory declarations, callers, cohesion and redundant hops | Partial: EP03m removes one net method in shared CLI table conversion, earlier EP11l removes duplicate numeric parsers. Do not remove provider/adapter types solely for small size; remaining structural candidates open. |
| STRUCT-06 | Keep Small Classes When They Represent | Inventory declarations, callers, cohesion and redundant hops | Partial: current reread of clock adapters, OAuth audience/error/JWKS/OIDC providers, audit decorator, native operation, cleanup, scoped messaging, preset and graph owners confirms distinct contract or lifecycle responsibility; remaining 129 small-class inventory classifications not all individually closed. |
| STRUCT-07 | Private Method Preference | Inventory declarations, callers, cohesion and redundant hops | Partial: EP03f/g remove trivial forwarding, preserve default-bearing and strict validator methods; remaining private-method review open |
| STRUCT-08 | Class Consolidation Rules | Inventory declarations, callers, cohesion and redundant hops | Partial: B16R02 native password/clock/lifecycle and EP03e/g/h cohesive owners; review unrelated lifecycles separately |
| STRUCT-09 | Result-Type Consolidation | Inventory declarations, callers, cohesion and redundant hops | Partial: EP02b reviewed 36 Auth result/outcome types; retain distinct values, remove six OTP forwarding methods; other domains remain |
| STRUCT-10 | Public Capability Budget | Inventory declarations, callers, cohesion and redundant hops | Partial: EP03d/e/h remove duplicate HTTP/ability/OTP entrypoints, document BC; public capability review ongoing |
| STRUCT-11 | Call-Hop Reduction | Inventory declarations, callers, cohesion and redundant hops | Partial: EP05a–f, EP03c–h and EP08d/e reduce redundant work/forwarding and pre-insert queries; final exact-head validation pending |
| STRUCT-12 | Structural Review Triggers | Inventory declarations, callers, cohesion and redundant hops | Partial: hosted declaration inventory and additional candidate ranking, manual classification pending |
| STRUCT-13 | Non-Blocking Structural Review Thresholds | Inventory declarations, callers, cohesion and redundant hops | Partial: nonblocking candidate list; physical spans and named class method count are not executable-LOC density metrics |
| STRUCT-14 | Interfaces, Containers And Extension Contracts | Inventory declarations, callers, cohesion and redundant hops | Partial: stateless final matcher removed, native provider interfaces and credential-free protocol projection retained; remaining substitution audit open |
| STRUCT-15 | Dependency Containers And Composition Roots | Inventory declarations, callers, cohesion and redundant hops | Partial: B16R registrar consolidation and EP03f remove trivial adapters; DBLayer factory scope-dependent container access retained pending safe narrow-resolver review |
| STRUCT-16 | Enums, Constants And Value Types | Inventory declarations, callers, cohesion and redundant hops | Partial: typed status/result distinctions reviewed in EP02b; no enum collapse across incompatible security/lifecycle stages |
| STRUCT-17 | Autoloadable Symbol And File Behavior | Inventory declarations, callers, cohesion and redundant hops | Partial: native symbol ownership architecture test and exact hosted declaration inventory; final file-side-effect review open |
| REQUEST-01 | Request-Path Execution | Trace compiled and runtime HTTP paths | Partial: EP03d native RouterKernel and EP09c failed initialization refusal; frozen HTTP host qualification deferred |
| REQUEST-02 | Lazy, Eager And Prefetched Loading | Trace compiled and runtime HTTP paths | Partial: EP05b avoids repeated scoped lookups and EP09c preserves lazy untouched routes; current host coverage pending |
| REQUEST-03 | HTTP Messages, Handlers And Middleware | Trace compiled and runtime HTTP paths | Partial: native Webrick kernel/middleware and browser session ownership preserved; complete transport qualification deferred |
| REQUEST-04 | JSON And Request Bodies | Trace compiled and runtime HTTP paths | Partial: EP09d bounded single-decode AOTP input, native Webrick request parsing and OAuth bounded form grammar; EP01e JSON/body inventory pending; full host coverage deferred |
| REQUEST-05 | Serialization And Output | Trace compiled and runtime HTTP paths | Partial: SessionPayload caches encoded JSON and EP09c refuses uninitialized persistence; remaining serialization paths pending |
| MEM-01 | Arrays, Strings And Membership | Inspect loops, allocations, retained state and cleanup | Partial: EP05e/EP06c ordered string-ID indexes remove linear assignment membership scans; remaining collection paths pending |
| MEM-02 | Native Array And String Operations | Inspect loops, allocations, retained state and cleanup | Partial: EP12d uses native array_any, EP05e ordered indexes; EP12j retains analyzer-safe named-map traversal; remaining native operation sweep open |
| MEM-03 | Selection And Performance Rules | Inspect loops, allocations, retained state and cleanup | Partial: EP05e indexed assignments and EP05g incremental tail scan; choose actual access patterns, measure final tradeoffs later |
| MEM-04 | Select By Access Pattern | Inspect loops, allocations, retained state and cleanup | Partial: EP05e indexed assignments, EP06e scalar first-resolved identity; remaining access patterns pending |
| MEM-05 | Ordering, Lifetime And Correctness Constraints | Inspect loops, allocations, retained state and cleanup | Partial: EP05e/EP07c/e preserve assignment, OAuth and session string identities; exact hosted acceptance pending |
| MEM-06 | Adoption And Verification | Inspect loops, allocations, retained state and cleanup | Partial: targeted collection and long-line regressions accompany changes; full exact-head hosted and allocation measurement pending |
| MEM-07 | Iteration And Algorithmic Work | Inspect loops, allocations, retained state and cleanup | Partial: EP03f registrar removal retained but direct named-map optimization withdrawn in EP12j; EP05g log-tail incremental scan, EP03i optional closure removal; remaining paths open |
| MEM-08 | By-Reference `foreach` Cleanup | Inspect loops, allocations, retained state and cleanup | Verified no syntactic by-reference foreach loops in production source subtree a541c950 at 2e91e62, identical to hosted a502f4d inventory (650 PHP files). New source edits do not introduce reference loops; refresh hosted inventory after current batches. |
| MEM-09 | Data Movement, Memory And Variable Lifetime | Inspect loops, allocations, retained state and cleanup | Partial: EP06b/c/e detached cleanup, empty buckets and first-ID state; memory qualification deferred |
| SEC-01 | Security And Operational Safety | Audit trust boundaries, algorithms, identity and clock contracts | Partial: EP07d–k redirects, string session identities, failed initialization, cache domains, bounded AOTP and bcrypt truncation; EP08g/h file persistence; final trust audit open |
| SEC-02 | Security-Critical Libraries And Time | Audit trust boundaries, algorithms, identity and clock contracts | Partial: B16R native Epicrypt/OTP/UID adapters; EP04c Redis counter contract checked; remaining crypto policy review open |
| SEC-03 | Time And Clock Boundaries | Audit trust boundaries, algorithms, identity and clock contracts | Partial: B16R03 fixed-window deadline and overflow tests, EP04c local/native parity; deployment timing evidence pending |
| SEC-04 | Hashing And Identifier Selection | Audit trust boundaries, algorithms, identity and clock contracts | Partial: hosted 2e91e62-equivalent inventory reports 42 hash, eight hash_file, five HMAC and 40 hash_equals calls. Native protocol and retained data identities reviewed at targeted boundaries; full dynamic call/entropy and collision audit remains open. |
| SEC-05 | Non-Cryptographic Hashing | Audit trust boundaries, algorithms, identity and clock contracts | Partial: SHA3-256 transient stale-plan guards; a2f8f1f mandatory QA verified derived namespace collision checks across configured stores/tiers. Independent app/coordination/operational identity ownership remains separate. |
| SEC-06 | Cryptographic Digests | Audit trust boundaries, algorithms, identity and clock contracts | Partial: preserve existing SHA-256 persisted OTP/OAuth/release identities and protocol digests; SHA3-256 for transient plan guard, security cache keys and new passkey identity. EP07ab revalidates stored consent fingerprint; new-head proof pending. |
| SEC-07 | Unique And Opaque Identifiers | Audit trust boundaries, algorithms, identity and clock contracts | Partial: UidAuthIdGenerator uses native UID UUIDv7/ULID; browser sessions and admission owners use random_bytes; persisted uniqueness and bounded collision retry audit remains |
| SEC-08 | HMAC Selection And Usage | Audit trust boundaries, algorithms, identity and clock contracts | Partial: all five named HMAC call sites reviewed: two in-memory recovery code SHA3-256 and risk device/authority/telemetry HMAC-SHA256. Preserve domain separation and current key formats; full provider key lifecycle and external parity pending. |
| SEC-09 | OTP, Passwords And Randomness | Audit trust boundaries, algorithms, identity and clock contracts | Partial: EP07j/k native bcrypt cost and byte limits, native Epicrypt password engine/OTP protocol contracts preserved; legacy reset risk, full secret/randomness inventory and capacity measurements pending |
| SEC-10 | Cryptographic Benchmarking | Audit trust boundaries, algorithms, identity and clock contracts | Deferred by maintainer: cryptographic benchmark measurements not executed |
| DATA-01 | Database Access And Storage | Trace transactions, queries, cache and remote ownership | Partial: a2f8f1f mandatory QA/transaction green including refresh family, persisted consent identity and native transaction tests. B09c connected relay and B07b role-backed consent regression added, pending exact-head and original external workload proof. |
| DATA-02 | PDO And Database-Extension Compatibility | Trace transactions, queries, cache and remote ownership | Partial: 2e91e62 all six QA lanes passed including configured SQL engines; no reported ODBC failure in exact green run. Full deployment driver parity and benchmark acceptance remain separate. |
| DATA-03 | External I/O And Concurrency | Trace transactions, queries, cache and remote ownership | Partial: EP08e two-process assignment contention fixture and EP08f fail-fast local lock; remaining external timeout/retry audit open |
| DATA-04 | Attached Resources And Service Boundaries | Trace transactions, queries, cache and remote ownership | Partial: EP06b lease ownership, EP08d/f native dialect and local lock boundaries, EP04c local/native separation; external-resource acceptance pending |
| DATA-05 | HTTP Client Interoperability | Trace transactions, queries, cache and remote ownership | Partial: CommunicationProfiles owns concrete native TalkingBytes selection with production TLS verification; risk challenge uses bounded native Runwire destination/deadline policy; generic PSR-18 not substituted for native trust-boundary contracts; complete adapter review pending |
| DATA-06 | Caching | Trace transactions, queries, cache and remote ownership | Partial: a2f8f1f mandatory QA verifies native tier aliases and malformed key rejection, derived namespace collision handling, topology readiness and node path boundaries. External Redis cluster and backend topology qualification remain deferred. |
| DATA-07 | Cache Interoperability | Trace transactions, queries, cache and remote ownership | Partial: published CacheLayer 4.2 CacheInterface intentionally extends PSR-6 and PSR-16; native named stores/atomic state/locks, EP07g domain safety; independent interop and cached-null/multikey review pending |
| OBS-01 | Events And Extension Points | Trace event/log delivery and diagnostic costs | Partial: MessagingServiceProvider registers native Omnibus ListenerMap and PSR-14 aliases with explicit configured listeners; direct auth audit persistence retained; delivery/listener failure review pending |
| OBS-02 | Logging And Diagnostic Cost | Trace event/log delivery and diagnostic costs | Partial: EP05d and EP12d/e pre-normalize redaction and use native predicate; new-head and measured cost acceptance pending |
| OBS-03 | Logs As Event Streams | Trace event/log delivery and diagnostic costs | Partial: JsonLogger uses PSR-3 application substitution and JSONL error_log/file outputs; EP05g tail cost fix; external routing/retention and release/correlation field completeness pending |
| OBS-04 | Logging Interoperability | Trace event/log delivery and diagnostic costs | Partial: PSR-3 application logger boundary retained, LoggingIntegrationTest covers substitution |
| CONFIG-01 | Composer, Dependencies And Autoloading | Inspect dependency and generated metadata lifecycle | Partial: all 13 first-party constraints rechecked against releases on 2026-12-10 (DBLayer 6.4, Runwire 4.1.1, Omnibus 4.1); six production consumers passed at 2e91e62. Actual deployment autoloader and OPcache measurements remain open. |
| CONFIG-02 | Dependency Declaration And Isolation | Inspect dependency and generated metadata lifecycle | Partial: six core dependencies/eight opt-in groups and hosted no-dev consumer gates; final optional matrix deferred |
| CONFIG-03 | Interoperability Package Dependencies | Inspect dependency and generated metadata lifecycle | Partial: EP04f declares directly consumed PSR-3/6/11/14/16/20 packages; native implementations and optional-module separation retained; hosted matrix and independent interoperability coverage pending |
| CONFIG-04 | Configuration And Generated Metadata | Inspect dependency and generated metadata lifecycle | Partial: a2f8f1f mandatory QA and consumer checks verify module plan freshness, tier descriptors and normalized cache readiness. External concurrent deployment and full generated lifecycle proof pending. |
| CONFIG-05 | Deploy Configuration And Secrets | Inspect dependency and generated metadata lifecycle | Partial: process-local release identity, native purpose-key environment resolution and production TLS/profile validation inspected; EP07k driver-aware password policy; remaining secret/normalization paths pending |
| CONFIG-06 | OPcache-Friendly Loading And Filesystem Resolution | Inspect dependency and generated metadata lifecycle | Partial: a2f8f1f mandatory QA verifies node-cache point-in-time containment and previously established release path rules; deployment-controlled ancestors and filesystem mutation limitations retained. OPcache deployment proof pending. |
| OPS-01 | Runtime Model And Process Management | Trace process, deployment and shutdown ownership | Partial: B16R native Runwire process/Omnibus worker pools and EP06e fork safety state; host qualification deferred |
| OPS-02 | Stateless And Share-Nothing Processes | Trace process, deployment and shutdown ownership | Partial: WorkerRuntime/SchedulerRuntime execute fresh scoped state, production guard rejects memory auth storage, native cache/session backing policy; replacement and multi-host qualification deferred |
| OPS-03 | Service Endpoints And Port Binding | Trace process, deployment and shutdown ownership | Partial: explicit serve host/port/runtime selection documented, Runwire owns listener and host lifetime; no new socket ownership; actual native host qualification deferred |
| OPS-04 | Process Types And Concurrency | Trace process, deployment and shutdown ownership | Partial: native Runwire 4.1.1 and Omnibus 4.1 managed process ownership, distinct worker/scheduler execution scopes, EP03i optional callback allocations; deployment capacity/host qualification deferred |
| OPS-05 | Disposability And Graceful Shutdown | Trace process, deployment and shutdown ownership | Partial: EP06b primary failure preservation and EP09c interrupted session refusal; cleanup tests retained |
| OPS-06 | Runtime Limits And Diagnostics | Trace process, deployment and shutdown ownership | Partial: bounded risk deadlines, registry status and EP08h operational staging; runtime memory-limit and build/SAPI/JIT observations not yet established |
| OPS-07 | Build, Release And Deployment | Trace process, deployment and shutdown ownership | Partial: EP08a–h standalone config rollback/locking, complete session/operational staging; no distributed or reader-atomic claim; immutable release gates pending |
| OPS-08 | Codebase And Release Identity | Trace process, deployment and shutdown ownership | Partial: immutable generation manifest uses Composer dependency fingerprint, trusted SHA256 and generation leases; EP08h complete registry staging; final build provenance check pending |
| OPS-09 | Build, Release And Run Separation | Trace process, deployment and shutdown ownership | Partial: compiled non-web/web generation and trusted process-local bootstrap separate build/release/run, EP03i canonical path ownership; complete production activation and rollback gates pending |
| OPS-10 | OPcache Capacity, Warm-Up And Observability | Trace process, deployment and shutdown ownership | Partial: EP01e exact-tree OPcache API candidates and immutable release ownership; deployment SAPI capacity/warm-up/monitoring measurements deferred |
| OPS-11 | Development And Production Parity | Trace process, deployment and shutdown ownership | Partial: hosted PHP 8.4/8.5/8.6 stable/lowest, SQLite/MySQL/PostgreSQL/Redis/Valkey/Memcached services, native host/deployment parity deferred |
| OPS-12 | Administrative And One-Off Processes | Trace process, deployment and shutdown ownership | Partial: a2f8f1f hosted QA verifies destructive migration approval, ambiguous/overflow selectors, pruning retention and runtime scheduler budgets. Final resume/runbook and external recovery evidence open. |
