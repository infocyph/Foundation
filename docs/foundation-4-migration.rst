Foundation 4.0: setup and runtime contracts
===========================================


This guide describes Foundation 4.0 setup and production runtime contracts. Foundation 4.0 is a deliberate
breaking major release; prior-version API signatures, legacy configuration,
schema conversions and downgrade support are outside its release acceptance.

Read :doc:`architecture </architecture/application-lifecycle>`, :doc:`modules </modules>`,
:doc:`configuration </reference/configuration>`, the
:doc:`current 4.0 public/provider/configuration contract </reference/application-api>`,
and :doc:`4.0-native state integrity and recovery </foundation-4-retained-data-rehearsal>`
before production deployment.

The demand-driven candidate also changes framework adapter constructors: HTTP
principal resolvers and database-backed auth stores receive the host's PSR
container. They resolve native collaborators only when credentials or a store
operation requires them. Custom direct construction must pass that container;
no legacy constructor overload is retained. Keep execution-scoped services in
their active scope. Unused integrations remain cold through scope cleanup.

Passwordless login links now require atomic single-use redemption through
``AuthServices::passwordless()``. Direct ``PasswordlessManager`` construction adds
the auth TTL store, matching ``auth.passwordless_ttl`` and authoritative account provider constructor arguments.
Use shared persistent atomic auth state across PHP/FPM requests or workers;
process-local state cannot carry a link across processes. Previously issued
stateless links have no redemption marker and must be reissued. See the
:doc:`authentication contract </security/authentication>` for expiry, replay and cache-loss
behavior. Low-level token adapters still verify cryptography; they do not grant
login redemption independently of the manager.

The embedded/development web graph now exposes Webrick's native
``Infocyph\\Webrick\\Router\\Kernel\\RouterKernel`` directly through
``Application::http()`` and the ``foundation.http`` service alias. Replace
explicit references to the removed Foundation ``HttpKernel`` class with that
native kernel. ``Application::handle()`` and the non-web runtime guard remain
unchanged. Compiled production HTTP execution still uses Webrick's compiled
kernel; regenerate any compiled graph rather than carrying forward old service
IDs.

The Epicrypt password driver now binds both ``PasswordHasherInterface`` and
``PasswordVerifierInterface`` to one shared adapter backed by the native
Epicrypt ``PasswordHasher``. Consumers constructing the former internal
``EpicryptPasswordVerifier`` directly should use ``EpicryptPasswordHasher``
with the same native constructor argument, or inject the verifier interface.
Password hashes, verification and rehash signals are unchanged.

The native PHP password driver uses the same shared-adapter contract. Replace
explicit ``NativePasswordVerifier`` construction with ``NativePasswordHasher``
or inject the verifier interface. Custom password implementations must bind
both hashing and verification contracts when changing the password algorithm
or rehash policy; rebinding only the hasher no longer changes native verification.

The permission authorizer now accepts ``PermissionStoreInterface`` and
``RoleStoreInterface`` directly instead of the removed ``PermissionResolver``
and ``RolePermissionResolver`` wrappers. For direct permission lookup use
``permissionsForAccount()`` on the permission store; for role permissions use
``rolesForAccount()`` followed by ``permissionsForRoles()`` with role IDs.
Authorization ordering, guest policy and grants are unchanged.

Application repositories now extend native DBLayer ``ConnectionRepository``.
The default ``Connection`` is execution-scoped and injected by Foundation.
For named connections use a custom constructor accepting ``DBLayerFactory``
and call the native parent constructor with ``$database->connection($name)``.
The former ``DatabaseRepository`` and its ``connectionName()`` hook are removed;
create repositories within their active execution scope, not singleton services.

Mail composition now uses native TalkingBytes ``EmailMessage`` directly.
Replace ``Mailer::sendEmail($message, $profile)`` with
``Mailer::send($message, $profile)``. Replace ``MailMessage`` subclasses with
ordinary message builders returning a native ``EmailMessage``; generated mail
classes expose ``message()``. A notification's ``mail`` channel accepts either
an ``EmailMessage`` or ``['message' => $message, 'profile' => $profile]`` for
explicit profile selection. Recipient routing and configured default From
remain application policies.

Job middleware now implements native Omnibus ``HandlerMiddleware`` and uses
``HandlerContext`` and ``Envelope`` directly. Replace the former Foundation
``JobMiddleware`` / ``JobContext`` contracts and move configured middleware
from ``messaging.job_middleware`` to ``messaging.handler_middleware``. To
retain job-only policy, check the Foundation ``Job`` marker within the
native middleware and always forward non-job messages with the original
message, envelope and context. Non-empty legacy configuration is rejected
rather than silently bypassing policy. Rebuild generated runtime artifacts.

