Runtime hosting
===============


Foundation has four application modes: ``web``, ``cli``, ``worker``, and ``scheduler``.
The HTTP server is a separate choice. Foundation composes application services;
Webrick supplies HTTP semantics; Core Runwire supplies native runtime integration and
capability-aware host lifecycle boundaries. Runwire is a required Foundation dependency and is available in
production installations across its supported environments. PCNTL/POSIX and
host-specific extensions enable capabilities rather than package installation.

Ownership and selection
-----------------------


There are two supported entry paths. ``php infbyte serve`` invokes Runwire;
ordinary web hosting invokes Infbyte's ``public/index.php`` without that command.
Shared hosting, dedicated hosts, containers and local development choose the
path their environment supports. Installing Core Runwire does not require
normal PHP requests to start a managed runtime.

.. list-table::
   :header-rows: 1

   * - Path
     - Runtime responsibility
     - Foundation integration
   * - Ordinary PHP / direct FPM
     - Web server/FPM, Webrick SAPI adaptation
     - Existing generated web release
   * - Native Runwire portable/prefork
     - Runwire listener, event loop and applicable process supervision
     - Generated web release through Webrick's Runwire bridge
   * - FPM through Runwire
     - Runwire host adaptation; web server/FPM owns listeners/workers
     - Same bridge, request-lifetime context
   * - FrankenPHP through Runwire
     - Runwire host adaptation; lifetime depends on host mode
     - Same bridge, lifetime from Runwire context
   * - RoadRunner through Runwire
     - Runwire host adaptation; RoadRunner owns workers
     - Same bridge, persistent application with isolated requests
   * - Swoole/OpenSwoole through Runwire
     - Explicit Runwire Swoole driver; host owns its execution model
     - Same bridge, concurrent request isolation


Runwire's AUTO selection recognizes active FPM, FrankenPHP and RoadRunner hosts.
Installing a Swoole-family extension does not select that host: configure
``RuntimeDriver::SWOOLE`` explicitly. Native listener execution and host-owned
serving are different entry paths; do not start a second listener or worker pool
inside a host-managed path.

These host capabilities come from `Runwire's runtime contract <https://github.com/infocyph/Runwire#runtime-modes>`__.
The native `Webrick bridge <https://github.com/infocyph/Webrick#persistent-runtimes>`__
provides ``RunwireRuntimeApplicationFactory``, ``RunwireRuntimeApplication`` and
``RunwireRuntimeAdapter``. Use these existing boundaries rather than creating
Foundation versions of Runwire host drivers. Webrick's direct host adapters
remain available for deliberately selected non-Runwire deployments; they are
not automatically rerouted through Runwire.

The command accepts the installed ``RuntimeDriver::cases()`` values. For example,
``php infbyte serve --runtime=swoole`` explicitly requests the Swoole-family host;
omitting ``--runtime`` leaves selection to Runwire. Host availability and lifecycle
must still be validated in the actual deployment; the enum is a supported-driver
catalog, not evidence that every host is installed or certified on this machine.

Trusted bootstrap for both paths
--------------------------------


Release selection is deployment-owned. Set
``INFOCYPH_FOUNDATION_RELEASE_MANIFEST_SHA256`` in the **actual process environment**
(e.g. supervisor, systemd, container or FPM pool), not only PHP ``$_ENV`` or
``$_SERVER``. The default authorized release root is ``storage/releases`` under
the application base. A custom root must be explicitly supplied in trusted
bootstrap ``app.release_root`` configuration for every entrypoint, including
``CommandDispatcher::project()``. The optional process environment variable
``INFOCYPH_FOUNDATION_RELEASE_ROOT`` must match the authorized root.
Never populate the trusted bootstrap value from that variable. Request-time
superglobal overlays cannot choose a different generation. The manifest digest
must match the compiled Foundation generation before it is accepted.

Normal PHP/FPM uses the existing SAPI entrypoint, without starting Runwire:

.. code-block:: php

   use Infocyph\Foundation\Release\FoundationReleaseBootstrap;

   $bootstrap = FoundationReleaseBootstrap::fromEnvironment(['base_path' => $basePath])
       ?? throw new RuntimeException('A trusted Foundation release is required.');
   $bootstrap->web()->server->handle();


For a directly managed persistent host, pass its Webrick adapter to ``web()`` and
its native request/response handles to ``server->handle($request, $response)``.
Load the application inside the actual host worker, and keep its shutdown and
request lifetimes with that host. For example, an externally managed
OpenSwoole host uses ``SwooleRuntimeAdapter::openSwoole()`` without invoking
``infbyte serve`` or opening an additional listener through Foundation.

