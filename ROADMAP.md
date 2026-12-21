# Glueful Framework Roadmap

This roadmap tracks high‑level direction for the framework runtime (router, DI, HTTP, config, security, caching, queues, observability). The API skeleton and documentation site have their own cadences and may reference this roadmap for synchronization.

## Purpose & Scope
- Framework only: core libraries and runtime behavior.
- Application scaffold (glueful/api‑skeleton) and docs site (glueful/docs) follow this roadmap but ship independently.

## Release Cadence & Compatibility
- Versioning: Semantic Versioning. 1.x is the stable baseline after the repo split.
- Cadence: Patches as needed; minors roughly every 4–8 weeks; majors only for clearly communicated breaking changes.
- Deprecations: Soft‑deprecate in N, remove no earlier than N+2 minors with warnings and migration notes.
- Pre‑public phase: minors may include breaking changes when called out in the CHANGELOG (codename releases like “Aurora”).

## Themes for 1.x
- Stability & performance: keep startup and dispatch budgets; expand compiled artifacts (routes, container) and caching.
- Observability/operations: first‑class tracing, metrics, structured logging, and diagnostics.
- Security hardening: CSP builder, headers, rate limiting/distributed coordination, health/readiness governance.
- Developer experience: DI DSL ergonomics, CLI UX, cookbook completeness, clearer error messages.
- Interop: PSR‑7/PSR‑15 coverage, adapters, and guidance.

## Milestones (subject to change)

> Milestones released before 1.80.0 are in [docs/archive/ROADMAP-1.0-1.79.md](docs/archive/ROADMAP-1.0-1.79.md).

### 1.110.0 — Baekdu (Released 2026-12-21)
- **Sign-in and refresh** — every password login passes the two-factor gate; a refresh token replayed after 30 seconds
  ends its session; accounts that may not sign in may not refresh; a tab that loses a refresh race keeps its cookies
  (`TOKEN_ALREADY_REFRESHED`); expired access tokens answer `TOKEN_EXPIRED`.
- **Private files** — storage names no longer appear in uploads, downloads, blob info or resource routes; private
  uploads answer with a signed link; an empty signing secret is refused.
- **Trusted proxies** — `TRUSTED_PROXIES` is applied at boot, for every request.
- **Maintenance jobs** — session cleanup keeps refreshable sessions and deletes old ended ones; cache maintenance
  removes expired entries only; log cleanup follows the application's retention settings.
- **Boot and CLI** — a `Connection` opens on its first query, so an application boots without a reachable database;
  a failed boot exits with 255. The core auth tables can be created on MySQL.
- Notes: minor; behaviour changes in responses, jobs and exit codes — see the changelog's upgrade notes. No schema
  changes; run `blobs:variants:prune --all` once after upgrading.

### 1.109.0 — Azmidi (Released 2026-12-11)
- **Typed request bodies and values** — unreadable bodies are `400` (`Malformed JSON body.`, `The request body must
  be a JSON object.`); wrong types, `null`s and out-of-range integers are `422` with one wording per problem
  (`This field is required.`, `Expected type integer.`) instead of `500`s or capped values.
- **Field selection** — selects inside the envelope's `data`; dotted paths narrow; `*` selects all; errors use the
  standard envelope with the reason in `error.details`; syntax, limits, whitelists and (in strict mode) a handler's
  `ResponseData` return type are checked before the handler; selected responses keep their JSON encoding.
- **Error envelope** — `error_code` on every error (router 404/405 included, 413/415 named), UTC timestamps,
  `X-Request-Id` on every response, the request log's own id.
- **Typed output** — a `null` from a handler declaring a typed response is a `500`.
- Notes: minor; error bodies and messages change — see the changelog's upgrade notes. No schema changes.

### 1.108.1 — Azha (Released 2026-12-10)
- **PostgreSQL soft-delete detection via `pg_catalog`** — resolves the table as the query does (search_path, schema
  qualifier, quoted case); a same-named table in another schema no longer decides, a qualified table is filtered,
  and the per-table lookup is ~6x cheaper.
- **Aggregates quote identifiers** — `count()`/`exists()`/`max()` quote the table and `max()` its column like `get()`.
- Notes: patch; no schema changes.

### 1.108.0 — Azha (Released 2026-12-10)
- **Lazy per-request resets** — `TracksResolvedServices::isResolved()` on the runtime and compiled containers; the
  request lifecycle resets only services already built, so public requests build no auth, database or PSR-7 stack.
- **Passive log `user_id`** — `RequestUserIdResolver` reads the identity already on the request; logging never
  authenticates or validates a token.
- **JWT verified before the session lookup** — forged, malformed or expired tokens are refused without I/O.
- Fixed: the route cache signature now covers the framework's own `routes/` and `config/`.
- Removed: deprecated `ResultProcessor` and `QueryBuilder`'s `$resultProcessor` argument.
- Notes: minor; no schema changes; recompile the container after upgrading.

### 1.107.0 — Atlas (Released 2026-12-08)
- **Stable scheduled-task ids** — `db:{name}` / `mem:{key}` (optional `id` on config entries and `register()`),
  shared ids marked `ambiguous`; read-only `JobScheduler::inventory()` via the pure `ScheduleResolver`.
- **One outcome event per run** — `ScheduledJobSucceeded` / `ScheduledJobFailed` (phase `acquire`/`run`/`release`)
  for due, forced and single runs; forced and single runs now take the task's lock.
- **`queue:scheduler run --job=<id>`** and `runJobById()` (strict id match); `list` shows ids; skips carry a `reason`.
- **`schedule.database_store`** is now honoured (default on).
- Fixed: a failing stored task no longer gets a second "Lock error:" `job_executions` row.
- Notes: minor; no schema changes; see the changelog's upgrade notes for `runJob()` and `runJobWithLock()` overrides.

### 1.106.0 — Atik (Released 2026-12-06)
- **Binding providers can refuse an id** — optional `ValidatesBindingTargets` contract + `BindingRegistry::accepts()`;
  `Webhook::subscribe()` and `ApiKeyService::create()` refuse an id the provider rejects (unknown or inactive owner),
  for every caller: framework routes, app routes, CLI.
- **Route switch for webhook management routes** — `api.webhooks.routes.enabled` (`WEBHOOKS_ROUTES_ENABLED`, default on).
- Notes: minor; no schema changes; existing providers accept any id until they implement the contract.

### 1.105.6 — Aspidiske (Released 2026-12-05)
- **Scheduler releases its pooled connection** — stored job closures were bound to `$this`, a reference cycle that kept
  a dropped `JobScheduler` and its pooled handle alive until GC (a 30-second pool wait on SQLite); now static.
- **OpenAPI server URL falls back to `BASE_URL`** (then `APP_URL`), matching the skeleton's config.
- Docs: references to code removed or moved in 1.105.0–1.105.1 dropped.
- Notes: patch; no schema changes.