Validation defaults and schema/request overrides now use ReqShield's native
``ValidatorProfile``. Unknown profile options and invalid limits raise native
``InvalidValidatorProfileException`` rather than being ignored or translated
into a Foundation configuration exception. Remove unknown legacy keys and use
the native documented profile options. Named schemas and lazy database rule
resolution remain unchanged.

Filesystem consumers now inject native Pathwise ``StorageContext`` instead of
``StorageRegistry``. Use ``filesystem()`` instead of ``disk()``,
``filesystemNames()`` instead of ``disks()``, and ``defaultFilesystem()``
instead of ``defaultDisk()``. The native ``path()``, ``localPath()``,
``configuration()`` and ``resolve()`` contracts are unchanged; the former
``context()`` accessor is no longer needed. Application-relative roots,
custom driver factories and named storage isolation remain Foundation
composition responsibilities. Rebuild generated runtime artifacts.

Published DBLayer 6.4 and Omnibus 4.1 provide the native deferred cache,
transport and failure-store contracts. Their Composer floors, feature catalogs,
worker diagnostics and package tables are aligned. Foundation requires these
versions when the corresponding optional feature is selected.

Runtime selection also limits integration registration. Webrick routing, HTTP
counter adapters, browser-session/CSRF middleware, filesystem HTTP handlers and
OAuth HTTP controllers belong to the web graph. CLI, worker and scheduler
graphs retain their native cache, storage, auth and OAuth application services
without registering or loading those HTTP adapters. Each operation initializes
only the backends it actually uses.

Authentication and integration boundary corrections
---------------------------------------------------

Development authentication counters now follow the native CacheLayer
fixed window: TTL is set on initialization, not extended on subsequent
increments. Counter increments and configured TTLs must be positive;
local auth TTL state expires at the exact deadline and rejects non-positive
TTL. Local recovery generation is bounded to 100 codes and no longer
retains plaintext codes; the existing native production OTP format and
persisted identities are unchanged.

Explicit Webrick middleware entry options override preset defaults;
audit previously shadowed options (including enabled flags) before
rebuilding compiled artifacts. The new standalone ``security_policy``
driver is optional and does not enable CORS.

Native Omnibus middleware/listener/codec lists must be ordered PHP lists
rather than associative maps. Worker numeric configuration rejects
overflow and nonfinite values. Chunk upload aliases must agree for
both numeric and string metadata unless the application explicitly
supplies the authoritative argument. Production direct TalkingBytes
HTTP config and webhook receiver selection now enforce TLS and replay
policy; duplicate normalized gRPC handler identities are rejected.

Additional 4.x remediation contracts
------------------------------------

This release requires a current-layout auth schema. The base schema
defines 128-character MFA identities, revisions and hashed passkey
identity columns directly. Historical MFA and passkey upgrade migrations
are not supported. Prepare a fresh schema or explicitly migrate data
outside Foundation; never replace a live database without a verified
backup and an application-owned data-transfer plan. Application refresh and
remember-token issuance also requires the new ``auth_token_families`` table.
Existing application token families must be invalidated or explicitly transferred
with their ownership and revocation state before activation. Application
refresh-token digests now use SHA3-256 in both issuers and verification;
previous SHA-256 refresh-token records must be invalidated and reissued. Retain the family
records; do not prune them independently of the token lifecycle. MFA factors
also require the ``removed`` column. Removal retires the identity permanently
and erases its secret metadata; re-enrollment uses a new factor identity.

Production OTP secret locators must not contain the built-in
development key values, even if explicitly configured. Review JWT
lifetime/leeway and OTP key-validity settings for integer-range
validity. Malformed persisted recovery-code digest lists now report
an error rather than appearing exhausted. Preserve the original
state and use the authorized recovery-code replacement workflow
after investigation.

Mixed legacy capability lists/maps use the graph's last-occurrence
precedence in readiness as well as composition. Prefer explicit
boolean maps with unique names. Production configured webhook
replay stores must have the required shared atomic scope and must
be fail-closed. An explicitly supplied application replay-store
implementation remains the application's responsibility.

Browser session rotation and invalidation now report failed
CacheLayer deletion rather than returning success while the old
record remains. Do not report logout or rotation success after
that failure. Nonpositive session prune budgets are no-ops, and
database pruning rechecks expiration at deletion.