The same bootstrap implements Runwire's native
``RuntimeApplicationFactoryInterface``. An embedding host can pass it directly to
Runwire without an additional Foundation factory type:

.. code-block:: php

   use Infocyph\Foundation\Release\FoundationReleaseBootstrap;
   use Infocyph\Runwire\Runtime;
   use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
   use Infocyph\Runwire\RuntimeOptions;
   use Infocyph\Runwire\Server;

   $bootstrap = FoundationReleaseBootstrap::fromEnvironment(['base_path' => $basePath])
       ?? throw new RuntimeException('A trusted Foundation release is required.');

   Runtime::create(new RuntimeOptions(driver: RuntimeDriver::NATIVE))
       ->listen(Server::httpApplicationFactory('tcp://127.0.0.1:8000', $bootstrap))
       ->run();


An already selected Runwire host-owned driver uses
``Runtime::create($nativeOptions)->serveApplication($bootstrap)`` instead of
registering a native listener. Configure HTTP/1.1, HTTP/2, TLS and admission
directly on Runwire's ``Server``/``RuntimeOptions`` objects. Foundation does not mirror that
schema or adaptive scheduling. CLI ``--protocol-policy`` changes the native
HTTP/1 and HTTP/2 mode only, retaining their separate tuning and FIXED defaults.

Foundation composition contract
-------------------------------


A Runwire-hosted Foundation application must:

1. Let Runwire resolve the actual runtime context and capabilities before
   constructing the application lifetime and selecting persistence/concurrency.
2. Load the trusted Foundation web generation using its release bootstrap and
   the Webrick Runwire adapter. Keep Foundation's CLI/worker/scheduler application
   modes separate from HTTP host selection.
3. Pass native Runwire request/writer handles through Webrick's runtime server.
   Webrick owns request adaptation, InterMix request scope and exactly one HTTP
   response emission. Do not invoke an additional Foundation/SAPI emitter.
4. Propagate cancellation/deadlines and admission through the existing bridge.
   Do not duplicate Runwire detection, coroutine scheduling or process pools.
5. Release Foundation-owned session/principal/database state at the established
   request boundary, including failure and cancellation. Never infer web-host
   persistence from ``RuntimeMode::isPersistent()`` alone.
6. Preserve Runwire drain/shutdown and Foundation generation replacement policy.
   Restart or replace applications through their actual lifetime owner rather
   than replacing a loaded generation in place.

The installed Webrick bridge remains the runtime integration boundary. Compiled
host identity, generation leases, cancellation, deferred response drain and scoped
native integration are verified by the
`Security & Standards native-host checks <https://github.com/infocyph/Foundation/blob/main/.github/workflows/security-standards.yml>`__.
The native matrix covers Swoole and OpenSwoole on PHP 8.4 and 8.5,
and OpenSwoole on PHP 8.6. Swoole 6.2.6 failed to compile against PHP 8.6
in hosted CI; that combination is not qualified. Restore the Swoole 8.6
lane when a compatible upstream release is available. PHP 8.6 application,
analysis and consumer checks remain required. Rehearse the actual chosen
FPM/RoadRunner/Swoole host and transport before deployment.

Runwire-managed RoadRunner and FrankenPHP workers must receive the original request
body rather than a host-decoded multipart representation. Set ``http.raw_body: true``
in the RoadRunner HTTP configuration and set ``php_ini enable_post_data_reading 0``
inside the FrankenPHP Caddyfile ``frankenphp`` block. Webrick then owns the bounded
form and multipart decoder, including file ownership and cleanup. These settings
are for the Runwire-managed worker paths; do not apply them indiscriminately to a
classic PHP/FPM application using PHP's native uploaded-file handling.

Compiled web loading
--------------------


The trusted web loader verifies the externally supplied Webrick runtime-manifest
SHA-256, normalized configuration, environment and explicit capability topology.
It then uses InterMix's native prevalidated artifact loader directly. It does
not rediscover or contribute providers, build a source DI graph, or attach a
fallback container on each application boot. Native InterMix and Webrick retain
request scope, borrowed Runwire inputs, cancellation and cleanup ownership.