### 1.105.5 — Aspidiske (Released 2026-12-05)
- **Security: client IP honours trusted proxies only** — `RequestContext::getClientIp()` (session `ip_address`,
  auth-failure events), `Utils::getClientIp()` and `LockdownMiddleware`'s fallback trusted `X-Forwarded-For`/`X-Real-IP`
  from any client; all now resolve like `Request::getClientIp()` against `security.trusted_proxies`.
- Notes: patch; apps behind a load balancer must list it in `security.trusted_proxies`.

### 1.105.4 — Aspidiske (Released 2026-12-05)
- **Security: pooled connections honour `sslmode`** — the pool manager's own DSN/options code never got the pgsql
  `sslmode`/`connect_timeout` or the connect timeout, so production `sslmode=require` was dropped under pooling.
- **`PdoConnector`** (`@internal`) now opens handles for both `Connection` and `ConnectionPoolManager`.
- Notes: patch; no configuration or schema changes.

### 1.105.3 — Aspidiske (Released 2026-12-05)
- **`UploadController` split** — blob serving (Range, ETag, variants, cache/security headers) moves to the
  `@internal` `BlobResponder`, access decisions to `BlobAccessGate`; constructor and public statics unchanged.
- Notes: patch; internal refactor, no configuration or schema changes.

### 1.105.2 — Aspidiske (Released 2026-12-05)
- **Security: health checks stop disclosing configuration** — the public `/health` endpoints returned `_debug_env`/
  `_debug_config` (DB host/name, base path) when migrations were missing, and raw exception text on failure.
- **`Router` split** into `@internal` `HandlerInvoker`, `MiddlewarePipeline`, `ResponseNormalizer`, `PreflightCors`
  and `CachedRouteHydrator`; dispatch behaviour unchanged.
- **`[$instance, 'method']` route handlers dispatch** instead of throwing a `TypeError`.
- Notes: patch; no configuration or schema changes.

### 1.105.1 — Aspidiske (Released 2026-12-05)
- **`RouteReflectionDocGenerator` split** into `ParameterDocBuilder`, `RequestBodyDocBuilder`, `ResponseDocBuilder`
  and `HandlerReflector` (all `@internal`); the generator keeps operation assembly. Generated output is byte-identical.
- Notes: patch; internal refactor, no configuration or schema changes.

### 1.105.0 — Aspidiske (Released 2026-12-05)
- **Dead code removed** — the never-routed `ConfigController`; `DocGenerator`'s old JSON-definition pipeline, which
  read config keys removed earlier (`OpenApiGenerator` is unchanged); the `CSRFMiddleware` and
  `AdminPermissionMiddleware` static factories, which built instances with no cache or container and could not
  work; and `LogManager::logApiRequest()`, superseded by `RequestResponseLoggingMiddleware`.
- Notes: minor (public methods removed); no configuration or schema changes.

### 1.104.1 — Ascella (Released 2026-12-05)
- **`FormRequest::messages()` reach the client** — the exception handler rendered raw errors; custom messages are
  now applied by exact `field.rule`, then `field`, instead of searching the default message text.
- **Removed `FormRequest::attributes()`**, which nothing ever read.
- Notes: patch; no configuration or schema changes.

### 1.104.0 — Ascella (Released 2026-12-05)
- **A repeat boot in one process loads route files again** — the route manifest and extension routes files were
  latched once per process, so a second boot's router had no routes (unless they came from the route cache).
- **`Framework::resetStatics()`** clears the static query-hook registries extensions fill at boot, plus route latches
  and per-request statics, for harnesses that boot one app after another; `Glueful\Testing\TestCase` calls it.
- Notes: minor (new public method); no configuration or schema changes.

### 1.103.0 — Arneb (Released 2026-12-05)
- **`RequestContext` follows the handled request** — `Application::handle()` binds a PSR-7 request
  (`ServerRequestFactory::fromSymfony()`), and `RequestContext` resets from it instead of the globals, so
  token lookups work in worker servers that do not fill them.
- **Per-response resource wrapper** — `JsonResource::withWrapper()` / `withoutWrapper()`; the static
  `wrap()` / `withoutWrapping()` are documented as boot-time settings.
- **Cache tag mappings read per operation**, so workers neither miss keys other processes tagged nor erase their tags.
- `PermissionManager` debug log capped at 1000 entries; a scalar JSON body no longer makes `fromGlobals()` throw.
- Notes: minor (new public methods); no configuration or schema changes.

### 1.102.1 — Arkab (Released 2026-12-05)
- **The container's `Request` is the request being handled** — `Application::handle()` binds it, so services
  resolving `Request`/`'request'` in a worker no longer see the first request.
- **Abandoned transactions rolled back at request end** (`Connection::rollBackAbandonedTransactions()`), with a
  warning; the connection's transaction level is reset.
- `Container::load()` replaces an already-resolved service, matching the compiled container.
- Notes: patch; no configuration or schema changes.

### 1.102.0 — Arkab (Released 2026-12-05)
- **Security: long-running workers no longer attach the first request's user to later requests.**
  `AuthMiddleware` keeps enriched `auth.*` attributes only when they match the user this request
  authenticated as; `RequestUserContext` resets in place between requests; shared controllers are
  pointed at the current request (and the verified `auth.user`) before each action.
- **Request-lifecycle resets run in production** (any `RebindableContainer`, not just the dev container)
  and at request start as well as end.
- **`request_id()` is per request** (`Glueful\Http\RequestId`); dev query monitor and field-selection
  metrics clear at request start.
- Release history before 1.80.0 archived under `docs/archive/`; 62 skip-only placeholder tests removed.
- Notes: minor (security); upgrade promptly under `APP_LONG_RUNNING`.

### 1.101.0 — Anser (Released 2026-12-04)
- **`FieldSelector` injected without the `field_selection` middleware honours `api.field_selection`**
  (strict/maxDepth/maxFields/maxItems) instead of hardcoded limits.
- **PHPStan no longer ignores unused private methods / write-only properties**; the 37 hidden findings
  are fixed — dead code deleted, BC-only constructor/setter params deprecated for removal in 2.0.
- `CacheMaintenanceTask` no longer opens an unused cache connection.
- Notes: minor (deprecations); no configuration or schema changes.

### 1.100.0 — Angetenar (Released 2026-12-04)
- **Framework internals log through PSR-3** — ~200 `error_log()` calls now go through the new
  `FrameworkLogger` (container logger, `ErrorLogLogger` fallback) with static messages and context.
- **Scheduler results** — `runDueJobs()`/`runAllJobs()` return per-job results, a failing job no longer
  skips the rest, refused handlers count as failures, `queue:scheduler run` exits non-zero on failure.