Native subprocess execution
---------------------------

Runwire 4.1.1 owns subprocess execution, pipe I/O, heartbeat, cancellation,
idle deadlines and process-tree cleanup. Foundation's ``ProcessRunner``
retains trusted CLI policy and returns Runwire's native ``ProcessResult``.
The Foundation ``ProcessResult`` and ``ProcessTerminationReason`` types
are removed; use Runwire's result and ``Enum\\TerminationReason``.
Use ``timedOut()`` rather than the old property and ``durationSeconds``
rather than nanoseconds. Native exit codes may be null; for application CLI
status use ``ProcessRunner::exitCode($result)`` (including truncated output
from an exited child). ``historyMetadata($result)`` retains Foundation's
persisted reason names, signal field and nanosecond duration. Supply an executable argument list rather than an implicit shell
string. The trusted CLI boundary snapshots the parent environment and
explicit overlays; executable basename lookup uses absolute PATH directories
only. Runwire validates the executable, working directory and resource
ceilings. Use streaming for unlimited output; captured output must have a
finite limit. Runwire may throw on I/O failure. Foundation automatically acquires parent
signal ownership only when both handlers are unclaimed; an existing host
owner retains responsibility for cancellation. Explicit signal handling
still fails closed if a custom handler already owns the signal. Direct inherited
terminal streams cannot provide an observable idle timeout. On Windows,
use a supported executable (not an implicit batch-file shell) and native
platform stream constraints.

Typed command and authentication state boundaries
-------------------------------------------------


Command output uses ``CommandIO::json(array $value)`` and the matching
``TerminalIO`` signature. Pass an object/map or list as a PHP array; wrap a
standalone scalar or object in a result field. Nested values keep native JSON
encoding behavior. Custom command IO implementations may accept the same array
contract or a wider parameter type.

Authentication TTL stores accept arrays, scalar values and null for ``put()`` and
``get()`` defaults. ``TtlStoreInterface``, ``ArrayTtlStore`` and ``CacheLayerTtlStore``
share that native union. Custom stores must accept this complete domain;
boolean passwordless/MFA markers and integer step-up timestamps are retained.
Direct object/resource inputs are outside this authentication-state contract.
The atomic ``pull(string $key, ?string $default = null): mixed`` contract is
unchanged.

JSON success envelopes and JSON-path expectations accept array, scalar, object
and null values through explicit native unions. ``JsonResource``, resource
collections and other JSON-serializable objects retain their transformations.
Browser-session values retain their mixed boundary and the selected store's
persistence behavior.

Development CLI fixtures read server metadata through
``ProbeInput::fromServer($_SERVER)``. That boundary validates raw values before
calling ``arguments(array|string|null)``, which returns a list of strings or
throws an argument validation exception. It does not change runtime hosting or
Runwire ownership.

Version and package requirements
--------------------------------


Foundation 4 requires 64-bit PHP 8.4+ and Composer 2. The candidate's direct production
dependencies are ArrayKit ``^5.4.0``, CacheLayer ``^4.2``, InterMix ``^11.3``,
Runwire ``^4.1.1``, UID ``^6.0.2``, Webrick ``^6.2``, and PSR Log ``^3.0.2``.

Select only the optional **feature IDs** needed by this application, grouped into the three public modules ``data``, ``security``, and ``execution``. The following packages are installed only for selected features:

.. list-table::
   :header-rows: 1

   * - Public feature
     - Composer package constraint
   * - ``data.database``
     - ``infocyph/dblayer:^6.4``
   * - ``data.filesystem``
     - ``infocyph/pathwise:^4.3``
   * - ``security.crypto``
     - ``infocyph/epicrypt:^3.4``
   * - ``security.validation``
     - ``infocyph/reqshield:^3.4``
   * - ``security.mfa``
     - ``infocyph/otp:^7.1``; OTP-driver MFA also requires explicitly selected ``security.crypto``
   * - ``security.passkey``
     - ``infocyph/otp:^7.1`` and ``web-auth/webauthn-lib:^5.3.18``; selecting passkeys does not activate MFA
   * - ``execution.messaging``
     - ``infocyph/omnibus:^4.1``; durable transport requires ``data.database``
   * - ``execution.communication``
     - ``infocyph/talkingbytes:^2.4``