Web release compilation verifies that the native InterMix artifact is
self-contained. Source-only resolution/scope hooks requiring a frozen fallback
are rejected during compilation. Express production behavior through compiled
service definitions and explicit lifecycle services. Untrusted loading still
reconstructs and validates the current source graph once.

Rebuild existing Foundation 4 candidate web artifacts: the compiled container
now binds and validates normalized explicit capabilities alongside configuration.
Previously compiled candidate artifacts intentionally fail identity validation.

Selected optional specialists across both hosting modes
-------------------------------------------------------


Feature selection is independent of server choice. All eight optional features
have the same Composer requirements and explicit ``modules.features`` policy
under ordinary PHP/FPM and Runwire hosts. Native specialist stateful operations
borrow the live context only when one exists; a synchronous request must not
start a Runwire host. The selected-feature/platform matrix and runnable
ordinary/borrowed execution examples are in
:ref:`Optional modules: execution paths <ordinary-phpfpm-and-runwire-bound-selected-features>`.
For an actual Runwire host, pass its existing context into Webrick or the
Foundation non-web execution scope; never construct a substitute request or
create a second event loop.

Intermediary-library context forwarding
---------------------------------------


When another library has already shared a native Runwire context, a non-web
Foundation execution validates it through the same process/request/task checks
as explicit inputs. Core seeds the exact runtime, request and coroutine objects
into InterMix as well as forwarding them to native operations. Completed or
cancelled shared requests are rejected before framework work starts. A
runtime-only context leaves absent request/coroutine inputs null; Foundation
does not manufacture them or complete caller-owned lifecycle objects.

Borrowed non-web scope propagation
----------------------------------


For work that a host has already placed inside an InterMix worker, scheduler or
CLI execution scope, Foundation provides
``ExecutionScope::withinBorrowedScope(ScopeContext $context, callable $handler)``.
The caller passes the **exact native InterMix scope handle** captured from its
original live owner; Foundation does not create a second execution ID, start
another DI scope, or clean up host-owned state.

The host controls task creation and the parent's scope lifetime. A child carrier
may attach the passed context through ``withinBorrowedScope()``; the callback
receives the **same** ``ExecutionId`` object and sees the parent's scoped services.
After child completion or exception, native InterMix detaches the borrowed
carrier. The original scope owner still performs the single authoritative cleanup.
Expired handles, unrelated container handles and missing scoped execution IDs
must fail, not trigger new runtime construction. This API intentionally rejects
web mode: Webrick is the sole owner of its HTTP request scope.

The `Security & Standards native-host checks <https://github.com/infocyph/Foundation/blob/main/.github/workflows/security-standards.yml>`__
verifies compiled-host Runwire identity, request/writer, coroutine scope,
cancellation and deferred output behavior.
Call ``WebReleaseRuntime::runwireApplication($runtime)`` only on a *trusted
Foundation generation with native Core inputs*, passing the exact host-owned Runwire ``RuntimeContext``
instance, not a newly generated substitute. An execution without an active passed runtime uses the synchronous native path. See the :download:`worker smoke <examples/foundation-4-runwire-worker.php>`.

Core dependency and separate worker support
-------------------------------------------


Runwire 4.1.1 preserves raw HTTP/1.1 Cookie fields on supported Swoole-family
hosts and application-defined response status codes. Hosted transport cancellation
is cooperative: producers stop when a transport operation observes closure;
there is no guarantee of asynchronous disconnect detection during unrelated work.
Streaming producers must yield cooperatively to their host scheduler; blocking
PHP sleeps or CPU loops can prevent Swoole from observing disconnects even during
subsequent buffered writes. Use native coroutine-aware pacing inside Swoole
request coroutines, rather than enabling global runtime hooks from Foundation.
RoadRunner cancellation depends on a compatible streaming worker. Cookie fidelity
on HTTP/2 depends on the native extension's exposure of the original fields.

Foundation requires ``infocyph/runwire:^4.1.1``, including ordinary PHP/FPM
installations. Runwire supports FPM, FrankenPHP, RoadRunner, explicit
Swoole/OpenSwoole hosting and portable native CLI without PCNTL/POSIX.
The package's presence does not start listeners, workers or an event loop.
Omnibus's optional Runwire process-pool backend
is a separate selection from HTTP hosting; see :doc:`messaging </services/queues-workers>`.

Foundation supports HTTP/1.1 and HTTP/2 through the selected Runwire host.
HTTP/3/QUIC and Workerman are not supported. Use the retained Runwire runtime
drivers and qualify the selected protocol, extensions and configuration.
