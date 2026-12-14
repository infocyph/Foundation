# Foundation Auth target relational design

Status: AUTH-DDL-01 reference design, 2026-12-13. Source baseline `bb31c9e9b437a834fc6f46d5ad899c8115ae716f`. [Full PostgreSQL reference DDL](foundation-auth-schema.sql), 49 candidate tables including optional extensions. This is a design artifact, not an installed migration, production certification, or authorization to reset existing data.

## User vs account

- auth_users: human user record (id, optional display_name, status, created_at, updated_at, deleted_at, non-security metadata). No password, token, role list or login identifier in the user row. Application-specific profile, contact preferences, business customer/employee records remain application-owned and can reference the stable user ID.
- auth_accounts: actual authenticated principal, realm, human/service kind, lifecycle status, security epoch and timestamps. auth_user_accounts links one user to at most one account per realm; a user may have no login, or accounts in multiple realms. A service account has no human user link. Human accounts must have exactly one user link before activation; service accounts must have none. Enforce these cross-table predicates transactionally; no implicit account creation or account linking by matching unverified email. User disable/delete must deny its human accounts and advance affected epochs atomically; do not admit solely by account status while user disabled. Account identifiers and credentials remain account-specific; verified email is not a global user attribute. Design an explicit trusted user/account onboarding API and no unnecessary user lookup for service accounts.
- auth_account_identifiers: realm/type/normalized value unique, independently verified at a trusted instant. Store original display value and normalized UTF-8 bytes plus their non-null byte length; normalize type-specific values with documented case policy, avoid silently folding email local parts; ambiguous untyped login is rejected. Verified evidence bound to exact identifier, clear on value change. auth_account_primary_identifiers permits one primary login/recovery_email/recovery_phone per account using composite ownership and type checks, no nullable unique index. Password in one optional auth_account_credentials row. No password for passwordless-only/service account unless explicitly allowed. Primary login/recovery policy, linked user lifecycle and normalized lookup require service implementation.

## Authorization

- Realm root is an explicit global scope (auth_realm_roots), not NULL. Seed default realm/root transactionally, exactly one global root per realm, enforce no other roots and permitted parent type transitions; reject cycles and cross-realm parents. Global root membership is not an automatic grant. Role catalogs may be scoped or root reusable, but assignment to a team/tenant must reference a role defined in that exact scope or the selected realm root; same-realm FK alone cannot prove that rule. Validate role inheritance as same scope or explicit root reusable parent, reject cycles and concurrent graph changes transactionally. No scope ancestry grants by default.
- auth_scope_memberships, auth_group_memberships and role/permission assignment tables use real FKs, scoped composite keys, non-null scope and expiry; role definition membership is not a grant. Group scope equals member scope. Allow/deny effect is on permission assignment, not role identity. Expired/inactive membership, disabled scope/realm and user/account deny authority. Revocation deletes active junction edge with separately retained audit; explicit durable grant records retain revoked_at. Actor attribution may be nullable only for controlled system/bootstrap actor, never inferred from user input. Global wildcard and explicit super-admin policy cannot bypass mandatory security boundaries.
- Route/method/group/controller requirements compile into existing route graph; no route mapping SQL table by default. Permission name catalog case-sensitive, hierarchical terminal wildcards; validate syntax, explicit deny precedence and resource/policy intersection. Core/simple default may use seeded root without advanced group or ancestry queries; measure mandatory lookup overhead rather than claim zero overhead. Physical optional grouping/migration boundaries must be aligned with feature installation. Do not introduce parallel auth engines.

## Authentication, credential and protocol ownership