The :doc:`module catalog </modules>` owns optional feature and extension requirements.
Do not blindly install all optional modules. CacheLayer remains a Foundation
production dependency, not a separately installable module. Runwire 4 is also Core:
its host/context integration is always available, with native capability checks
and normal synchronous execution when no active context is passed.
HTTP/3, QUIC and Workerman hosting are excluded. Use HTTP/1.1 or HTTP/2 and a
supported Runwire host; remove retired protocol options and driver selection.

**Before installing Foundation 4**, confirm all required
published versions are resolvable by Composer/Packagist. In particular,
generate a fresh trusted InterMix/Webrick release with the selected current
package versions rather than reusing previous compiled artifacts. Do not work
around missing package-index versions with transient dev aliases for release QA.

Use :doc:`the module catalog </modules>` and the application Composer lock for selected package and platform requirements. The :doc:`current public API reference </reference/application-api>` describes Foundation's supported entrypoints; the contracts below and owning library manuals explain required migrations from retired majors.

Explicit runtime and provider ownership
---------------------------------------


Choose the explicit entrypoint
appropriate to the process:

.. code-block:: php

   use Infocyph\Foundation\Foundation;

   $web = Foundation::web(['base_path' => __DIR__]);
   $cli = Foundation::cli(['base_path' => __DIR__]);
   $worker = Foundation::worker(['base_path' => __DIR__]);
   $scheduler = Foundation::scheduler(['base_path' => __DIR__]);


Assign providers explicitly by runtime in ``bootstrap/providers.php``:

.. code-block:: php

   return [
       'common' => [],
       'web' => [],
       'cli' => [],
       'worker' => [],
       'scheduler' => [],
   ];


Application providers now contribute native InterMix 11 graph definitions
before ``build()``. Use native InterMix ``factory()`` lifetimes, ``input()``, declarative providers,
and the immutable graph. Do not mutate finalized service definitions. Do not use protected
InterMix repository introspection to make application policy decisions.

Webrick owns web request scopes. Foundation owns CLI, worker and scheduled
execution scopes. Request/job-scoped services must not be resolved from the
root container. Parent worker processes must fork before opening process-bound
resources. Authentication, session and database state must reset between
successive requests/jobs.

Passed Runwire context and native operations
--------------------------------------------


Core integration accepts the host's exact ``RuntimeContext``,
optional ``RequestContext`` and optional ``CoroutineScope`` as execution inputs.
The compiled web host accepts the passed runtime through
``WebReleaseRuntime::runwireApplication()``. Foundation forwards the active native
context to ordinary DBLayer connections and Omnibus bus/consumer/worker services,
including captured Foundation execution scopes attached with
``ExecutionScope::withinBorrowedScope()``.

Use native connection queries and ``MessageBus::dispatch()`` directly. The earlier
Foundation ``DBLayerFactory::withConnection()`` and
``MessagingRuntimeResolver::dispatch()`` entrypoints are removed. CacheLayer owns
context sharing/restoration, while DBLayer and Omnibus own their cancellation
checks. Hosts retain request completion, child-task lifetime, workers and event
loops. Without an active context, native synchronous behavior applies.

Custom authentication-session stores
------------------------------------


Implementations of ``Auth\Contract\Storage\SessionStoreInterface`` must implement
``rotate(AuthSession $current, AuthSession $replacement, int $now, AccountProviderInterface $accounts): bool``.
Atomically replace only the unchanged, unexpired source session against its
eligible authoritative account and matching credential epoch. Return ``false``
after revocation, expiry or a competing update; an insertion failure must preserve
the original session. ``SessionManager`` rejects a failed transition.
Use ``accept($sessionId, $now, $accounts)`` for authenticated session acceptance;
it checks account eligibility and epoch while updating usage. The unused
``SessionManager::touch()`` forwarding method is removed. Low-level store
``touch()`` remains available for its persistence contract, not as an
account-authoritative authentication check. This contract concerns authentication
sessions; browser-session storage has its own contract.

Configuration and modules
-------------------------


Compiled artifact selection belongs to the immutable release generation,
not to mutable per-request configuration. Use current ``resources/config/``
templates as the authoritative available keys.

Keep production ``app.capabilities`` explicit. Installed optional packages
alone must not activate production capabilities. Configuration templates
under ``resources/config/`` are canonical; module publication must preserve
existing application files unless an explicit force replacement is requested.

Inspect public module groups and plan **explicit qualified features**, using schema-v2 machine output where needed:

