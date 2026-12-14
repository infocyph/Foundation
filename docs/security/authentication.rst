.. _authentication-guide:

Authentication in an Infbyte application
========================================

**Authentication** establishes who a caller is. **Authorization**
decides what that identified caller may do. In Infbyte,
Foundation Core composes account management, login,
tokens, sessions, notification policy and principal
resolution; selected native packages own storage,
cryptography and additional security factors.

A fresh Infbyte 4 starter already has
**``my-app/config/auth.php``** as Core configuration.
It is not an optional installable ``auth`` module.

This guide describes authentication in an Infbyte application using Foundation 4.

When authentication belongs in the route
----------------------------------------

A public health endpoint can be stateless and
anonymous. A route returning a user's invoices
must establish an identity, then enforce
resource-specific permission before reading
private records.

Don't enable auth/session/DB middleware
globally on every public endpoint simply
because the framework supports them.

Step 1 — inspect auth drivers in Infbyte
----------------------------------------

Open ``my-app/config/auth.php``. The candidate
defines ``drivers`` with these defaults:

.. list-table::
   :header-rows: 1
   :widths: 29 30 41

   * - Driver selector
     - Default
     - What to consider
   * - ``storage``
     - ``memory``
     - Persistent accounts need real storage
   * - ``cache``
     - ``array``
     - Shared coordination/replay for multi-worker auth
   * - ``passwords``
     - ``native``
     - Chosen hash/verifier policy
   * - ``tokens``
     - ``simple``
     - Key/secret lifetime, revocation, replay
   * - ``mfa``
     - ``simple``
     - OTP requires selected optional features
   * - ``notifications``
     - ``collect``
     - Real mail requires a trusted transport
   * - ``passkey``
     - ``memory``
     - WebAuthn requires passkey feature and policy

The defaults make a Core-only starter
lightweight. They do **not** imply a production
multi-host authentication setup with persistent
accounts, durable session state or delivered
email verification.

Step 2 — understand optional prerequisites
------------------------------------------

The selected auth security topology can need:

* ``data.database`` / DBLayer for persistent
  SQL account data.
* ``security.crypto`` / Epicrypt for selected
  cryptographic password/token mechanisms.
* ``security.mfa`` / OTP plus selected
  ``security.crypto`` for OTP-backed MFA.
* ``security.passkey`` / WebAuthn for
  passkey registration and assertions.
* ``execution.communication`` / TalkingBytes
  for selected outbound communication flows.

Keep Core and optional features separate.
Installing a native dependency alone does not
activate a Foundation feature.

For OTP-backed MFA, for example:

.. code-block:: bash

   php infbyte module:plan security.crypto
   php infbyte module:plan security.mfa
   php infbyte module:install security.crypto
   php infbyte module:enable security.crypto
   php infbyte module:install security.mfa
   php infbyte module:enable security.mfa

Only change ``AUTH_MFA=otp`` after the
required packages, selected feature policy
and replay storage are ready. Inspect plans
for additional app-specific prerequisites.

Step 3 — use the typed auth gateway
-----------------------------------

From an application service with a composed
Foundation ``Application $app``:

.. code-block:: php

   use Infocyph\Foundation\Auth\AuthServices;

   $auth = $app->make(AuthServices::class);
   $accounts = $auth->accounts();
   $login = $auth->authenticator();
   $sessions = $auth->sessions();
   $tokens = $auth->tokens();

``AuthServices`` exposes native typed services
and is resolved lazily. It is **not** a global
Laravel ``Auth`` facade. The exact account
record/driver storage API is owned by the
selected Foundation auth contract.

Other accessors include ``principals()``,
``authorizer()``, ``gate()``,
``roles()``, ``permissions()``,
``mfa()``, ``passkeys()``,
``passwordResets()``, ``passwordless()``,
``emailVerification()`` and ``lockouts()``.
Only call the relevant service when the
route/task needs that capability.

Step 4 — select authentication middleware
-----------------------------------------

Foundation's route-selected auth policy
distinguishes resolving a principal from
requiring one:

* ``resolve-auth`` examines configured
  principal sources for the current request.