- Preserve native Epicrypt/OTP/UID/CacheLayer ownership and existing replay, fresh transaction, CAS, epoch, credential digest and exact identity guarantees. Sessions bind account/device and assurance. Durable challenge table is a candidate for continuation, not a second OTP or replay engine. Password resets/email verification bind identifier ID and issuance epoch, proof must still match original destination. Native factor metadata may contain protected specialist payload; passkey credential record remains optional for approved development driver, mandatory for WebAuthn production. Token family FK uses internal family ID plus account and kind; translate existing external family key explicitly. No family reuse across account/kind. PAT subject remains exact account-bound; raw token never stored.
- OAuth internal client ID and public client_id are distinct. Account authorization/consent and refresh family ownership must match realm/client/account. Client-credentials access token uses protocol subject without account authorization; access status subject/client strings therefore need exact native protocol validation, not a false FK. Current refresh issuance is account authorization only; verify native Epicrypt contracts before enforcing nonnull account. JSON scopes/audiences/abilities are protocol credential payload, not RBAC membership storage. External federation provider/link tables are optional pending AUTH-12 protocol scope approval; issuer/subject hashes require full original value comparison on lookup/collision, verified provider and explicit account linking. No provider secret/token in arbitrary metadata.
- No automatic CASCADE. SQL Server NO ACTION (not RESTRICT syntax) and explicit ordered purge transaction; retain audit historical identifiers intentionally without live FKs. Retired credentials, replay tombstones and token families must remain until security retention allows purge. Application resource refs in grants are polymorphic outside Auth and require explicit application ownership policy, not a fictitious FK. Scope/role/group/account/user deletion first revokes dependencies; historical audit independent. Indexes are initial query-oriented candidates, tune with hosted evidence. All security timestamps UTC Unix seconds; portable signed BIGINT. Preserve configured UUIDv7/ULID string contracts at VARCHAR(64) for now; compact binary/native UUID is not selected (multiple configured UID formats, cross-engine behavior). Keep full opaque/hashes widths appropriate. Stable internal status string now avoids mapping drift, numeric states not required.

## DBLayer 6.4 prerequisites / handoff

Verified released source at tag 6.4: Blueprint supports composite primary, unique, index and foreign(array); ForeignKeyDefinition.references(array). SchemaManager supports toSql, hasTable, hasColumn; ColumnDefinition lacks collation, Blueprint lacks a general CHECK API. SchemaManager does not expose full schema structure introspection. Existing native inspection elsewhere must be checked before adding redundant APIs. Do not implement dialect forks in Foundation.

1. DBL-AUTH-01 P1: native portable named CHECK constraint declaration, compile/inspect across five engines; trusted typed expression or explicit trusted migration expression, safe identifiers, no runtime user input. Enforce positives, allowed state/effect, conditional nullability, time ordering; CREATE coverage mandatory; ALTER support explicit (SQLite rebuild or clearly unsupported). MySQL/MariaDB actual enforced check versions; SQL Server valid boolean syntax, no silent no-op. Test real invalid insert/update.
2. DBL-AUTH-02 P1: portable exact/binary collation semantics for identifiers/permission keys, column and matching FK collation support, deterministic case/trailing-space behavior across MySQL/MariaDB, PostgreSQL, SQLite, SQL Server. No reliance on default case-insensitive collation or SQL Server padded comparison. Clarify canonical normalization/length vs exact opaque bytes; if exact semantics need binary key/hash, retain full original and compare. Expose dialect capability and introspected collation, reject unsupported configuration. Do not blindly reuse PostgreSQL COLLATE "C" on other engines.
3. DBL-AUTH-03 P1: native structured schema introspection/verification for table columns, type/width/nullability/default, PK/unique/index column order, FK columns/actions, CHECK and collation (or use existing equivalent native API if verified). Normalized semantic comparison across engines, distinguish absent vs unreadable vs unsupported; no silently passing readiness on missing metadata. SchemaManager::hasColumn alone inadequate.
4. DBL-AUTH-04 verification first, not confirmed missing: composite FK and index compilation, prefixed referenced tables, deterministic identifier length, exact uniqueness and SQLite FK enforcement; ordered drop/recovery of partially applied nontransactional DDL, SQL Server NO ACTION and cyclic dependencies. Native tests and real five-engine DDL/DML before requesting changes; avoid duplicate engine support.
5. DBL-AUTH-05 verification first: native bounded/recursive traversal or transactional graph serialization, atomic assignment/insert/locking, schema migration checkpoints and rollback; prefer existing native APIs. No requirement to add generic graph engine.

User requested notification of DBLayer changes; separate DBLayer PR/handoff, no changes to DBLayer authorized by this plan. DBLayer prerequisites must be resolved before production DDL migration; reference PostgreSQL SQL is not portable execution code. No raw SQL workaround for absent native features.

## Gate order

- AUTH-DDL-01 complete reference inventory (49 candidate tables: 7 identity, 14 authorization, 14 authentication/operations, 2 PAT, 10 OAuth, 2 federation). Review key types/cardinality, optional feature scope, cross-row invariants, current protocol adapter assumptions and all DDL dependencies. This is not a frozen release schema until reviewed and tested.
- AUTH-DDL-02 confirm DBLayer primitives and request DBLayer changes as needed; finalize schema with cross-engine constraints and optional migration ownership, explicit versions/readiness. Validate compiled DDL through hosted tests, fresh/repeat/partial failure and reverse drop. Do not apply candidate SQL to any existing application database. New production migrations and adapters must land in coherent runnable batches: no half-installed incompatible layout or false readiness. Use test-only isolated schema to qualify ahead of switch.
- AUTH-DDL-03 integrate native migrations + model/store/test changes in dependency order, then proceed with AUTH-01c and remaining AUTH batches. Reconcile existing broken AUTH-01b CI; no bypass. Final exact-head mandatory suite before extended qualification. Historical schema unsupported, explicit safe export/import or fresh setup only, never automatic destructive reset.