- **SQLite identifiers quoted with backticks** — a misspelled column fails instead of becoming a string literal.
- **Connection pool session isolation** — a transient `DISCARD ALL` failure retires the connection instead of
  disabling reset pool-wide; MySQL no longer sends the non-SQL `RESET CONNECTION`.
- **Fixes** — API metrics re-queued on insert failure; extension route-file errors stop the boot in production.
- Notes: minor; upgrade notes for log destinations, scheduler exit codes and SQLite missing-column errors.

### 1.99.1 — Anadolu (Released 2026-12-04)
- **`SchemaBuilder::addIndex()`/`addForeignKey()` throw on DDL failure** instead of logging and
  returning; `addForeignKey()` now actually creates the constraint on SQLite (via `alterTable()`).
- **No session IDs in `error_log`** on login; `RequestUserContext` no longer dumps stats from its destructor.
- **`auth` middleware** drops a redundant second JWT decode.
- Notes: patch; upgrade note for migrations whose index/FK DDL fails.

### 1.99.0 — Anadolu (Released 2026-12-04)
- **Boot fails fast** — route loading, auth initialization and extension discovery/register/boot
  errors stop the app in every environment instead of serving it half-booted; a failing provider
  is rethrown naming the provider and phase. Route-cache writes stay non-fatal.
- **No `$_SESSION` reads** in tracing, the audit user resolver or log auth context; tracing takes
  `enduser.id` from the request's `auth.user.uuid`.
- **`SecureSerializer`** drops allow-list entries for classes that do not exist (RBAC models etc.).
- **Framework CLI** no longer loads its own route files twice from its checkout.
- Notes: minor; upgrade notes for fail-fast boot and session-based attribution.

### 1.98.2 — Amansinaya (Released 2026-12-04)
- **Encrypted empty strings decrypt** — `encrypt('')` produced a payload `decrypt()` rejected.
- **`auth` middleware reads the handled request first** (Bearer, then API key); `TokenManager`'s
  server-level lookup is a last resort and is skipped under `APP_LONG_RUNNING=true`.
- **`token_prefix` → `token_fingerprint`** in auth logs and `HttpAuthSuccessEvent` (SHA-256, 12 hex).
- **JWT:** `setContext()` clears the cached key; 60s clock-drift allowance on `iat`/`nbf`.
- **PHPStan reports unmatched ignores**; 16 dead patterns pruned.
- Notes: patch; upgrade notes for `token_fingerprint` and long-running header forwarding.

### 1.98.1 — Amansinaya (Released 2026-12-04)
- **`X-API-Key` alone authenticates** through the `auth` middleware (also `Authorization: ApiKey`
  and the opt-in `?api_key=`); it was refused as "Authentication required" before the `api_key`
  provider ran.
- **API-key requests get `auth.user.uuid`**, filled from the authenticated identity.
- Notes: patch; no configuration or schema changes.

### 1.98.0 — Amansinaya (Released 2026-12-04)
- **Multi-condition join ON clauses** — `join()`/`leftJoin()`/`rightJoin()` take a closure that
  builds the ON clause with `JoinConditions` (`on`, `orOn`, bound `where`/`orWhere`, null checks),
  so a LEFT JOIN can skip a joined table's soft-deleted rows without dropping the primary row.
- **`hasJoins()` reports joins** — it always returned `false`, so the ORM soft-delete scope never
  qualified `deleted_at` on joined queries.
- **`count()`/`max()` send JOIN bindings** ahead of WHERE bindings.
- Notes: minor; no configuration or schema changes. Custom implementations of
  `QueryBuilderInterface`/`JoinClauseInterface` must adopt the widened join signatures.

### 1.97.2 — Amadioha (Released 2026-12-03)
- **Soft-delete filter names its table** — joining two tables that both have `deleted_at` no
  longer fails as ambiguous (PostgreSQL, SQLite); the filter is `"users"."deleted_at" IS NULL`.
- **Aliased tables are filtered again** — `table('users u')` / `table('users as u')` skipped the
  soft-delete filter and returned soft-deleted rows; the alias is now resolved.
- Notes: patch; no configuration or schema changes.