* ``auth`` rejects an unauthenticated caller.
* ``guest``, ``verified`` and ``recent``
  apply additional identity policies where
  configured.
* ``web-auth`` expands to ordered
  browser ``session``, ``csrf``,
  ``resolve-auth`` and ``auth`` middleware.

A stateless token-based API and a browser
session-based account page need different
configuration. The browser flow requires
session state before CSRF validation, and
principal resolution before authorization.

Use Webrick's route options and the selected
Foundation alias registration; don't invent
application global middleware or assume
``auth`` by itself populates a principal.

Step 5 — distinguish browser and auth sessions
----------------------------------------------

Foundation's authentication ``sessions()``
service tracks security/account state.
``BrowserSession`` is a separate request-scoped
cookie-backed application session.

After login, impersonation, account switch
or another change of authority, rotate
the active browser session ID with
``BrowserSession::regenerate()``.
For logout/discarded browser state, use
the selected invalidation contract.

This protects against retaining the same
browser identifier across privilege changes.
Auth token-family revocation and browser
cookie rotation are different operations.

See :doc:`sessions-csrf` and
:doc:`../tutorials/secure-browser-session`.

Step 6 — password, reset and verification
-----------------------------------------

Password-reset and passwordless links
require **atomic single-use consumption**
with an appropriate shared durable store.
A process-local array marker can be lost
when PHP workers restart or requests
land on different hosts.
Passwordless links also require an active account at issue and redemption,
with matching identity, security epoch and delivery destination. The HTTP
request acknowledgement does not disclose whether an account exists.

Email verification must target the
authoritative account email, not an
arbitrary address supplied in a public
request. Rate-limit and audit sensitive
operations without exposing whether a
specific email/account exists.

In ``my-app/config/notifications.php``
the default email transport is ``null``.
To deliver real reset/verification notices,
configure a trusted sender and transport
instead of assuming a notification API
implies successful delivery.

Step 7 — preserve secrets and observability
--------------------------------------------

The candidate's ``config/auth.php`` uses
``token_secret_environment`` to read
``AUTH_TOKEN_SECRET`` from runtime
environment/secret storage. Never commit
its value, serialize it into compiled
release config or print it in diagnostic
HTTP output.

Account lockouts and audit entries should
limit credential spraying while preserving
reviewable, redacted identity/activity
metadata. The runtime must not leak a
previous principal in a persistent worker.

Step 8 — test authentication boundaries
---------------------------------------

Meaningful tests cover:

1. Unauthenticated request rejected on protected route.
2. Authorized principal allowed by explicit permission policy.
3. Authenticated but unauthorized principal denied.
4. Browser session ID rotates on privilege changes.
5. Revoked token/session cannot be reused.
6. Passwordless/reset token is accepted at most once.
7. Replay marker survives selected process/host boundaries.
8. Failed storage/transport obeys fail-closed policy.
9. Request A's principal is absent from request B
   in the same long-lived host process.
10. Secrets and account enumeration clues never
    appear in error envelopes or logs.

A test-only memory driver verifies application
behavior but cannot qualify production DB/cache
durability. Repeat selected tests on the
actual backend and deployed host mode.

Common problems
---------------

.. list-table::
   :header-rows: 1
   :widths: 28 35 37

   * - Symptom
     - Likely cause
     - Safe check
   * - Login vanishes after restart
     - Memory account/session driver
     - ``config/auth.php`` and real durable store
   * - CSRF failure after login
     - Middleware ordering or stale browser token
     - ``web-auth`` session/CSRF chain
   * - MFA replay accepted
     - No shared atomic replay state
     - Selected cache, MFA and crypto policy
   * - Reset mail not delivered
     - Default null notification transport
     - ``config/notifications.php``
   * - Wrong principal on another request
     - Scope leak or shared mutable singleton
     - Persistent-host execution lifecycle
   * - Basic health route slowed
     - Eager auth/backend initialization
     - Middleware and provider graph selection

Further reading
---------------

Read :doc:`authorization`,
:doc:`sessions-csrf`,
:doc:`../services/notifications`,
:doc:`../tutorials/secure-browser-session` and
the :doc:`advanced-authentication` and
:doc:`../reference/http-security-api` guides.