.. code-block:: bash

   php infbyte module:list
   php infbyte module:show data
   php infbyte module:doctor execution.messaging
   php infbyte module:plan security --feature=mfa
   php infbyte module:plan data.database
   php infbyte module:install data.database --dry-run
   php infbyte module:install data --feature=database
   php infbyte module:enable data.database
   php infbyte module:disable data.database
   php infbyte module:repair data.database
   php infbyte module:config:publish execution.messaging
   php infbyte module:schema:status execution.messaging
   php infbyte config:validate --production
   php infbyte app:ready


The former public 11-entry module names, including ``module:install database`` and ``module:plan auth --feature=otp``, **are removed**, not compatibility aliases. ``module:list``, show, plan and lifecycle JSON use ``schema_version: 2``. A bare group explicitly selects all its features; ``all`` selects all eight optional features. Mixed positional selectors are validated and deduplicated before effects; ``--feature`` filters a single group. Composer package installation never enables a feature; ``module:enable`` is explicit. ``modules.features`` provides the selected feature flags, and required conditional prerequisites must also be selected. Review direct versus transitive package ownership and preserve existing application configuration and durable state before removing packages. ``security.mfa`` with ``auth.drivers.mfa=otp`` requires explicit ``security.crypto``; ``execution.messaging`` with durable transport requires ``data.database``. See :doc:`the canonical v2 CLI catalog and lifecycle examples </modules>`.

Rebuild trusted release artifacts
---------------------------------


When booting a compiled generation, supply
``INFOCYPH_FOUNDATION_RELEASE_MANIFEST_SHA256`` as a process environment value.
The release root is authorized by trusted bootstrap configuration, not by the
environment alone. Existing deployments using a custom
``INFOCYPH_FOUNDATION_RELEASE_ROOT`` must also supply the same local path as
``app.release_root`` in trusted bootstrap configuration for build and all
runtime entrypoints. For example:

.. code-block:: php

   $config = [
       'base_path' => $basePath,
       'app' => ['release_root' => '/srv/application/releases'],
   ];

   $release = FoundationReleaseBootstrap::fromEnvironment($config);

Default-root deployments need no change. A mismatched process root now fails
closed; direct explicit bootstrap constructors continue to accept trusted
local paths. Assignments to ``$_ENV`` or ``$_SERVER`` cannot override release
identity. Configure the digest at the service/process manager boundary before
PHP begins handling requests.

Build a single immutable Foundation 4 generation from normalized configuration and
the declared capability topology. The release must contain a matching
InterMix graph, Webrick 6 format-3 router manifest, non-web compiled
artifacts, worker provider topology and verified release identity.

Production may not fall back to project provider, route, config or source
discovery when an artifact is missing or invalid. Reject corrupt, tampered,
stale or mismatched manifests; never silently accept an unsupported Webrick release manifest.

InterMix 11.3 retains native source-free compiled scoped inputs.
Foundation's generated web, CLI, worker and scheduler release identity, scoped
seed isolation and prevalidated loaders must still pass exact-release QA
before production deployment is certified.

Preserve data and verify
------------------------


Using current Foundation 4 schemas and selected native owners, verify state
integrity and recovery for auth/session/token records, OTP/passkeys, durable
queues, outbox and cache replay state. Test isolated backup/restore and
recovery with the configured service topology; transformation of earlier
major-version deployment data is outside Foundation 4 release acceptance.

At minimum, verify real MySQL/PostgreSQL and Redis/Valkey/Memcached where
selected; FPM and a supported persistent host; fork/cancellation/reset
behavior; and generated/fused/sharded routing modes with preserved trust
and signed URL behavior. Do not infer production safety from passing unit
tests or a microbenchmark alone.

Run ``composer ic:release:guard`` and the full Security & Standards matrix
(PHP 8.4–8.6, lowest/stable dependencies, clean installs, consumer checks
and service-backed integration). Track exact source SHA, dependency versions
and CI links. Do not merge, tag or publish Foundation 4 until all
applicable security, functional, dependency and release gates are accepted.
See the `QA workflow <https://github.com/infocyph/Foundation/blob/main/.github/workflows/security-standards.yml>`__ for
required evidence. Sustained host-performance certification was discontinued
by maintainer decision and must not be represented as passed.


Runnable candidate bootstrap examples
-------------------------------------


The checked-in :download:`CLI smoke <examples/foundation-4-core.php>` and
:download:`Runwire worker input smoke <examples/foundation-4-runwire-worker.php>`
are runnable in a checkout with compatible installed packages:

.. code-block:: bash

   php docs/examples/foundation-4-core.php
   # Core Runwire context forwarding:
   php docs/examples/foundation-4-runwire-worker.php