### 1.97.1 — Amadioha (Released 2026-12-03)
- **Request cleanup doesn't stop at the first failure** — every `RequestLifecycle` begin/end
  callback runs even when one throws, and `endRequest()` always resets request state (so a tenant
  pinned by a bound key can't carry into the next request on a long-running worker); the first
  failure is rethrown afterwards.
- `apikey:create --binding` is now covered by tests.
- Notes: patch; no configuration or schema changes.

### 1.97.0 — Amadioha (Released 2026-12-03)
- **Bindings** — an opaque `{type, id}` owner for API keys and webhook subscriptions; extensions
  give a type meaning through a `BindingProvider` tagged `bindings.providers` (tenancy owns
  `tenant`). One provider per type; `BindingRegistry` answers enforcing/current.
- **Bound API keys** — `create()`/`apikey:create --binding=type:id`; the provider confines the
  request during authentication on every route; refused = generic 401, conflicting selector = 403;
  rotation keeps the binding.
- **Bound webhook subscriptions** — immutable binding; events reach their binding's subscriptions
  plus unbound ones; the management API exposes and filters by `binding`.
- Notes: minor; two additive migrations (`auth/004`, `webhooks/002`). Existing keys and
  subscriptions unchanged.

### 1.96.0 — Alzirr (Released 2026-12-03)
- **Route switches** — boolean config keys that turn route groups on or off. Providers declare
  them in `register()` (`declareRouteSwitch()`), apps in `api.route_switches`; routes files use
  `$router->whenEnabled()`, attribute-routed controllers `#[WhenEnabled]`. Each value is part of
  the cached route table's signature, so a change in config or `.env` rebuilds the table.
- **`RESOURCE_ROUTES_ENABLED`** switches off the generic `/data/{table}` routes (and their docs).
- **Stale cached routes fixed** — the cookie session, upload and bulk routes are now switches;
  turning one off in `.env` no longer leaves its routes live under the route cache.
- Notes: minor; low risk. No default changes.

### 1.95.0 — Alya (Released 2026-12-03)
- **Row locks in the query builder** — `lockForUpdate()` and `sharedLock()` on
  `db($context)->table(...)` and `Model::query($context)` add `FOR UPDATE` / `FOR SHARE` on
  PostgreSQL, `FOR UPDATE` / `LOCK IN SHARE MODE` on MySQL, and nothing on SQLite, after
  `LIMIT`/`OFFSET`. `RowLock::clause()` gives hand-written SQL the same clause.
- **Locked reads skip the query cache** — `FOR SHARE` and `LOCK IN SHARE MODE` reads were cacheable
  and could come back without their lock.
- **`paginate()` on a limited query** — a query with both a limit and an offset produced invalid
  SQL; it now pages, keeps a lock clause last, and drops it from the count.
- Notes: minor; low risk for callers. `QueryStateInterface`, `SelectBuilderInterface` and
  `QueryBuilderInterface` gain methods, so only custom implementations of them need changes.

### 1.94.1 — Aludra (Released 2026-12-02)
- **Quieter production logs** — an ordinary boot is no longer a WARNING (only a boot of one second
  or more is, as "Slow framework boot"), a services-only `AppServiceProvider` no longer warns
  "Provider is not a ServiceProvider" on every boot, and "DI container initialized" is DEBUG.
- Notes: patch; no configuration changes. Log monitors keyed on "Framework boot completed" at
  WARNING should watch "Slow framework boot" instead.

### 1.94.0 — Aludra (Released 2026-12-01)
- **Every log file rotates** — the framework channel (`framework.log`, where exceptions go) wrote
  one ever-growing file; it now writes dated files pruned after `LOG_ROTATION_DAYS`.
  `logging.rotation.strategy` is read (`daily` or `monthly`), and the never-implemented `weekly`
  and `size` strategies and `max_size` are removed. Application errors reach `error.log`, which
  was never written because `app.log` stopped them.
- Notes: minor; moderate risk. Log file names and contents change by default: the existing
  `framework.log` stops growing and is left in place, and app errors move from `app-*.log` to
  `error-*.log`. Removes the unimplemented `weekly`/`size` strategies and `max_size`.

### 1.93.4 — Altais (Released 2026-12-01)
- **Logs stay out of the web root** — a relative `LOG_FILE_PATH` (the skeleton default,
  `storage/logs`) resolved from the working directory, so under PHP-FPM web requests wrote their
  logs to `public/storage/logs`, where they could be downloaded; log paths now resolve from the
  project root.
- Notes: patch; no configuration changes. Apps should move any logs already under
  `public/storage/logs` and check their access logs.

### 1.93.3 — Altais (Released 2026-12-01)
- **Mailer and HTTP client past known advisories** — `symfony/mailer` and `symfony/http-client` now
  require `^7.4.24`, closing six CVEs: `require_tls` bypass and STARTTLS reply injection in the
  mailer; credential leaks, ignored certificate pinning and proxy selection from request headers
  in the HTTP client.
- Notes: patch; no code or configuration changes. Apps update with
  `composer update glueful/framework -W` so the two Symfony packages can move too.

### 1.93.2 — Altais (Released 2026-12-01)
- **Constructor changes recompile the container** — an autowired service was signed by its class
  name alone, so a deploy that only added a constructor argument kept the old compiled container,
  which called that constructor with too few arguments; the signature now includes each autowired
  class file's modification time, found through Composer's class map without loading the class.
- Notes: patch; one stat per autowired service per boot. A constructor inherited from a parent
  class in another file is not covered; clearing `storage/cache/container` on deploy covers it.

### 1.93.1 — Altais (Released 2026-11-25)
- **Database-queue jobs run at most `maxAttempts` times** — the queue counted a delivery's attempt
  after handing the worker the job, so every failing job ran once more than allowed; the job now
  carries the attempt it is on, as the Redis driver's already did.

### 1.93.0 — Altais (Released 2026-11-25)
- **Resized images stored as files** — each copy made by `GET /blobs/{uuid}?width=…` is a file beside
  its image (local, S3, R2…) at `_variants/{uuid}/{version}/…`, kept until the image changes,
  instead of base64 in the app cache for seven days; `variant_disk` puts every copy on one disk.
- **A cap per image** — `max_stored_variants` (32) copies per version, so arbitrary sizes cannot fill
  the disk; past it a copy is served without being stored.
- **Copies made at upload** — opt-in `pregenerate`: an upload queues `GenerateBlobVariantsJob` for the
  configured widths and formats.
- **Cleanup** — purging a blob removes its copies; `blobs:variants:prune [--all]` removes the rest.
- Notes: minor; responses, headers and ETags unchanged. Copies now use disk instead of cache memory;
  pre-generation is off by default.

### 1.92.1 — Alshat (Released 2026-11-18)
- **Wildcard notification extensions run** — an extension declaring `['*']` was compared literally
  against the notification type and never ran; `'*'` now matches every type, named types still
  match exactly.
- **Channels receive the subject** — the dispatcher adds the notification's subject to channel data
  as `subject` unless the data sets one, so push channels get a title instead of sending an empty
  push.
- Notes: patch; no configuration changes. Pair with glueful/notiva 1.13.1, which sends FCM data
  values as strings.

### 1.92.0 — Alshat (Released 2026-11-10)
- **Public blobs can be cached for a year** — `GET /blobs/{uuid}?v=<version>` at a public blob's
  current version answers `public, max-age=31536000, immutable`; `BlobVersion::of()` gives the
  version, `UploadController::blobUrl()` adds it given the blob row, and the upload and info
  responses report it as `version`.
- **Private blobs stay out of shared caches** — a blob served because the request was signed in or
  signed answers `private, no-cache` instead of `public, max-age=86400`, so a CDN or proxy cannot
  hand it to anyone else.
- Notes: minor; two new optional settings (`UPLOADS_IMMUTABLE_CACHE_CONTROL`,
  `UPLOADS_PRIVATE_CACHE_CONTROL`). URLs without `v` keep the one-day cache.

### 1.91.7 — Alshain (Released 2026-11-05)
- **Range requests work on blobs from remote disks** — `GET /blobs/{uuid}` with a `Range` header no
  longer answers 500 on S3 and R2, whose read streams cannot seek; the stream reads forward to the
  start of the range instead. Players that open media with a range request, such as AVPlayer on iOS,
  can now play private audio and video.
- **Thumbnails of large images render** — resizing a source over the 2048px image limits no longer
  answers 422; the source only has to fit `uploads.image_processing.max_pixels`, which was defined
  but never read, and the requested size stays capped as before. Needs glueful/media 1.2.1.
- Notes: patch; no configuration or default changes. Sources up to 25MP can now be resized, and
  full downloads are unaffected.

### 1.91.6 — Alshain (Released 2026-11-03)
- **Login reports a confirmed email as verified** — the session user carries `email_verified_at`
  from the identity's claims, so the response's OIDC `email_verified` no longer reads `false` on
  every login; glueful/users 2.5.6 supplies the claim from the account row.
- Notes: patch; no configuration or default changes, the login response gains no new fields.

### 1.91.5 — Alshain (Released 2026-11-02)
- **Upload folders start at the bucket root** — a per-upload `path_prefix` on `POST /blobs` with an
  empty `uploads.path_prefix` no longer produces a key with a leading slash (an empty top-level
  "folder" in S3-style stores); with a base prefix the two are joined as before.
- Notes: patch; no configuration or default changes, uploads without a `path_prefix` are unaffected.

### 1.91.4 — Alshain (Released 2026-10-31)
- **Login events see the user on every login route** — `LoginResponseBuildingEvent::getUser()` is
  derived from the flat identity when a token or API-key provider login has no nested `user` object,
  so listeners that enrich the login response can always tell who signed in.
- Notes: patch; the login response body is unchanged, no configuration or default changes.

### 1.91.3 — Alshain (Released 2026-10-27)
- **Job retries and timeouts work** — a job's `getMaxAttempts()` is honoured (pushed `maxAttempts`
  still wins, `--tries` caps both); `queue:work --timeout` is enforced with pcntl (the job is released
  or failed and the worker exits for its process manager to restart).
