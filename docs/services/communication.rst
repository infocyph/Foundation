.. _communication-guide:

HTTP clients, webhooks and email in Infbyte
===========================================

Infbyte uses **TalkingBytes** as the native outbound HTTP,
webhook, email and gRPC engine. Foundation's optional
``execution.communication`` feature selects application
profiles and provides the integration policy.

**Where to configure it:** ``my-app/config/communication.php``,
published into your Infbyte application after selecting
the optional feature. It is not shipped with a new
Core-only Infbyte 4 starter.

Choose the communication feature
--------------------------------

Run from the Infbyte application root:

.. code-block:: bash

   php infbyte module:plan execution.communication
   php infbyte module:install execution.communication
   php infbyte module:enable execution.communication
   php infbyte module:doctor execution.communication

The feature is not active merely because its Composer
dependency exists. Review the generated
``config/communication.php`` before contacting live
external services. Only select the capabilities that
your actual runtime needs.

Typical communication use cases
--------------------------------

* Requesting data from a trusted third-party API.
* Sending signed webhooks after a business operation.
* Verifying webhook callbacks, replay markers and
  authorized senders.
* Sending account/security notices through configured
  email sender profiles.
* Invoking or serving gRPC endpoints when the correct
  native transport/host has been selected.

TalkingBytes owns the protocol implementation.
Foundation does **not** introduce a second HTTP
client facade or SMTP protocol stack.

Step 1 — configure an outbound HTTP profile
--------------------------------------------

The selected application
``config/communication.php`` can define named
outbound HTTP profiles, including policy for
timeouts, allowed endpoints, retries, transport
and secure headers. Follow the generated file's
schema instead of inventing unsupported keys.

Select a profile from a service already running
inside the composed Infbyte application:

.. code-block:: php

   use Infocyph\Foundation\Communication\CommunicationProfiles;

   $profiles = $app->make(CommunicationProfiles::class);
   $client = $profiles->http('billing');

``billing`` is a developer-defined profile
name that must be configured first. Calling
``$profiles->http()`` without a name selects
the application default when defined.

Production ``httpConfig()`` and ``http()`` both require TLS peer and
host verification. Direct native typed-config selection does not bypass
this Foundation policy.

The return type is native
``Infocyph\TalkingBytes\Http\HttpClient``;
the typed client owns request/response behavior.

Step 2 — perform a bounded request
----------------------------------

From a correctly configured application service:

.. code-block:: php

   $response = $client->get('https://api.example.com/health');

This is a **contextual snippet**. ``$client``
comes from the selected profile, and the URL
is illustrative. It does not represent a live
Infbyte-provided billing integration.

When calling a third-party service, enforce
connection and overall request timeouts, TLS
peer/host verification, redirect boundaries
and network-address allowlists as appropriate.
Do not allow an untrusted user to supply an
arbitrary URL that can reach internal network
or cloud metadata endpoints.

For production readiness, verify explicit
failure behavior: timeout, connection refused,
wrong TLS certificate, wrong HTTP status,
malformed JSON and rate-limited responses.

Step 3 — protect credentials and request data
---------------------------------------------

Keep API keys, bearer tokens and client
credentials in trusted application environment
or secret-management services. Never hard-code
them in ``config/communication.php`` or
log authorization headers by default.

Avoid sharing mutable per-user headers,
cookies or authentication state across
unrelated persistent Runwire executions.
Use the intended request-scope boundary and
a transport whose lifetime is well-defined.

Step 4 — send a webhook
-----------------------

A webhook is an outbound delivery to a
partner-supplied endpoint. TalkingBytes owns
the native ``WebhookSender`` signature,
transport and retry behavior. Foundation
selects a configured sender profile:

.. code-block:: php

   $sender = $profiles->webhookSender('partner');

The ``partner`` profile is application-defined;
its signing key, destination, timeout, retry
and payload policy must be reviewed.

Include stable event/operation identifiers in
business payloads so the receiving service
can handle retries idempotently. A network
timeout after delivery is **not** proof that
the receiver did not perform the operation.

Step 5 — receive and verify webhooks
------------------------------------

A Webrick inbound route is an application
entrypoint; a TalkingBytes verifier owns
cryptographic signature/version/timestamp
and delivery binding.

Before accepting a callback:

1. Authenticate/verify the configured sender.
2. Enforce payload, signature and age limits.
3. Check a **shared atomic** replay marker
   where the selected protocol requires one.
4. Validate the payload's schema/semantics.
5. Apply domain authorization and idempotency.
6. Acknowledge only after the intended
   persistence/dispatch boundary is defined.

Production direct ``webhookReceiver($profile, $replayStore)`` calls,
including named profiles, must supply an explicit native replay store.
The default DI receiver composes the configured atomic CacheLayer store;
custom callers must select a store appropriate to the deployment topology.

A process-local cache is not a distributed
webhook replay defense. Do not implement
read-then-set replay checking outside the
selected atomic CacheLayer owner.