These are *development* smoke checks; real hosted Runwire HTTP requires a
trusted compiled Webrick release and the host-supplied writer/context.

Infbyte application adoption checklist (after Foundation 4 publication)
-----------------------------------------------------------------------


This section is for the **downstream Infbyte application**, not Foundation's own
release process. Do not change Infbyte's dependency graph or deployment artifacts
against an unpublished Foundation candidate. Foundation and its independent
production consumers must first pass the release gates and publish Foundation 4.

1. **Inventory and preserve the deployed application.** Record the application
   commit, ``composer.lock`` SHA-256, PHP/extensions/INI, hosting driver,
   selected optional features, enabled capability topology, generated release
   identity, and current data/schema versions. Back up database tables,
   cache/session state, auth tokens and MFA/passkeys, durable queue/outbox/failure
   data and any filesystem-backed storage. Verify backups can be restored in an
   isolated deployment before modifying dependencies.
2. **Update the application-owned Composer graph.** Require the published
   Foundation 4 stable release and each *selected* optional package directly,
   using the versions in :doc:`the selected feature requirements </modules>`.
   Resolve the application's full graph and commit its new lockfile. Do not
   install DBLayer, Omnibus, OTP, Pathwise, ReqShield, Epicrypt or TalkingBytes
   just because a package appears in Foundation's ``require-dev``. PHPForge
   remains a development dependency, not a production dependency.
3. **Remove excluded API and configuration usage.** Replace Runwire 2 context,
   old InterMix/DBLayer/Omnibus service calls, old module aliases and JSON-v1
   feature identifiers with the current contracts in
   :doc:`the current public API reference </reference/application-api>`. Treat missing explicitly
   selected packages as actionable errors. Do not add compatibility shims,
   automatically enable installed features, or silently substitute synchronous
   behavior after a stale/cancelled native context.
4. **Select and validate exactly the application's features.** Inspect
   ``php infbyte module:list``, ``module:show`` and ``module:doctor``; plan and
   enable qualified IDs such as ``data.database`` or ``execution.messaging``
   individually. Review conditional requirements (for example, durable
   messaging needs database ownership; OTP-backed MFA needs its declared
   crypto feature). Run ``php infbyte config:validate --production`` and
   ``php infbyte app:ready`` using the target deployment configuration.
5. **Rebuild Composer autoloaders and all generated releases.** Run
   ``composer dump-autoload --optimize`` in the application deployment and
   rebuild trusted web, CLI, worker and scheduler generations using the
   published Foundation 4 compiler contract. Never reuse a Foundation 3
   generation or override dependency-fingerprint rejection. Verify that the
   immutable manifest and the resolved dependency lock describe the same
   deployment and that source-free loading works before activating the new
   generation. See :download:`compiled release example <examples/foundation-4-compiled-release.php>`.
6. **Qualify the actual host, including the no-Runwire path.** Exercise ordinary
   PHP/FPM/index.php without a native loop or supervisor and, **if the
   application uses one**, its selected Runwire-backed persistent host.
   Confirm host-owned context identity, timeouts, cancellation, nested scopes,
   request/job state reset and graceful worker replacement. Test every
   selected integration through real application requests and jobs, not merely
   by checking that its class autoloads.
7. **Rehearse retained-state migration and rollback.** Restore a production-like
   snapshot, run the documented application migrations, and verify session,
   account, OTP/passkey, key-rotation, cache, durable queue/outbox and filesystem
   read/write semantics. Roll back a *coherent* application source, Composer
   lock, compiled generation, configuration and data snapshot, rather than
   switching only PHP source while leaving incompatible state behind. Record
   recovery evidence using the
   :doc:`retained-data rehearsal guide </foundation-4-retained-data-rehearsal>`.
8. **Stage, measure and approve separately.** Check application startup,
   response correctness, tail latency, successful RPM, resource growth and
   worker recycle/soak for the actual host and selected backends. Keep the
   final Infbyte application deployment decision independent of Foundation's
   already-published library release. Preserve results and the rollback
   decision as application-owned artifacts.

The checklist is a downstream *adoption procedure*, not a declaration that
any Infbyte migration or retained-data rehearsal has been executed.

Foundation-first release boundary
---------------------------------