## Outstanding design/qualification

The 49-table layout includes optional features; table count not an acceptance goal. Review simplification, cost of user→account link, scope roots and primary identifier selectors before final freeze. Scope type/role provenance/realm root, human link, user state fanout, membership activity, graph cycles, exact identifier semantics and credential proof checks require atomic service rules in addition to DDL. Native provider-specific OAuth/OTP contracts and real DDL validation remain pending. Existing production schema stays unchanged. No release/merge.

## DBLayer 6.41.1 intake (2026-12-14)

Released [6.41.1](https://github.com/infocyph/DBLayer/releases/tag/6.41.1) confirmed. DBL-AUTH-01–03 native APIs now available. Retain historical 6.4 handoff above as original evidence, not live blockers. Native API contract verified from [schema guide](https://github.com/infocyph/DBLayer/blob/6.41.1/docs/schema-migrations.rst), [upgrade guide](https://github.com/infocyph/DBLayer/blob/6.41.1/docs/upgrade-schema-integrity.rst), [CheckPredicate](https://github.com/infocyph/DBLayer/blob/6.41.1/src/Schema/CheckPredicate.php), [SchemaManager](https://github.com/infocyph/DBLayer/blob/6.41.1/src/Schema/SchemaManager.php):

- Blueprint::check(name, CheckPredicate) supports compare, compareColumns, in, isNull, allOf, anyOf, negate, byteLengthEquals. Use typed predicates and short deterministic names. SQLite fresh CREATE supports checks; no hidden rebuild or reliance on newer ALTER for current layout.
- ColumnDefinition::collation(name) is native vendor collation selection, NOT portable byte equality. Canonical bounded text keys require defined encoding, allowed grammar and no padding ambiguity. For genuinely opaque keys, bounded binary + non-null byte length discriminator + CHECK + composite uniqueness, or cryptographic digest plus exact original verification. Do not translate the PG reference COLLATE C to binary-named collation blindly. Verify SQL Server padding and index widths, MySQL/MariaDB collation availability, SQLite declared versus enforced length.
- SchemaManager::inspectColumns/inspectPrimaryKeyColumns/inspectIndexColumns/inspectForeignKeyColumns/inspectChecks/inspectSessionIntegrity, compareColumns/comparePrimaryKeyColumns/compareIndexColumns/compareForeignKeyColumns/compareCheck are native writer-catalog APIs, not universal structural equivalence. Compose explicit expected attributes, compare actual native CHECK text/flags with per-engine evidence; absence/unknown fails required readiness, never invent portable expression equivalence. No request-path inspection.
- Released native session integrity, prefix-aware names, guarded constraint operations, interrupted migration markers and recovery materially cover DBL-AUTH-04; verify behavior against Foundation fixtures. Explicit SQLite locking rejection requires writer reservations, implemented in AUTH-DDL-02a pending CI. Native immediate PDO mode requires PHP 8.5+; retain 8.4 supported transaction path. DBL-AUTH-05 graph correctness remains Foundation-owned; verify atomics rather than new DBLayer feature request.
- Minimum DBLayer ^6.41.1 in active module metadata, Composer and hosted consumer fixtures. Full reference-to-native migration implementation and five-engine acceptance still pending; the reference SQL must not be executed in production. No live layout switch or automatic data reset.

## AUTH-DDL-03a — Native identity migration (2026-12-14)

Implemented the first seven target tables in `src/Database/AuthSchema/AuthIdentitySchema.php`: users, realms, accounts, user_accounts, account_identifiers, account_primary_identifiers, account_credentials. Native DBLayer migration, staged for isolated qualification only (not registered in the live installer while existing account persistence still uses the earlier schema). Native named CHECK predicates, composite PK/FK, NO ACTION deletion, deterministic prefix-aware CHECK names, explicit dialect collation for canonical textual IDs/statuses and exact binary normalized identifiers. The normalized identifier key now uses bounded binary(1020) plus non-null length discriminator and byte-length CHECK, rather than relying on text collation for arbitrary normalized Unicode bytes. The reference SQL is adjusted accordingly. Native collation mapping for canonical textual keys: MySQL/MariaDB utf8mb4_bin, PostgreSQL C, SQLite BINARY, SQL Server Latin1_General_100_BIN2. These are not byte-exact trailing-space guarantees; application canonical grammar/length validation remains mandatory. No raw SQL DDL or alternate compiler. Candidate prefix-isolated five-engine integration covers fresh/repeat install, PK/FK/CHECK inspection, positive writes, invalid epoch, cross-realm link, binary case distinctions and duplicate/length rejection, recovery purpose/type restriction, NO ACTION, reverse reset. Hosted CI pending. Do not activate until target auth models/stores and installer readiness/migration ownership are coherent. Remaining 42 reference tables, full schema drift checks, feature separation and application cross-row rules remain open.

## AUTH-DDL-03b — Native scopes and memberships

Native staged authorization migration adds scopes, realm roots and scope memberships; common collation/check naming remains in AuthTables. Composite FKs bind parents, roots and memberships to the same realm; checks reject invalid type/status, self-parenting and expired-at-creation membership. Root type uniqueness, allowed parent transitions, multi-level cycle prevention and membership activation remain transactional service invariants. Five-engine staged fixture expanded; no live installer change. 10/49 target tables declared, hosted acceptance pending.

## AUTH-DDL-03c1 — Native group membership

Added groups and group memberships to staged authorization migration. Group membership references the exact scope membership and group scope; duplicate scoped names and invalid expiry rejected. Effective activity and expiry intersection remain service-owned. Candidate 12/49 tables declared; hosted acceptance pending.

## AUTH-DDL-03c2 — Catalogs

Native staged role and permission catalogs with same-realm role ownership and unique canonical names. Separate migration isolates catalog/assignment ownership from scope topology. Five-engine candidate tests cover valid and invalid rows. 14/49 declared.

## AUTH-DDL-03c3a — Direct assignments

Native account-role, account-permission and role-permission assignments; membership and realm boundaries, allow/deny values and expiration checked by DDL. Effective denial precedence, authority and role provenance remain service invariants. 17/49 declared.

## AUTH-DDL-03c3b — Group assignments

Native group-role and group-permission links enforce scope/realm relationships, effect and expiry. Group activity, membership and assignment authority remain service-owned. 19/49 declared.

## AUTH-DDL-03c4 — Inheritance and resource grants

Native role inheritance and resource grant tables complete the 14 authorization declarations. Same-realm edges, self-edge prohibition, scope membership, effect, paired resource selector and expiry checks. Longer cycles, scope provenance and grant authority remain service-owned; no effective-authorization behavior or live activation claimed. 21/49 declared.

## AUTH-DDL-03d1 — Devices, sessions and assurance challenges

Native staged session migration adds device ownership, session/account/device composite binding, challenge/account/session binding, positive security epochs, expiry checks and lookup indexes. Proof consumption, current epoch validation, assurance transition and time bounds remain atomic application service contracts; the DDL does not authorize partial sessions. Five-engine fixture adds cross-owner, expiry, epoch and deletion rejection. 24/49 declared; hosted acceptance pending.

## AUTH-DDL-03d1r — Scope self-reference portability

Hosted run 49213750195: SQLite fixture passed, MySQL/MariaDB/PostgreSQL/SQL Server rejected self-referencing scope FK before the deferred unique index existed. DBLayer 6.41.1 SchemaGrammar::compileCreate emits primary constraints inline, secondary unique indexes afterward. Scope primary key is now (id, realm_id), with separate unique id, preserving identity and all existing references. No raw DDL or dialect fork; fixture asserts PK and duplicate id rejection. Corrected AuthTables session method order. Exact-head acceptance pending.

## AUTH-DDL-03d2 — Recovery and verification state

Two native staged tables bind recovery and verification records to identifier ownership, positive epoch and expiry. Actual identifier type, current verified destination, proof, epoch and single-use consumption are service-level invariants; no delivery or issuance activated. Five-engine fixture covers wrong owner and invalid expiry/epoch. 26/49 declared.

## AUTH-DDL-03d3 — Token families and rotation records

Native token families, remember tokens and refresh tokens bind account, family kind and device ownership. Unique selectors and digests, positive epochs and expiry checks are enforced by DDL. Atomic consumption/rotation, replay handling and current epoch checks remain service-owned. Five-engine fixture covers cross-kind and expiry rejection and duplicate digest. 29/49 declared.

## AUTH-DDL-03d4 — MFA and passkey persistence

Native staged factor and passkey tables retain 128-character MFA identities, nonnegative revisions and counters, removed/enabled exclusivity, account ownership and unique credential digest. Exact credential verification and atomic revision/counter transitions remain service-owned. Five-engine fixture exercises width, invalid state/counters and duplicate digest. 31/49 declared.

## AUTH-DDL-03d5 — Impersonation, lockouts and audit persistence

Native staged operational security tables enforce impersonation session and scope ownership, distinct actor/target, positive epochs, expiry, and nonnegative lockout budgets. Audit events intentionally preserve historical detached identifiers rather than FK-cascading or blocking account deletion. Impersonation authority, proof consumption, budget transitions and audit redaction/retention remain service-owned. Five-engine fixture verifies wrong membership, self-target, invalid epoch, negative budget and detached audit identity. Mandatory core 35/35 declarations; overall 35/49, hosted acceptance pending.

## AUTH-DDL-03e1 — Optional personal access token persistence

Native staged PAT subject/token migration, separate from mandatory core and existing live PAT migration. Unique subject/account, composite subject ownership, positive epoch and nonnegative revision; indexes and reverse rollback. Current account epoch, subject digest verification, atomic revision claim and ability intersection remain service-owned. Five-engine fixture covers mismatched owner and invalid epoch/revision. 37/49 declared.

## AUTH-DDL-03e2 — Optional OAuth registration and grants

Native staged OAuth client, redirect URI, client scope, authorization and consent tables. Internal client identities remain distinct from protocol client IDs; authorization and consent bind client/account to a single realm, positive epoch/expiry checks and unique registration/consent keys. Exact redirect and fingerprint comparison, client authentication, consent authority and scope/audience intersection remain service-owned. Five-engine fixture exercises uniqueness, cross-realm and invalid epoch. 42/49 declared.

## AUTH-DDL-03e3 — Optional OAuth code, token and replay state

Native staged authorization-code, refresh-family, refresh-token, access-status and replay tables complete the ten OAuth declarations. Composite grant/client/account/family and device ownership, unique token digest and replay namespace/token pair, positive token lifetime and nonnegative family revision. Atomic consumption/rotation, replay and binding checks, exact issuer/token identity, DPoP and current epoch/authorization checks remain service-owned. Five-engine fixture covers invalid owner, expiry, revision, orphan reference and duplicate token/replay. 47/49 declared; optional federation remains AUTH-12 approval-gated.

## AUTH-DDL-04a — Single-source structural declarations

Hosted run 49215379531 at b45bdfa observed all 25 executed jobs successful and five configured skips. Introduce the internal AuthTargetMigration contract because the eleven independent migration owners must expose the same native Blueprint closures for DDL and readiness without duplicating definitions or parsing SQL. Identity and authorization migrations (21 tables) converted, order and checks preserved. No production binding. Exact-head verification pending.

## AUTH-DDL-04b — Core security declaration reuse

All fourteen remaining mandatory core security declarations now expose their original native Blueprint closures via AuthTargetMigration. Device/session/challenge, recovery, token family, factor and operational migrations preserve table sequence and lease checkpoints. No constraint or live binding change. 35/47 declarations reusable for structural readiness. Hosted verification pending.

## AUTH-DDL-04c — Optional protocol declaration reuse

The optional PAT and OAuth migrations now expose the same native declaration contract; all 47 approved tables have a single DDL/readiness source. Existing optional installers and production bindings remain unchanged. Hosted verification pending.

## AUTH-DDL-04d — Staged target migration selection

AuthTargetSchema owns the staged native migration ordering and feature selection, exposing fresh Blueprints from the same callbacks used by DDL. Duplicate table definitions fail closed. Core/PAT/OAuth/all selections are 35/37/45/47 tables, tested against explicit ordered table groups on five engines. No production installer binding, no destructive action; existing live feature selection unchanged. Hosted verification pending.

## AUTH-DDL-04e — Column/primary key and session integrity checks

Staged target catalog now checks table presence, exact column order/membership, declared nullability and primary keys through DBLayer native catalog APIs. Writer session controls checked per engine, unknown required flags fail; SQL Server relies on table constraint state in the next batch. Missing and extra-column drift tests extend five-engine fixture. This is not full structural readiness: native types, widths, collations, defaults, unique/index/FK and exact CHECK expressions still require verification. No production binding or request-path inspection. Hosted verification pending.

## AUTH-DDL-04f — Foreign-key integrity verification

Staged target catalog now compares the exact ordered local and referenced column pairs, physical target and native namespace, update/delete actions and available enabled/validated states. MySQL/MariaDB default RESTRICT and NO ACTION are equivalent immediate actions; no other action equivalence assumed. Extra or ambiguous relationships fail closed. Native catalog grouped once per table; no SQL parsing, no runtime metadata lookups. Five-engine fixture compares all 47 declared tables. Index and CHECK expression completeness still pending, so no production readiness claim.

## AUTH-DDL-05a — Actual staged feature activation and retention

Five-engine fixture now installs core alone, verifies all twelve optional tables absent, inserts retained core data, adds PAT alone, verifies OAuth remains absent, then adds OAuth and verifies repeated install is a no-op. A narrower subsequent selection performs no destructive schema action; core data remains. Explicit full-catalog reset remains the only destructive fixture operation. No live installer transition or authorization to migrate existing data. OAuth-only actual install, interrupted-DDL recovery and legacy incompatibility rejection remain open.

## AUTH-DDL-04e-r — Column inspection complexity remediation

Run 49217135071 analysis reported cognitive complexity 19 for columnAndPrimaryKeyDifferences and 31 for foreignKeyDifferences. Separate per-table column comparison from catalog traversal; preserve diagnostics, no threshold changes. Foreign-key remediation follows separately; hosted acceptance pending.

## AUTH-DDL-04f-r — Foreign-key inspection complexity remediation

Split traversal, per-table matching and enforcement predicates without relaxing target, ownership, action or state requirements. Native metadata grouped once per table. PHPStan complexity findings from 49217135071 addressed in source; exact-head acceptance pending.

## AUTH-DDL-04g — Native index verification

All explicitly declared secondary keys checked against native ordered key members, uniqueness, full-width/nonpartial/nonincluded shape and available usable state. Extra indexes tolerated (engines may create FK indexes); primary key comparison remains separate. No claim of index collation/operator-class equivalence. Five-engine clean-layout assertion. Hosted acceptance pending.

## AUTH-DDL-04h1 — Native storage metadata

Verify explicit column collations, native character widths where the engine implements them, and reject generated or identity columns in the ordinary target layout. SQLite text width is application-owned; binary byte-length and native type/default semantics need separate checks. Catalog unknowns on requested attributes are differences. Five-engine clean-layout assertion; hosted acceptance pending.

## AUTH-DDL-04i1 — Named CHECK inventory and state

DBLayer catalog reads verify each explicitly declared named CHECK exists exactly once and has applicable native enabled/validated state. MariaDB/SQLite depend additionally on writer flags; engine/compiler-generated checks may be unnamed or have engine-owned names, so presence alone is not expression equivalence. Full predicate semantics, implicit byte-length checks and safe engine-specific expression comparison remain open, explicitly not production readiness. Five-engine clean-layout assertion; hosted acceptance pending.

## AUTH-DDL-04g-r — Constraint inspection ownership and analyzer remediation

Run 49218157340 reported class complexity 82/80, index method 13/12 and four Psalm closed-shape mismatches. Separate relational constraint inspection from migration selection and column storage; one cohesive internal owner for FK/index/CHECK metadata, full native row shapes, extracted index declaration enumeration. No detector or contract weakening. Five-engine fixture calls the new owner; hosted acceptance pending.

## AUTH-DDL-04h2 — Native type and binary storage comparison

Use DBLayer SchemaColumnCompiler for target type expectations and explicitly adapt observed catalog spellings (PostgreSQL character types, SQL Server base type with width, MariaDB JSON alias/integer display widths, MySQL int). SQL Server bounded binary and MAX text/JSON widths included. PostgreSQL/SQLite bounded binary requires explicit CHECK expression qualification; SQLite text width remains application-owned. No general SQL parser. Hosted five-engine comparison pending.

## AUTH-DDL-04h3 — Scalar default comparison

Compare ordinary target defaults using explicit allowed native scalar spellings, including absent defaults, boolean/integer literals and quoted string defaults. No execution, generic SQL normalization or expression equivalence claim. Unsupported default expressions fail closed. Five-engine fixture asserts clean defaults; hosted acceptance pending.

## AUTH-DDL-04i2a — Exact SQLite CHECK expressions

DBLayer SQLite catalog preserves expression bytes inside CHECK parentheses. Compare exact native CheckPredicate compiler text plus the one bounded-binary compiler constraint, including unexpected and missing expressions. Network catalogs rewrite predicates, so return explicit unsupported diagnostics until a trusted native equivalence contract is available; no arbitrary SQL rewriting, no false readiness. Binary implicit compiler check expectation is coupled to DBLayer 6.41.1 and covered by staged fixture. Hosted acceptance pending.

## AUTH-DDL-04j — Consolidated staged readiness diagnostics

Read-only report combines all available native checks and separates observed drift from unresolved semantic certification. Explicit fail-closed ready=false until index collation/operator semantics and network CHECK predicate equivalence are qualified. Existing live installer unchanged; no metadata checks in request paths. Five-engine fixture now exercises the combined report instead of individually repeating its component checks. Hosted acceptance pending.

## AUTH-DDL-05b1 — Staged migration ownership diagnostics

Read-only native MigrationRepository inspection reports interrupted entries before ordinary applied-state reads, unknown ledger IDs, unowned target tables and missing owned tables. Pending selected migrations reported separately; all approved optional migration IDs remain recognized after narrower feature selection. This preflight is a snapshot, not a lock or permission to mutate; no automatic repair or live installer binding. Hosted verification pending.

## AUTH-DDL-05b2 — Migration ownership negative qualification

Five-engine fixture verifies fresh read-only inspection creates no ledger, unowned legacy-shaped account data remains intact, native interrupted-apply markers block inspection without mutation, unknown IDs reject, and completed core/optional selections retain recognized ownership. Fixture creates and clears synthetic markers through the native repository only; this is not an actual crash/recovery exercise or a production repair API. Hosted acceptance pending.

## AUTH-DDL-05a2 — OAuth-only and missing owned table qualification

After explicit staged full reset, the five-engine fixture installs core plus OAuth without PAT, verifies ten migrations and repeat no-op, checks optional ownership and PAT absence, then removes an isolated audit table to verify missing-owned detection and that ordinary run does not silently recreate an applied table. Explicit fixture reset only. Hosted acceptance pending.

## AUTH-DDL-05c1 — Ownership-first staged readiness

Readiness now combines migration ledger ownership and native structural diagnostics. Pending or interrupted/unowned/missing-owned state is returned before structural inspection; clean ownership is necessary but not sufficient. Existing semantic blockers remain fail-closed; no automatic application, repair or production installer binding. Snapshot assumes operator-controlled deployment, not concurrent DDL safety. Five-engine fresh and installed report assertions. Hosted acceptance pending.

## AUTH-DDL-04i2a-q — Negative structural drift qualification

Five-engine added-column drift must surface in the ownership-first readiness report. SQLite fixture replaces an isolated leaf audit table with the same native definition plus an extra CHECK; ownership remains clean while exact expression inventory detects tampering. This tests the distinction between ledger ownership and structural equivalence without production mutation. Hosted acceptance pending.

## AUTH-DDL-04h3-r — Scalar default analyzer remediation

Run 49220357365 analysis reported defaultForms complexity 19/12 and undocumented LogicException. Separate scalar literal formatting into bounded integer/string helpers, preserve exact accepted forms and fail-closed exception, declare throws. Remove incidental extra blank line in constraint inspector. No suppression or relaxed defaults. Hosted acceptance pending.

## AUTH-DDL-04h2-r — SQL Server catalog alias and QA style

Run 49220357365 job 151420531095: 1474 tests passed, one SQL Server target fixture failed only for normalized_length nativeType; SQLite/MySQL/MariaDB/PostgreSQL passed. SQL Server compiler INTEGER is catalog int; normalize only that alias, preserve all other expectations. Apply exact Rector new-call syntax and Pint closure/literal formatting remediation (prior batch removed extra blank line). Hosted acceptance pending.

## AUTH-DDL-05b3 — Actual partial DDL failure and recovery qualification

Five-engine isolated fixture now executes a fault-injected migration using the actual first identity table definition and then throws after a checkpoint. Transactional engines must roll back the table and ledger; nontransactional engines must retain the native marker and table, reject rerun and unauthorized recovery, and allow explicit operator cleanup followed by absence-proof recovery. No process-kill or concurrent external writer claim; test fixture only. Hosted acceptance pending.

## AUTH-DDL-05c2 — Migration dependency ordering

Ownership inspection rejects applied migration IDs with missing predecessors. Core order is required; PAT and OAuth are independently ordered extensions, so OAuth-only does not require PAT. Native migration catalog order supplies the prerequisite sequence. Five-engine synthetic out-of-order OAuth token ledger regression; no production write or repair. Hosted acceptance pending.

## AUTH-DDL-04k-handoff — Native semantic dependency handoff

DBLayer main pinned and native CHECK/index catalog gaps reviewed. Separate branch creation denied HTTP 403; no DBLayer mutation or PR. Detailed native implementation/qualification tracker retained at [dblayer-schema-semantic-handoff.md](dblayer-schema-semantic-handoff.md). Both semantic blockers remain open; no Foundation fallback parser or live installer activation.

## AUTH-DDL-05b3-r — Fault-injected migration fixture analyzer remediation

All six QA lanes passed on 49221721146; Psalm rejected missing interface override attributes and exception contracts. Corrected the fixture declarations without changing fault injection, recovery or assertions. Hosted exact-head acceptance pending.

## AUTH-DDL-05c3 — Migration batch chronology

Read-only ownership inspection now rejects a dependent migration recorded in an earlier batch than a prerequisite, even if both rows and all tables are present. Same-batch ordered migrations and independent PAT/OAuth branches remain accepted. Five-engine fixture corrupts and restores only the isolated ledger; no live mutation or repair. Hosted acceptance pending.

## AUTH-DDL-04g2 — Unexpected unique index drift

Native index membership inspection now rejects an undeclared non-primary unique index even when all declared indexes exist. Additional nonunique indexes remain permitted for backend support and operational tuning. The five-engine isolated leaf-table fixture adds an unexpected unique timestamp constraint and requires an ownership-clean but structurally invalid report. Native index semantic equivalence remains independently blocked; this is not collation/operator-class certification. Hosted acceptance pending.

## AUTH-DDL-05c3-r — Correct fixture exception references

Run 49224495655 PHPStan, Psalm and PHPProbe reject two unqualified LogicException references in the batch chronology fixture. Correct both to the global PHP exception; no assertion, detector or production change. Hosted acceptance pending.

## AUTH-DDL-03a2 — Identity deletion state consistency

Human user and account lifecycle rows require a deletion timestamp exactly when their status is deleted; deletion cannot predate creation. Add native portable CHECKs, keep the reference DDL synchronized and qualify both inconsistent and consistent states on five engines. Staged schema only; no historical data or live installer mutation. Hosted exact-head acceptance pending.

## AUTH-DDL-03d1a — Session chronology and challenge consumption

Native staged sessions reject activity and revocation before creation; challenge consumption must occur within the issuance/expiry interval or remain NULL. Revocation after expiry remains permitted. Reference SQL and five-engine negative fixtures synchronized. Proof, current epoch and concurrent consumption remain service-owned. No live installer change. Hosted exact-head acceptance pending.

## AUTH-DDL-03d2a — Recovery consumption chronology

Password reset and email verification rows reject consumption before request or at/after expiry; NULL remains unconsumed. Native CHECKs, reference SQL and five-engine negative fixtures synchronized. Proof, destination type, current epoch and atomic consumption remain service-owned. No live installer change. Hosted exact-head acceptance pending.

## AUTH-DDL-03d3a — Token lifecycle chronology

Reject pre-issuance token rotation/revocation and pre-creation family revocation; revocation after expiry remains permitted for retention and replay reconciliation. Native CHECKs, reference SQL and five-engine negative fixtures synchronized. Current epoch and atomic rotation/replay remain service-owned. No live installer change. Hosted exact-head acceptance pending.

## AUTH-DDL-03d4-lifecycle — Passkey lifecycle integrity

Passkey credential rows reject last-use or revocation timestamps preceding creation; NULL remains allowed. Five-engine negative fixture and reference DDL synchronized. No change to specialist WebAuthn verification, sign-counter CAS, or live storage. Hosted exact-head acceptance pending.

## AUTH-DDL-03d5-lifecycle — Impersonation lifecycle integrity

Staged impersonation records reject consumption before issuance or at/after expiry and revocation before issuance. Five-engine regression and reference SQL synchronized. Revocation after expiry remains allowed; actor authorization, proof, current epochs and one-time consumption still require service-level enforcement. Hosted exact-head acceptance pending.

## AUTH-DDL-03e-pat-lifecycle — Personal access token lifecycle integrity

Staged PAT records reject expiry at or before creation and pre-issuance revocation or last-use. Nonexpiring tokens remain permitted by the nullable expiry design, subject to application policy. Reference SQL and five-engine negative fixtures synchronized; no change to current token validation or live schema. Hosted exact-head acceptance pending.

## AUTH-DDL-03f-grant-lifecycle — OAuth grant and consent lifecycle integrity

Reject revocation before OAuth grant creation or consent grant time, and client disablement before registration. Preserve nullable lifecycle markers and post-expiry revocation. Five-engine negative fixture and reference SQL synchronized; no change to native protocol behavior or authorization policy. Hosted exact-head acceptance pending.

## AUTH-DDL-03g-token-lifecycle — OAuth code and refresh token lifecycle integrity

Reject OAuth code consumption at or after expiry and refresh rotation/revocation before issuance. Code state has no issuance column; a lower bound is not invented and authorization validity/atomic consumption remain service-owned. Revocation after expiry remains allowed. Reference DDL and five-engine fixture synchronized; no live installer or protocol change. Hosted exact-head acceptance pending.