Step 6 — email belongs in notification policy
---------------------------------------------

Infbyte ships **``config/notifications.php``**
as Core configuration. The selected mail sender
profile and outbound transport are defined there.
The default ``null`` transport does **not**
send real email.

The optional communication feature supplies
additional TalkingBytes client/protocol integration;
do not copy email settings to an invented
``config/mail.php`` without a real application
contract supporting it.

For authentication notices, configure a
trusted delivery transport, validate the
selected sender and prevent raw token URLs
from appearing in logs or public JSON output.

Read :doc:`notifications` for practical
email/notification configuration.

Step 7 — gRPC and persistent workers
------------------------------------

``CommunicationProfiles`` also provides
native gRPC client/server and webhook
integration seams. gRPC is not automatically
listening just because the feature is enabled.
It requires an eligible selected host and
explicit handler/transport setup. Handler maps must not contain both
slash-prefixed and unprefixed names that normalize to the same native method.

Do not create long-lived callbacks that retain
a previous request's authorization or context.
Bound connection/concurrency resources and
test cancellation and host recycling.

Step 8 — testing and production checks
--------------------------------------

In focused application tests, use the native
TalkingBytes fake HTTP/notification transport
selected by ``TestKit``. A fake proves that
the application **attempted** the request,
not that the network/TLS/remote service
works in production.

Run integration tests for success, timeout,
4xx/5xx, invalid signature, replay, duplicate
delivery, request cancellation, and follow-up
requests in the same persistent process.

For a production service, record error rates,
latency, retry counts and redacted request
identifiers. Retries must have bounded attempts
and idempotency policy; increasing retries
without limits can amplify an outage.

Common problems
---------------

.. list-table::
   :header-rows: 1
   :widths: 29 35 36

   * - Symptom
     - Likely cause
     - Safe check
   * - ``config/communication.php`` missing
     - Optional feature not installed/published
     - ``module:doctor execution.communication``
   * - Named profile unavailable
     - Profile never configured or capability disabled
     - Selected application config and feature topology
   * - TLS request fails
     - Certificate/hostname or proxy mismatch
     - Native client verification/host policy
   * - Webhook accepted twice
     - Missing atomic replay state or idempotency
     - Shared CacheLayer and delivery identifiers
   * - Email never arrives
     - Default null transport or wrong sender profile
     - ``config/notifications.php`` delivery settings
   * - Worker leaks request cookies
     - Mutable client retained in a process singleton
     - Per-operation client/request scope

Further reading
---------------

See :doc:`../reference/configuration`,
:doc:`../testing/fakes`,
:doc:`../security/production` and
TalkingBytes' native documentation:

https://github.com/infocyph/TalkingBytes

Native gRPC compatibility
-------------------------

Native gRPC uses an explicitly owned non-persistent channel in its wire
qualification fixture. The previous default persistent channel completed
a standalone RPC but crashed at process shutdown on PHP 8.5 and 8.6 with
ext-grpc 1.85.4. The explicit ownership correction is being qualified on
PHP 8.4, 8.5 and 8.6; do not claim the latter two combinations are
supported for native gRPC until the standalone and full transport probes
both exit cleanly. No native gRPC failure is ignored.

The native qualification also includes an extension-only unary control
with no Composer autoload or other configured PHP extensions. It is a
strict additional diagnostic gate, not an alternative to the package and
Foundation integration probes.

The loopback fixture also explicitly disposes the process-global default
root state only when its own stub initialized it. This is fixture-owned
cleanup, not a recommendation to reset shared TLS state in production.

The hosted diagnostic gate reports the loaded PHP extensions and INI
configuration and captures a native debugger backtrace if either full
probe exits with SIGSEGV. A diagnostic replay never converts a failing
original process into a successful gate.

Hosted native gRPC qualification uses an explicit extension profile instead
of inheriting the runner's optional shared extensions. The profile retains
the actual Foundation/TalkingBytes dependency and development-tool platform
requirements; Composer validates those requirements before any probe runs.
The previous failure is reproducible without Composer under the runner's
broad extension configuration, while the isolated native-only control
passes. This demonstrates an environment-dependent native failure, not a
proven conflict with a specific extension. The minimal profile must still
pass real native-only, Composer and Foundation probes, including clean
process shutdown, on all three PHP versions. Other application QA jobs
retain their existing extension configuration. Production deployments must
qualify their own extension combination.

The hosted job constructs its own php.ini and an empty extension scan
directory after extension installation. Both Composer and the wire probes
inherit that configuration. The job checks the selected INI and required
modules before running; unrelated modules, including Redis and APCu, are
not loaded in this transport-specific process. Shared-cache integration
continues in its separate required jobs. Built-in PHP modules remain
available without being loaded a second time.

PHP 8.5 and newer can include OPcache in the PHP executable itself.
The private profile allows the built-in module but disables OPcache
execution and JIT, and rejects an unexpectedly loaded shared OPcache.