Foundation 4.0 is implemented and verified independently of the Infbyte application skeleton. Integrating an Infbyte application is a **separate follow-up after Foundation is ready**. The Foundation CI consumer matrix verifies core-only, database-only and published optional-package/Runwire deployments without cloning or rewriting Infbyte. The :doc:`current public API reference </reference/application-api>` documents supported entrypoints; it is not an exhaustive removed-symbol migration map. Operators must still validate their own selected production recovery and durable-state procedures; unit/synthetic fixtures alone do not certify external deployments.

Production no-dev compiled-release smoke
----------------------------------------


In a production-like Composer consumer containing the selected published specialist packages and Core Runwire, run:

.. code-block:: bash

   php /path/to/Foundation/docs/examples/foundation-4-compiled-release.php


The smoke builds a disposable trusted SHA-256 generation with native compiled Webrick web routes and CLI/worker/scheduler graphs; it dispatches HTTP and verifies an exact host-owned Runwire worker input. CI executes this through the four **full-optional --no-dev** matrices. It is not a replacement for a real application deployment or retained-data restoration.

.. _retained-application-and-data-contracts:

Retained application and data contracts
---------------------------------------


.. list-table::
   :header-rows: 1

   * - Contract
     - Keep?
     - Reason
   * - ``foundation.omnibus26.durable-message.v1`` stored message codec alias
     - Yes
     - Persisted durable queue rows written under that alias must remain readable and retryable; this is stored-data identity, not an older Omnibus API. ``OmnibusDurableIntegrationTest`` verifies it
   * - Signed URL active/fallback key set
     - Yes
     - Webrick verifies valid previously issued URLs until expiry; current active key alone signs new links, with terminal rejection of tampered/expired requests
   * - OAuth/JWT old-key verification and issuer/jti/key-purpose policy
     - Yes
     - Bounded security key-rotation and token revocation are current public protocols
   * - Explicit MobileOTP legacy import command
     - Yes
     - Deliberate, bounded application data-import workflow, not a v6 runtime adapter
   * - ``OAuth21BaselineCompatibilityTest`` / ``OAuth21PrincipalCompatibilityTest``
     - Yes
     - Preserve released application token-principal and security-middleware contracts while adopting current OAuth 2.1 services
   * - ``app.capabilities`` and optional ``modules.features`` policy
     - Yes
     - Intentional Foundation 4 application configuration; explicit feature flags constrain, never grant, capabilities
   * - Webrick direct host adapters distinct from Runwire
     - Yes, for supported hosts only
     - Actual selected host ownership must remain explicit; no Workerman or retired protocol fallback
   * - Ordinary PHP/CLI/FPM without live Runwire context
     - Yes
     - Required synchronous operation of the current Core runtime, not a compatibility path

Authorization ability matching
------------------------------

The stateless, final ``AbilityMatcher`` service has been removed. Use
``Ability::from($requested)->accepts($granted)`` (or construct an
``Ability`` directly). Exact matching, the global wildcard and
colon-delimited prefix wildcards retain their existing semantics.
Remove the matcher constructor argument from direct constructions of
``GrantResolver`` and ``PermissionAuthorizer``; the clock and guest policy
remain configurable. Rebuild generated service graphs after upgrading.

OTP enrollment result access
----------------------------

``OtpEnrollmentResult`` and ``GridOtpEnrollmentResult`` retain their
distinct native provisioning payload and sensitive GridOTP secret,
respectively. Access their shared application enrollment result through
``$result->enrollment``; the forwarding methods ``factor()``,
``recoveryCodes()`` and ``successful()`` have been removed. Use
``$result->enrollment->factor``, ``$result->enrollment->recoveryCodes``
and ``$result->enrollment->successful()``.

Native password hashing
-----------------------

The explicitly selected native password driver pins bcrypt cost 12 instead
of relying on changing PHP defaults. It rejects passwords longer than
72 bytes or containing a NUL byte when hashing or verifying bcrypt.
Previously truncated legacy bcrypt passwords may need a password reset;
do not silently truncate them. Prefer the Epicrypt memory-hard password
policy for deployments requiring longer passwords. Existing valid bcrypt
hashes continue to verify and upgrade their cost on successful login.
The default policy is also driver-aware: native bcrypt rejects incompatible
byte lengths before hashing, while the generic policy retains its configured
character limits.

DBLayer 6.4 atomic claims
-------------------------

Database-backed OAuth access status, replay, authorization, authorization-code
and refresh-token issuance use native explicit-target single-row atomic claims
on all five supported SQL engines. The target is the persisted ID: a conflict
on an unrelated unique key must not be reported as a duplicate ID. Refresh-token
rotation continues to use a strict insert in the owning transaction.