- **`scaffold:job` writes jobs that keep their context**; the dead `--backoff`/`--timeout` and the
  fatal `--unique` options are removed.
- **Queued schema operations run** — `$schema->dropTable()` in a migration (and the MySQL/PostgreSQL
  column/index/foreign-key helpers) is flushed after each `up()`/`down()`.
- **Typed route/query fields** — strings are converted to the declared `int`/`float`/`bool` before
  validation (422 when they don't convert); `min:N`/`max:N` compare numbers and array counts too.
- Notes: patch; behaviour changes and the removed scaffold options are in the 1.91.3 Upgrade Notes.

### 1.91.2 — Alshain (Released 2026-10-27)
- **`db:seed` runs app seeders** — seeders generated by `scaffold:seeder` are built directly when no
  provider registers them (`Seeder::make()`), instead of failing with "Service not found".
- **`Model::factory()->create()` works** — factories use the app's model context set at boot;
  `Model::factory($count, $context)` and `Factory::withContext()` cover code outside a booted app.
- Notes: patch; additive API only (`Seeder::make()`, `Factory::withContext()`,
  `Model::getDefaultContext()`, optional `$context` on `factory()`), no configuration changes.

### 1.91.1 — Alshain (Released 2026-10-27)
- **`migrate:run` works in development again** — the development query monitor writes its query
  log under `<app>/storage/logs` (it was never given the app's context and resolved the framework's
  own folder under vendor/), creates the folder, and a failed log write never breaks the command.
- **Generators produce loadable code** — `scaffold:model` (app/Models, a real `--migration`),
  `migrate:create` (files named after their class), `App\Database\` factories/seeders and
  `db:seed` short names, `scaffold:test --feature`, `event:listener`.
- **Console commands keep the app's container** — 19 commands (`cache:*`, `extensions:*`, `install`,
  `serve`, `db:status`/`reset`/`profile`, `system:*`) no longer build a never-booted container.
- Notes: patch; no configuration or default changes.

### 1.91.0 — Alshain (Released 2026-10-27)
- **Security settings that were ignored now apply** — the `csrf` middleware is built from
  `config/security.php` (exempt routes match under the API prefix, tokens from login and
  `/csrf-token` validate), CORS origin patterns apply to real responses, and routes served from the
  route cache keep their `#[RequireScope]`, rate-limit and `#[Fields]` config (cache format v3).
- **Route attributes and auth do what they say** — `#[RateLimit]` / `->rateLimit()` and `#[Fields]`
  attach their middleware, stacked `#[RequiresRole]` is any-of, JWTs pass `#[RequireScope]` by their
  scopes, `requirePermission()` works Gate-only, and the core login can issue browser-session
  cookies.
- **The ORM works as named** — timestamps without casts, soft deletes, model events (with
  cancellation), `belongsToMany` eager loading and `sync()`, `withCount()`, `whereHas()` closures,
  and `paginate()` returning models; `AsEncryptedString` moves to `EncryptionService`.
- **Subsystems wired end to end** — webhooks (migration, event bridge, management routes, one
  signing scheme), `#[AsListener]`, scheduled notifications on their channels, failed-job pruning
  (`queue_maintenance`), the redis/database lock stores, file-cache tags, request/cache/query events.
- **Config that did nothing is removed or honoured** — unread keys removed (cache, lock, capabilities,
  tracing), `API_RATE_LIMITING_ENABLED` / `field_selection.enabled` / `LOG_LEVEL` / `TRACING_ENABLED`
  now take effect.
- Notes: minor with **breaking changes called out** (pre-public policy) — removed APIs
  (`Utils::buildSearchConditions()`, `FailedJobProvider` max-retries methods, `queue:scheduler`
  stub actions), ORM `paginate()['data']` is a model Collection, `forceDelete()` is permanent,
  `unique:`/`exists:` are enforced. Run `migrate:run` and `route:cache:clear`; apps with their own
  `config/schedule.php` must add `scheduled_notifications` and `queue_maintenance`. See the
  CHANGELOG Upgrade Notes and docs → Upgrading.

### 1.90.0 — Alsciaukat (Released 2026-10-11)
- **The file cache lives in the app's `storage/cache`, never under vendor/** — the cache service is
  built with the application context, the file driver reads `cache.stores.file.path`
  (`CACHE_FILE_PATH`) or falls back to `<app>/storage/cache`, and services that create a cache or a
  logger without a context use the one set at boot.
- **Writing `.env` keeps its mode and group** and leaves an unchanged file alone, so a web server
  that reads it through its group keeps access after an install or provision.
- Notes: minor; the framework config's default file-cache path changed (see Upgrade Notes). Both
  fixes matter where the web server and the deploy user are different users.

### 1.89.0 — Alsafi (Released 2026-10-11)
- **`queue:restart`** — every running worker exits after its current job, so its supervisor
  starts it on the code installed now. The signal is a timestamp in the cache, compared with each
  worker's own start: a worker started after it keeps running.
- **`QueueWorker` takes an optional `RestartSignal`** (registered by `QueueProvider`); without a
  cache store nothing is signalled and workers run as before.
- Notes: minor; additive, no configuration or default changes.

### 1.88.5 — Alrescha (Released 2026-10-07)
- **An after-commit callback that commits a transaction of its own no longer loops** — commit and
  rollback take a level's callbacks off the queue before running them, so the inner commit cannot
  find and re-run them (the request used to run until it was out of memory, after its data had
  committed).
- **A rollback callback's own transaction no longer runs the rolled-back work's after-commit
  callbacks.**
- Notes: patch; no configuration or default changes.

### 1.88.4 — Alrescha (Released 2026-10-05)
- **A resized image over 1MB is served after its first request** — the image route's variant
  cache no longer stores what the Redis driver cannot read back; an unreadable entry is a miss.
- **The serializer enforces its size limit when writing**, not only when reading, and the Redis
  driver answers `false` from `set()` for a value it cannot store, as the file driver did.
- Notes: patch; no configuration or default changes. A variant over the cache limit is served
  uncached (rendered on each request).

### 1.88.3 — Alrescha (Released 2026-10-03)
- **Extension changes made over HTTP take effect under OPcache** — the extension list and cache
  writers invalidate the files they write, so a PHP-FPM worker that enables an extension rebuilds
  the cache from the new list, and the next request boots with it.
- Notes: patch; no configuration or default changes. A change made from the CLI still reaches
  PHP-FPM when OPcache next checks the file (or after a reload, with `validate_timestamps=0`).

### 1.88.2 — Alrescha (Released 2026-10-03)
- **The extension-state lock is a file lock on every driver** — it guards files, so it needs no
  database: `extensions:cache` works in a fresh project (`composer create-project`) before `.env`
  is filled in. Re-entrant within a process.
- Notes: patch; no configuration or default changes. `ExtensionStateMutex::within()` still accepts
  its `$db` argument and ignores it.

### 1.88.1 — Alrescha (Released 2026-10-03)
- **A state-lock timeout is lock contention** — `ExtensionStateMutex` throws
  `LockContentionException` when another change to the extension list is still running, and the
  schema executor records that `enable()` or `disable()` as failed instead of leaving it running.
- Notes: patch; no configuration or default changes. The exception is still a `RuntimeException`.

### 1.88.0 — Alrescha (Released 2026-10-03)
- **Route tables keyed by application state** — `ApplicationContext::setRouteSignatureInput()`
  adds state to the compiled route table's signature, so a table compiled under one state is
  rejected by a context booted under another, cold cache included.
- **One lock for every enabled-list change** — `extensions:enable`, `extensions:disable`,
  `extensions:cache` and the schema executor hold `ExtensionStateMutex` from reading the list
  through rebuilding the cache; applications that write the list take it with
  `ExtensionStateMutex::within()`.
- **A locked cache rebuild** — `ExtensionManager::rebuildCache()`, which `extensions:cache` uses.
- Notes: minor; additive, no configuration or default changes. The lock is a PostgreSQL advisory
  lock on `glueful:extension-state`, or a file lock on other drivers.

### 1.87.0 — Alrakis (Released 2026-09-22)
- **Every response carries baseline security headers** — `nosniff` and a referrer policy are
  added at the response chokepoint wherever a response set none, JSON APIs and `/api-docs`
  included.
- **Uploads keep their promises** — images are stripped of EXIF, XMP, IPTC and comments as
  `uploads.security.strip_exif` said; deleted blobs are purged after a grace period
  (`blobs:purge`, the `blob_purge` job); a resized image follows its blob when the file changes.
- **Text search folds case everywhere and matches literally** — `whereContains()`,
  `orWhereContains()`, `whereStartsWith()`, `whereEndsWith()` lower-case both sides and escape the
  term; search and the text filters use them.
- **Unconfigured mail reads as unconfigured** — no default SMTP host or sender.
- **Console honesty** — a name two commands claim is logged, a discovered command gets the booted
  container, and a command a framework upgrade adds appears in production.
- Notes: minor; see the Upgrade Notes — set `MAIL_HOST`/`MAIL_FROM`, list `blob_purge` in an app's
  schedule, image metadata is stripped by default, `WhereClauseInterface` gains four methods.
  `Utils::buildSearchConditions()` is deprecated (removal in 1.88).

### 1.86.2 — Alpherg (Patch, Released 2026-09-22)
- **An empty array in config adds nothing again** — 1.86.0 let a list replace the list below it,
  and `[]` counts as a list: a package's `'source_roots' => []` wiped the uploads root another
  package contributed. `[]` leaves the value below alone; non-empty lists still replace.
- Notes: patch; no migration. Fixes a 1.86.0 regression.

### 1.86.1 — Alpherg (Patch, Released 2026-09-22)
- **A job that releases itself is retried** — the worker runs a driverless copy of the job class,
  so a job's own `release($delay)` requeued nothing and the queue deleted the row; a failed
  webhook delivery sat at "retrying" for ever. `DatabaseJob` and `RedisJob` carry out the release
  with the delay the job asked for.
- Notes: patch; no migration. Jobs that scheduled their own retry now run again.

### 1.86.0 — Alpherg (Released 2026-09-22)
- **Webhooks deliver** — both enqueue paths handed the queue a job object and failed every time;
  deliveries go with their subscription, `api.webhooks.cleanup` is honoured (`webhook:cleanup`,
  a daily job), and a test send is refused for private addresses.
- **Failed queue jobs have a way back** — `queue:failed`, `queue:retry`, `queue:forget` and
  `queue:flush` over a `FailedJobStore` contract the database and Redis drivers implement;
  `FailedJobProvider` works against the stock table.
- **Data you store is what you get back** — an ORM-created model carries its real id (every
  auto-increment model came back as 1), bound values are never refused as "SQL", the scheduled
  backup reads the stock config and fails loudly, and two workers never claim one job.
- **Config says what it does** — app config lists replace the framework's instead of merging by
  position; dead keys are gone; scheduled jobs get their settings; `security:check` runs the
  checks it reports; `permissions:diff` counts middleware-enforced permissions.
- Notes: minor; see the Upgrade Notes — config lists now replace, `security:check` can fail where
  it passed, and the backup needs `pg_dump`/`mysqldump`. `FailedJobProvider::setMaxRetries()` and
  `getMaxRetries()` are deprecated (removal in 1.88).

### 1.85.8 — Alphard (Patch, Released 2026-09-15)
- **A scheduled framework job never fails its tick on the logger lookup** — with their context
  restored in 1.85.7, the five shipped jobs resolved `LogManager` from the container unguarded,
  and a container that binds none (a skeleton install) failed every due tick with
  `Service 'Glueful\Logging\LogManager' not found`. One guarded lookup, shared by the five,
  falls back to the static instance.
- Notes: patch; no migration.

### 1.85.7 — Alphard (Patch, Released 2026-09-15)
- **Scheduled framework jobs keep the application context** — five shipped jobs overrode the
  constructor without the context parameter and dropped what `JobHandlerResolver` handed them;
  the notification retry job failed every tenth minute on a fresh install. All five forward it.
- Notes: patch; no migration.

### 1.85.6 — Alphard (Patch, Released 2026-09-13)
- **SVG blobs with a width hint serve the original** — every `image/*` blob took the resizer,
  whose raster validator refused SVG with a 422; only JPEG, PNG, GIF and WebP take the variant
  path now.
- Notes: patch; no migration.

### 1.85.5 — Alphard (Patch, Released 2026-09-13)
- **Empty tokens are a failed login, never a session** — a swallowed token-generation failure
  stored a session with a refresh token of `""`, whose constant hash made every later login a
  409. Guarded in the token manager and the refresh-token store; the cause is logged.
- **Unique-constraint violations are reported at warning** with the driver's detail.
- Notes: patch; a poisoned `auth_refresh_tokens` row from an affected install must be deleted once.

### 1.85.4 — Alphard (Patch, Released 2026-09-12)
- **Config-declared scheduled jobs run** — the in-memory registration only returned the handler
  class name, so `queue:scheduler run` executed nothing for `config/schedule.php` jobs; they now
  resolve and run their handler like database jobs, `enabled => false` is honoured, and the
  command hands the scheduler the booted context. `queue:scheduler list` tolerates a missing
  `enabled` key.
- Notes: patch; jobs an app believed were running may start running — review `config/schedule.php`.

### 1.85.3 — Alphard (Patch, Released 2026-09-12)
- **The boot environment comes from `env('APP_ENV')`** — `Framework::create()` and console
  commands read `$_ENV` alone, so a process-exported `APP_ENV` (CI, containers) was ignored and
  a CLI run booted as the wrong environment, compiling an extension cache with the wrong list.
- **The extension cache is stamped with its environment** — a cache compiled under another
  environment is not consumed outside production; bare-list caches still load.
- Notes: patch; skeleton bootstraps pass `env('APP_ENV', 'development')` to `withEnvironment()`.

### 1.85.2 — Alphard (Patch, Released 2026-09-12)
- **`env()` reads the real process environment** — `$_ENV`, then `$_SERVER`, then `getenv()`.
  Real environment variables were invisible under PHP's default `variables_order` and skipped
  by Dotenv, so CI jobs and containers that export `DB_*` fell to the sqlite default for the
  first connections of a fresh install.
- Notes: patch; tests that need a key absent must also `putenv('KEY')`.

### 1.85.1 — Alphard (Patch, Released 2026-09-12)
- **`migrate:run` adopts previous sources with nothing pending** — the early "No pending
  migrations" return skipped adoption; `adoptPreviousSources()` is public and runs first.
- Notes: patch; no behaviour change for lanes without `previous_sources`.

### 1.85.0 — Alphard (Minor, Released 2026-09-12)
- **`previous_sources` on migration descriptors** — a lane declares the source names its files
  were recorded under before (an app that became a package, a renamed package, a split lane);
  rows under them count as applied and are adopted under the current source on the next run.
  Manifest key and a new `loadMigrationsFrom()` argument. First consumer: Thallo's core package.
- Notes: minor for the new optional key; no behaviour change without it.

### 1.84.0 — Alnitak (Minor, Released 2026-09-11)
- **The API reference has a configurable path, default `/api-docs`** — `documentation.route_prefix`
  / `API_DOCS_PATH` drives the route group, the spec URL in every generated UI page,
  `app.urls.docs` and the printed URL. It was `/docs`, hard-coded four times, colliding with an
  application's own documentation. `ApiDocsPath` is the single resolver.
- Notes: minor for the changed default; `API_DOCS_PATH=/docs` restores the old address.
  Regenerate the UI page after upgrading.

### 1.83.4 — Alnilam (Patch, Released 2026-09-11)
- **Mounted SPA documents may frame themselves and their own `blob:` documents** — the
  document CSP had no `frame-src`, so `default-src 'self'` refused a `blob:` iframe the page
  minted itself (an admin previewing its rendered chrome). `frame-src 'self' blob:` added;
  no third-party origin, `frame-ancestors 'self'` unchanged.
- Notes: SPA document responses only; low risk. A mount's explicit `csp` override is untouched.

### 1.83.3 — Alnilam (Patch, Released 2026-09-09)
- **Production container compiled once, atomically, under a signed name** — every FPM
  worker used to compile and rewrite one shared artifact per boot (783 KB per request,
  half-written files falling back to the runtime container, stale OPcache copies surviving
  deploys). `DefinitionSignature` names `CompiledContainer_<signature>.php`; writes are
  temp+rename; `container:compile` output carries the signature and is used only when it
  matches the boot's definitions.
- Notes: production boot path only; low risk. Old `CompiledContainer.runtime.php` and
  unsigned precompiled artifacts are ignored/pruned.

### 1.83.2 — Alnilam (Patch, Released 2026-09-08)
- **Installer publishes written credentials to the process** — on a fresh `create-project`
  the operator's typed credentials reached `.env` but not the running process, so migrations
  opening their own connection (pack permission seeds, Aegis's role seed) failed against the
  sample placeholders. The Installer now sets them on the live environment and drops the
  cached `database` config via the new `ApplicationContext::forgetConfig()`.
- Notes: installer-only; low risk.

### 1.83.1 — Alnilam (Patch, Released 2026-09-08)
- **Production recommendations log once per boot cache** — PHP-FPM boots per request, so
  every applicable `[security] RECOMMENDATION` (an empty `CSP_HEADER`, say) hit the error
  log on every request. `RecommendationLog` keeps a marker under the app's `storage/cache`;
  the same set stays silent until it changes or the cache is cleared. Warnings unchanged.
- **Recommendations no longer degrade the config health check** — `HealthService::checkConfiguration()`
  turned every production recommendation into its `warning` status, so a deliberately
  configured host looked unhealthy to monitors. Recommendations now ride along under a
  `recommendations` key with the status left `ok`; production warnings still fail the check.
- Notes: logging and health payload only; low risk.

### 1.83.0 — Alnilam (Minor, Released 2026-09-08)
- **`CSP_HEADER` is honoured** — sent verbatim as `Content-Security-Policy` from the
  `Application::handle()` chokepoint on every response that does not already carry a policy;
  mounted SPA documents and explicit controller headers keep precedence. The variable had
  shipped in every `.env.example` and been recommended at production boot without being read.
- **`CSP_REPORT_ONLY=true`** sends the same value as `Content-Security-Policy-Report-Only` so
  operators can audit before enforcing. No nonces; HSTS/CORP/COOP untouched.
- **Honest production recommendation** — the boot message now says what an empty value means
  and how to fill it.
- Notes: minor for the new env var; behaviour changes only for hosts that already had a
  non-empty `CSP_HEADER` (previously ignored, now sent). Empty remains a no-op.

### 1.82.3 — Alnasl (Patch, Released 2026-09-07)
- **`router.php` serves deep links under a mounted SPA** — the built-in server resolved
  `/admin/setup` to the directory index `admin/index.html` with `PATH_INFO=/setup`, and
  Symfony stripped `/admin` as a base path; the script now presents the front controller like
  nginx/Apache do (`SCRIPT_NAME`/`PHP_SELF`/`SCRIPT_FILENAME` = `index.php`).
- Notes: local-development only (`php -S`); low risk.

### 1.82.2 — Alnasl (Patch, Released 2026-09-07)
- **Mounted SPA documents get a document CSP** — `SpaMountController` applied the static-asset
  header set (`style-src 'self'`) to index.html, stripping every runtime-injected style from a
  built front-end (a primary button with no background). index.html now carries
  `SecurityHeaders::defaultDocumentHeaders()`; assets keep the strict set; `serveFrontend()`
  takes a `csp` option per mount.
- Notes: behaviour-restoring for every served SPA; low risk.

### 1.82.1 — Alnasl (Patch, Released 2026-09-07)
- **Boot-time re-pins reach the compiled container** — `Glueful\Container\RebindableContainer`
  (implemented by the runtime `Container` and every compiled container) gives `load()` a home
  that providers can guard on; loaded definitions win over compiled ones. Without it, 1.82.0's
  working compiler made every `instanceof Container`-guarded re-pin silently no-op in production.
- **Compiled autowiring mirrors the runtime autowirer** for optional (nullable/defaulted)
  dependencies and for object defaults built in the initializer.
- Notes: behaviour-restoring for apps that re-pin at boot; low risk.

### 1.82.0 — Alnasl (Minor, Released 2026-09-07)
- **The compiled container works for real applications** — static factories compile to
  direct calls; closure/instance factories and live objects (the `ApplicationContext`) become
  runtime-injected slots hydrated by `ContainerFactory`; the self-reference compiles to
  `$this`. Every production boot used to log a compile failure and run the runtime container.
  Artifacts move to the app's `storage/cache/container` (never the framework dir or `/tmp`).
- **Quiet, self-bootstrapping first run** — `InstallState::isInstalled()` (all three security
  keys present). Until then, production skips boot-time security validation and extension
  discovery resolves live once and writes the cache; installed hosts are unchanged.
- **`FORCE_HTTPS` recommendation** no longer fires when unset in production (unset = enabled).
- Notes: minor for the behaviour change on never-installed production checkouts and the new
  compiled-container plumbing; installed hosts see only the compiled container engaging.

### 1.81.2 — Alnair (Patch, Released 2026-09-07)
- **Production command manifest is app-owned and validated** — the cached command list lived
  in the framework package's own `storage/cache` (absent in a dist install), so every host
  shared one `/tmp/glueful_commands_manifest.php` and trusted it verbatim. A manifest from an
  older framework on the same host fed phantom command classes into every production boot:
  compilation failed and resolving the tagged commands threw a 500 from the console. Now under
  the app's `storage/cache` (per-user, per-version temp fallback), re-validated on load, and
  rediscovered when stale; `commands:clear` retires the legacy locations.
- Notes: behaviour-restoring; low risk. Surfaced on thallo.dev's VPS.

### 1.81.1 — Alnair (Patch, Released 2026-09-07)
- **Cached providers get `register()`** — `discover()` returned straight after loading the
  extension cache, so `register()` only ran on live discovery and never in production (where
  the cache is mandatory). Console commands and runtime bindings registered there vanished on
  every production boot. `registerProviders()` now runs on both paths.
- Notes: behaviour-restoring; low risk. Surfaced by Thallo's first production-mode install.

### 1.81.0 — Alnair (Minor, Released 2026-09-06)
- **Boot profiler dump is opt-in and best-effort** — every boot used to write a hard-coded
  `/tmp/boot_profile.log`; on any host where another OS user had created the file first
  (a second site, or a root CLI run followed by the site user), the denied write became a
  fatal `ErrorException` and nothing — including first-run provisioning — could boot.
- New `BOOT_PROFILE_LOG` env var: `true` for a per-user file under the system temp
  directory, an explicit path, or unset (default) for no dump. A dump that cannot be
  written is skipped silently; the structured summary still reaches the logger.
- Notes: minor for the new env var and the changed default (no dump); low risk — no
  framework code read the file.

### 1.80.2 — Almach (Patch, Released 2026-08-19)
- **Untouched migration sources classify Pending, never Divergent** — `AdoptionState` gains
  `Pending`; a source with zero receipts whose effects are absent or unverifiable is simply
  not migrated yet (the healthy state of every disabled extension's schema), so
  `migrate:verify` stops failing healthy installs and the documented
  `migrate:run && migrate:verify` upgrade chain works for hosts shipping disabled engines.
- Divergent now strictly means conflict (partial receipts with absent/unverifiable effects);
  the zero-receipts-with-effects-present adoption path stays Adoptable.
- Notes: classification-only; low risk.

### 1.80.1 — Almach (Patch, Released 2026-08-18)
- **`extension_operations.operation` widened to 32 chars** — 1.80.0's protected migration
  lane records `protected_migrate` (17 chars) into a column created as `string(16)`; fine on
  SQLite (ignores varchar lengths) but a hard 22001 truncation on PostgreSQL. A width
  tripwire test pins operation/status values against the declared DDL.
- Notes: the create-migration's checksum changes — a database provisioned on exactly 1.80.0
  reports it Divergent; re-provision or repair by hand.

### 1.80.0 — Almach (Minor, Released 2026-08-18)
- **Schema custody closure** — the framework half of schema-on-enable completes. Installer
  provision is a complete locked pass over the global-source snapshot (app path + every
  manifest core descriptor in one custody sequence; failed migrations are FAILED install
  steps naming the basename, never quiet successes).
  `ExtensionSchemaExecutor::migrateProtected()` gives protected providers a migration lane
  under enable-grade custody without touching extension state or the provider cache.
  Manifest declaration is UNCONDITIONAL: a provider owned by an installed Glueful package
  that declares no `extra.glueful.migrations` manifest cannot register migration paths at
  all (the planned opt-in flag never shipped — strictness is the contract, not host policy).
- **Removed (breaking, called out):** the legacy-alias receipt machinery (`legacyAliases`,
  `ReceiptNormalizer`, `migrate:normalize-receipts`, alias-divergence readiness) — it
  existed solely for beta-era pre-manifest ledgers; none remain supported.
- Notes: breaking for hosts leaning on 1.79's legacy seams (none known to exist) — the
  undeclared-package append and the alias machinery are both gone; the ownerless app-local
  append lane is permanent.

### 1.8 (Minor)
- Queue/workers: improved autoscaling rules; per‑queue budgets; graceful drain; health endpoints.

### 2.0 (Major; tentative)
- Planned only if a fundamental contract change is justified (e.g., core interface shifts). Otherwise continue 1.x with incremental improvements.

## Cross‑Repository Goals
- API Skeleton (glueful/api‑skeleton)
  - Smoke tests and deploy templates; default Redis queue; Docker/Helm examples.
- Docs (glueful/docs)
  - Publish and maintain cookbook sections (setup, routing, DI DSL, uploads, security, observability) alongside releases.

## Contribution & Coordination
- Issues/PRs: use labels `roadmap`, `epic`, `rfc`, `good‑first‑issue`.
- Proposals: open a Discussion or RFC issue outlining goals, scope, risks, and acceptance criteria.
- For potentially breaking changes, follow `BREAKING_CHANGE_PROCESS.md`.
- CI required checks (for PR merge):
  - "PHP CI / Lint & Style"
  - "PHP CI / PHPUnit (PHP 8.3)" (and PHP 8.4 optional)
  - "PHP CI / PHPStan"
  - "PHP CI / Security Audit" (optional)

This document is intentionally concise; detailed designs will be tracked per issue/RFC.