For explicitly selected credential-stuffing protection, see
:doc:`risk-admission`. It is optional and does not replace ordinary
login, lockout, MFA or CSRF.

Password-reset requests are bound to the account's security epoch at issuance.
A successful password replacement advances the epoch, invalidating every
other outstanding reset request from the earlier epoch. Disabling or
suspending an account prevents new resets, and a status change invalidates
prior requests. Historical reset tokens lacking this binding must be reissued.
Custom password-reset stores must implement the atomic ``consumeAtEpoch()``
contract with the owning account persistence provider.

Changing an account's authoritative recovery email also advances its security
epoch. Unrelated profile changes do not. Custom reset notifiers must check the
original ``security_epoch`` and ``destination`` in the notification against the
current account before sending; delayed notifications from an earlier epoch
must not be delivered, even if the former address is restored.

Email verification also binds the exact issued account epoch and destination.
The account mutation and one-time request consumption share the owning
transaction. Changing and restoring an email does not restore an old link.
Custom verification stores must implement the atomic ``consumeAtEpoch()``
contract. Custom notifiers must recheck account identity, the original
``security_epoch`` and destination before sending. Unbound historical links
and queued notifications must be replaced, not upgraded to the current epoch.

Password login rechecks authoritative lockout state at account-owned session
commit. Native DBLayer account, session and lockout stores must share the
connection and account table; lockout changes acquire the account row before
the failure-budget and lockout rows. Native lockout mutation requires its own transaction, not
a nested application transaction that may later roll back a reported result.
Password verification remains outside the transaction.
A native login must own a fresh transaction, not an application-started
database snapshot. Custom account stores must implement the same atomic
admission guarantee with their selected session and lockout stores.
Temporary login lockouts do not themselves revoke already accepted sessions.
Failure budgets count all failures in the original fixed window, not consecutive
failures: successful password or passkey authentication does not delete counters
(including other authentication purposes). This prevents successful requests
from erasing concurrent failures. The lockout store owns the failure budgets:
recording a failure and escalating its restriction are one native DBLayer
transaction, and explicit operator unlock removes all budgets and the restriction
in one transaction. Expired budgets are reclaimed by auth pruning. A concurrent
failure is ordered before or after unlock; it is cleared in the former case and
retained in the latter. Audit delivery follows the committed mutation and is not
part of its transaction. CacheLayer continues to own temporary challenge state
and independent coordination, not account failure budgets.

Repeated lock requests cannot shorten the existing deadline or replace an
indefinite restriction with a temporary one. Explicit unlock is required to
remove the stronger restriction. Custom lockout stores must return the
effective reason and deadline from ``lock()`` as a ``LockoutResult`` (null
means indefinite at the store boundary), atomically implement ``recordFailure()``
and clear the restriction and all failure budgets in ``unlock()``. The manager's null deadline requests
the configured temporary duration; its result reports the persisted reason
and deadline. Audit metadata records the requested reason separately from
``effective_reason``. Failure thresholds and durations must be positive;
the manager rejects expired explicit deadlines and overflowing default
deadlines before mutating the lockout store.

Passkey authentication checks the same authoritative lockout owner while
accepting the credential revision at the verified account epoch. A locked
account cannot accept an assertion or advance its credential usage. Native
account, lockout and passkey stores must share their owning connection; an
existing caller transaction is not accepted for this authentication operation.
Registration remains a distinct authenticated account operation, not a new
login. Custom passkey managers require a lockout manager, and custom credential
stores must honor the lockout owner supplied to account-bound assertion CAS.

Passwordless authentication rejects issuance to an actively locked account.
Redemption first consumes the one-time cache state, then verifies the original
identity and destination and accepts only at an active account epoch with no
active lockout. Native admission uses an account-owned transaction with a
locking read of lockout state. A rejected presentation remains consumed;
unused links may still be presented after a temporary lockout expires or is
explicitly removed, provided the original epoch and destination remain valid.
The cache consumption and database admission are not a distributed transaction;
a database/provider failure after consumption requires a fresh link. Custom
lockout stores must implement the authoritative ``allowsAuthentication()``
contract. This admission does not itself create a session.