The underlying schema must satisfy DBLayer's claim eligibility rules: SQLite
3.37+, enabled constraints and ordinary trigger-free tables; MySQL/MariaDB
strict InnoDB tables with provable TRIGGER metadata visibility and, for
multi-unique-key tables, exact catalog-verified key attribution from an English
native diagnostic. SQL Server requires eligible nonnullable bounded character
keys, with printable ASCII values within the catalog width, or other supported
native key types. Unsupported schemas and ambiguous native diagnostics fail
explicitly. Do not disable constraints or retry an uncertain claim.

Catalog preflight remains live; performance qualification is still required.
DBLayer 6.3 introduced versioned query-result cache identities; quiesce older
workers and invalidate obsolete result caches at cutover from pre-6.3 versions.

Account security epoch (candidate schema)
-----------------------------------------

The account table now requires a positive ``security_epoch`` column.
For retained accounts, explicitly provision this column with initial value 1
in the migrated current-layout schema. Password and account-status changes
advance the persisted epoch; login password rehash does not. Account providers
must implement ``securityEpoch()``. The auth session table requires ``security_epoch``; invalidate all historical
unbound sessions (epoch 0) and require fresh authentication. Trusted session
creation now accepts an account snapshot rather than a bare account ID.
Session rotation preserves the issued epoch. Trusted creation and rotation
now require an authoritative account provider with a matching persistence owner.
The application remember and refresh token tables also require a
``security_epoch`` column (initial value 0 for historical unbound credentials).
Do not populate historical tokens with the current account epoch. These tokens
must be invalidated and reissued through fresh authentication at cutover.
Application refresh and remember issuance now require the authenticated
account snapshot, not a bare account ID. Use the snapshot from the verified
authentication context; do not reload a newer account to renew a stale
credential. Issuance, rotation and verification enforce the persisted epoch.
Other account credential boundaries and hosted qualification remain required.

Passwordless redemption v2 binds the single-use marker to the original active
account ID, identifier, security epoch and trusted destination. Legacy markers
are invalid; reissue links after migration. Successful redemption exposes the
accepted account ID and security epoch; subsequent credential issuance must
preserve that epoch, not silently reload a newer one. HTTP issuance deliberately
returns a generic acknowledgement even for unknown or ineligible accounts.

Application access tokens now require the subject security epoch in AccessTokenClaims from the original authenticated account snapshot. An actor also requires its original actorSecurityEpoch. Both token adapters sign these claims; the application manager and bearer resolver validate current account eligibility and exact epochs. Historical unbound tokens are invalid at application authentication boundaries. Direct low-level adapter verification establishes cryptographic validity only. Preserve the accepted epoch during subsequent credential issuance. OAuth and personal access tokens have separate contracts and require separate qualification.

Account-bound OAuth authorizations now require an immutable security_epoch
column in the OAuth authorization table. Retained historical authorizations
must remain unbound (0) and require fresh authorization; do not populate them
with a newer account epoch. Custom account principals supplied to OAuth code
issuance must contain the epoch from trusted authentication, not browser input.
OAuth code exchange, access validation, refresh exchange and application
introspection reject obsolete authorizations. Client-credentials grants remain
independent of account epochs. Account-owned native transitions and contention
qualification remain required before release.

Personal access tokens now require database-backed account ownership and a
one-time persisted security epoch. Issue through ``AuthServices::issuePersonalAccessToken()``
using the original authorized account snapshot. Native Epicrypt issue alone
creates an inactive unbound token. Existing PAT layouts lacking the epoch column
must be explicitly upgraded or recreated before activation; do not assign a
current epoch to historical tokens. Reissue credentials after cutover.

Email verification requests and their signed tokens now require the original
account security epoch. Reissue outstanding unbound verification links and
discard unbound queued verification notifications. Custom verification stores
must implement ``EmailVerificationStoreInterface::consumeAtEpoch()`` with the
owning account store; custom notifiers must check the original epoch and
destination before delivery.

The password-login ``commitLogin()`` contract now also requires the selected
``LockoutStoreInterface``. Native DBLayer login rejects mixed persistence
owners and existing caller transactions. The authenticator takes the final
admission store directly from its lockout manager, avoiding a second binding.

HTTP validation exception rendering is now owned directly by
``ExceptionRenderer``; the redundant ``ValidationExceptionMapper`` service
and constructor argument have been removed. ReqShield error payloads,
content negotiation and HTTP 422 status remain unchanged.
