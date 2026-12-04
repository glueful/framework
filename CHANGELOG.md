# CHANGELOG

All notable changes to the Glueful framework will be documented in this file.

The format is based on Keep a Changelog, and this project adheres to Semantic Versioning.

## [Unreleased]

## [1.101.0] - 2026-12-04 — Anser

Field-selection limits on every route; dead code and unused parameters cleaned up.

### Fixed

- **A controller that type-hints `FieldSelector` gets the configured limits.** On a route without the `field_selection` middleware, the router built the selector with hardcoded limits (depth 6, 200 fields, 1000 items, not strict) and ignored `api.field_selection`. An app that lowered those limits was not protected on such routes. The router now reads `strict`, `maxDepth`, `maxFields` and `maxItems` from `api.field_selection`, as the middleware does.

### Deprecated

- Constructor and setter parameters that were accepted but never used are now marked `@deprecated` and will be removed in the next major version. They still accept values and do nothing, as before: `AuthenticationService` `$passwordHasher`, `RefreshService` `$sessionRepository`, `CircuitBreaker` and `RecoveryManager` `$config`, `ExtensionsController` `$extensions`, `ExecutionPlanAnalyzer` `$context`, `QueryBuilder` `$resultProcessor`, `Lock` `$ttl` (the TTL is applied to the underlying Symfony lock), `StreamingIterator` `$bufferSize`, `PermissionManager` `$sessionCacheManager`, `FailedJobProvider` `$maxRetries`, and `Projector`'s `$strictDefault`, `$maxDepthDefault`, `$maxFieldsDefault` and `$maxItemsDefault` (the limits that apply are on `FieldSelector`, built from `api.field_selection`).

### Internal

- PHPStan no longer ignores unused private methods and written-but-never-read properties across the codebase. The 37 findings that ignore was hiding are fixed: dead properties and private methods are deleted, and parameters kept for compatibility are deprecated (above). `CacheMaintenanceTask` no longer opens a cache connection it never used, so constructing it no longer fails when Redis or Memcached is down.

### Upgrade Notes

- If you lowered `api.field_selection` limits, they now also apply to controllers that inject `FieldSelector` on routes without the `field_selection` middleware: a deeper or wider selection is rejected there, and lists are capped at `maxItems`.
- Deprecated parameters still accept values and have no effect, as before. Stop passing them before 2.0.

## [1.100.0] - 2026-12-04 — Angetenar

Framework logging through PSR-3, honest scheduler results, SQLite identifier quoting, pool session isolation.

### Added

- **`Glueful\Logging\FrameworkLogger::for(?ApplicationContext)`** returns the logger framework internals report through: the container's PSR-3 logger when one is bound, otherwise the new **`ErrorLogLogger`** (a PSR-3 logger that writes `[glueful.<level>] message {context}` to `error_log()`).

### Changed

- **Framework internals log through PSR-3.** About 200 direct `error_log()` calls in runtime code (auth, session caching, routing, cache nodes and services, queue jobs, the scheduler, the connection pool, the schema builder, the query monitor, doc generation, extensions) now go through `FrameworkLogger`, with a static message, the dynamic values in the context array, and a real level. They reach the application's log channels instead of PHP's error log. The remaining `error_log()` calls are in code that runs before a logger exists or is itself part of logging. `ConnectionPool` and `Glueful\Events\EventDispatcher` accept an optional `LoggerInterface`. Along the way, the connection pool no longer logs the full DSN when a connection fails, and the duplicate-query warning no longer logs bound parameter values.
- **`JobScheduler::runDueJobs()` and `runAllJobs()` return one result per job** (`list<array{job, ok, error}>`) instead of `void`, and `runDueJobs()` keeps going after a failing job instead of skipping every job after it. The scheduler used to `echo` its progress to stdout; it now logs it. `queue:scheduler run` prints a ✓/✗ line per job and exits non-zero when any job failed.

### Fixed

- **Scheduled jobs the scheduler refused to run were recorded as successful.** A database or config job whose handler was rejected (bad payload signature, not a `JobInterface`, no `handle()` method) returned `false`, which the scheduler logged as "Executed" and recorded as a success, advancing `next_run`. It now fails the run and records the error.
- **API metrics are no longer lost when the batch insert fails.** `ApiMetricsService::flushMetrics()` clears the pending queue before inserting, and caught a failed insert on the spot, so the outer handler that puts the batch back never ran. A failed insert now leaves the batch pending for the next flush.
- **An extension routes file that throws stops the boot in production too.** `ServiceProvider::loadRoutesFrom()` still logged and carried on in production, so that extension's routes were silently missing. That contradicted the fail-fast boot of 1.99.0.
- **`SendNotification`** logged "Fallback notification queued" when a delivery with a `fallback` failed, but nothing was queued. It now logs that fallback delivery is not implemented.
- **SQLite: a misspelled column fails instead of becoming a string.** SQLite treats a double-quoted name that matches no column as a string literal, and the SQLite driver and schema generator quoted identifiers with double quotes. So a typo silently became a constant: `select(['statsu'])` returned the text `statsu`, `where('statsu', '=', 'statsu')` matched every row, and `CREATE INDEX` indexed a constant expression. SQLite identifiers are now quoted with backticks, which are always identifiers, so a misspelling fails with "no such column". This covers the query builder (`SQLiteDriver::wrapIdentifier()`, upserts), the schema generator, the schema introspector, CHECK-constraint column renames, and the seeder's SQLite truncate. Embedded backticks are doubled, so a name cannot end its own quoting (the old double-quote wrapping did not escape at all). The new `SQLiteDriver::quote()` quotes one name.
- **Connection pool: one failed session reset no longer turns session reset off for the whole pool.** Any exception from PostgreSQL's `DISCARD ALL` on release (a dropped connection, a timeout) disabled the reset for the pool's lifetime, so every later borrower could see the previous borrower's session state (`SET` values, temporary tables, prepared statements). Now only a server that rejects the statement as unsupported (SQLSTATE `0A000` or a syntax error) turns it off; any other failure, or a failed `search_path` reapply, retires that one connection instead of pooling it.
- **Connection pool: MySQL no longer sends `RESET CONNECTION`.** It is not an SQL statement: MySQL's session reset is the `COM_RESET_CONNECTION` protocol command, which PDO does not expose. The statement failed with a syntax error on the first release, which switched session reset off for the pool. Pooled MySQL connections now keep session state between borrowers (user variables, temporary tables, session `SET`s), as they effectively did before; only the rollback of an open transaction on release is guaranteed. This is now documented on `ConnectionPool`.

### Internal

- PHPStan now analyses `src/helpers.php` (it was excluded); the 17 level-8 findings there are fixed.

### Upgrade Notes

- Log lines from framework internals move from PHP's error log to the application's logger. Anything that scraped `error_log` output for them should read the application log.
- Code that called `JobScheduler::runDueJobs()` or `runAllJobs()` still works; they now return results instead of `void`. A cron entry running `queue:scheduler run` now exits non-zero when a job fails.
- An extension whose routes file throws now stops the app in production, as other boot errors have since 1.99.0.
- On SQLite, a query or migration that referenced a missing column used to run, quietly comparing against or indexing the column name as text. It now fails with "no such column". Fix the column name.
- Tests that compare SQLite SQL text from `toSql()` or the schema generator see backticks instead of double quotes. Existing tables are unaffected: the table-rebuild scanner reads all quoting styles.
- MySQL connection pools do not reset session state between borrowers. Don't rely on session variables or temporary tables being cleared when a pooled connection is released.

## [1.99.1] - 2026-12-04 — Anadolu

Silent schema failures and noisy logs.

### Fixed

- **`SchemaBuilder::addIndex()` and `addForeignKey()` throw when the DDL fails.** Before, they caught the error, wrote it to `error_log`, and returned as if they had succeeded, so a migration could finish without the index or constraint it asked for. They now throw `RuntimeException` (with the driver error as previous), like `alterTable()` and `execute()` already did. `dropIndex()` and `dropForeignKey()` keep their `bool` result.
- **`SchemaBuilder::addForeignKey()` creates the constraint on SQLite.** It ran through a bare alter builder that never executed the DDL there, so it was a silent no-op. It now goes through `alterTable()`, which rebuilds the table on SQLite, and it honours the definition's `name`.
- **No session IDs in the error log.** `SessionCacheManager` wrote `Session stored successfully with ID: … for user: …` to `error_log` on every login. The line is removed.
- **`RequestUserContext`** no longer dumps cache stats to `error_log` from its destructor when `app.debug` is on. That was the stray `RequestUserContext stats:` output in test runs.
- **`auth` middleware** no longer decodes the session's stored JWT a second time after the provider has verified the request's token. The stored-expiry check (`expires_at`) is unchanged.

### Upgrade Notes

- A migration calling `$schema->addIndex([...])` or `$schema->addForeignKey([...])` whose DDL fails now stops with an exception instead of continuing. On SQLite, `addForeignKey()` now actually adds the constraint, so existing rows must satisfy it.

## [1.99.0] - 2026-12-04 — Anadolu

Fail-fast boot, no process-wide session reads.

### Changed

- **Boot fails fast.** An error while loading routes or attribute controllers, initializing auth providers, discovering extensions, or constructing, registering or booting an extension provider now stops the boot in every environment. Before, `Framework` caught these errors, wrote one `error_log` line, and served a half-booted app: routes missing, auth half set up, or every provider after the failing one left unbooted (their routes, menus and listeners silently absent). In production, `ExtensionManager` also logged and skipped a failing provider. A provider failure is rethrown as a `RuntimeException` that names the provider and the phase, with the original error as its previous exception. Writing the route cache is the one step that stays non-fatal, since it is only an optimisation.
- **No process-wide session reads.** `TracingMiddleware` takes `enduser.id` from the request's `auth.user.uuid` attribute instead of `$_SESSION['user_uuid']`. The audit user resolver in `CoreProvider` and `LogManager`'s auth context no longer fall back to `$_SESSION`. In a long-running worker that state is shared across requests; nothing in the framework writes it.
- **`SecureSerializer`** drops allow-list entries for classes that do not exist: the RBAC extension models and `Glueful\Models\User`, `UserProfile`, `Glueful\Auth\SessionData` and `Glueful\Cache\CacheMetadata` from `forCache()`. Extra classes are still allowed per call (`unserialize()`'s `$additionalAllowedClasses`) or per instance (`addAllowedClass()`).

### Fixed

- Running the framework's own CLI from its checkout no longer loads the framework's route files twice ("Route already defined for GET:/health"). The base path is the framework there, so its `routes/` directory was loaded as app routes too. Under the old swallowing boot this left the CLI with a partial route table.

### Upgrade Notes

- **A boot error now stops the app instead of degrading it.** Check your error log for lines that start with `HTTP layer initialization failed`, `Auth initialization failed`, `Extensions discovery failed`, `Extensions boot failed`, or `[Extensions] Provider failed during`. Each one is a failure that is now fatal. In particular, a provider whose `boot()` queries the database or cache will stop the boot while that service is down; move such work out of `boot()` or make it lazy.
- Code that put the user id in `$_SESSION['user_uuid']` / `$_SESSION['user_id']` for tracing or audit attribution should rely on the `auth` middleware's `auth.user.uuid` request attribute instead.

## [1.98.2] - 2026-12-04 — Amansinaya

Auth, JWT and encryption correctness fixes.

### Fixed

- **Encryption:** an encrypted empty string can be decrypted again. `encrypt('')` produced a valid payload (zero-byte ciphertext plus the GCM tag), but parsing rejected the empty ciphertext, so `decrypt()` threw `DecryptionException` and `isEncrypted()` returned `false`.
- **`auth` middleware:** credentials are read from the request being handled first: the Bearer token, then the API key. `TokenManager`'s server-level lookup (the container's `RequestContext`, `getallheaders()`, `apache_request_headers()`) is now only a last resort. It is skipped when `APP_LONG_RUNNING=true`, where those globals can belong to a previous request. Before this change, a request handled without a bound container (a programmatic `$app->handle($request)`) was refused with "Authentication error occurred" even when it carried a valid Bearer token, because `TokenManager` threw before the request was checked.
- **`auth` middleware:** the `catch (\Error)` fallbacks around `authenticateWithProviders()` and `isAdmin()` are removed. They were written for methods that might not exist, but both always do, so the catches only hid real `TypeError`s by falling back to weaker checks.
- **`JWTService::setContext()`** clears the cached key and algorithm, so switching contexts no longer keeps signing and verifying with the previous context's key.
- **`JWTService::decode()`** allows 60 seconds of clock drift on `iat` and `nbf`, so tokens issued by a node whose clock runs slightly ahead are no longer rejected. `exp` is unchanged.
- **`JWTService::signRS256()`** throws on a JSON encoding failure instead of signing an empty segment.

### Changed

- **`auth` middleware logs and events:** the `token_prefix` field (the first 10 characters of the credential) is replaced by `token_fingerprint`, the first 12 hex characters of its SHA-256. For API keys and opaque tokens the prefix was a real share of the secret. This affects the auth success and failure log lines and the `HttpAuthSuccessEvent` payload.

### Internal

- PHPStan now reports unmatched ignore patterns (`reportUnmatchedIgnoredErrors: true`). The 16 dead patterns are removed, including the ones for the removed `EmailNotificationProvider` and `Glueful\DI\Container` classes and the broad `mixed`/array-offset ignores, which no longer matched anything. A stale inline ignore in `SeedCommand` is removed too.
- Clean under PHPStan 2.4.0: `WebhookDispatcher` drops a context null check that an earlier guard already makes redundant, `SqliteSchemaIntrospector` builds its foreign-key column lists as lists, and `ExtensionResolver` types its topological-sort state.
- `phpunit.xml.dist` sets `DB_DRIVER` (which `config/database.php` reads) instead of the unused `DB_CONNECTION`.
- `composer.json`: the stray comma after `prefer-stable` is removed.

### Upgrade Notes

- If a log pipeline or an `HttpAuthSuccessEvent` listener reads `token_prefix`, switch it to `token_fingerprint`. The fingerprint is stable for a given credential, so it still correlates requests.
- Apps on a long-running runtime (`APP_LONG_RUNNING=true`) whose server strips the `Authorization` header before PHP sees it must forward it (for example `CGIPassAuth On` on Apache). The middleware no longer falls back to the process-wide header functions there.

## [1.98.1] - 2026-12-04 — Amansinaya

API-key requests through the `auth` middleware.

### Fixed
- **An `X-API-Key` header alone authenticates through the `auth` middleware.** The middleware's
  credential check looked only for a Bearer token (or the opt-in query token) before running the
  providers, so a request carrying only `X-API-Key`, or `Authorization: ApiKey <key>`, was refused
  with "Authentication required" even though the `api_key` provider reads both. When `api_key` is
  among the middleware's providers, those sources (and `?api_key=` when
  `security.api_keys.allow_query_param` is on) now count as credentials. An unknown key now gets
  "Invalid credentials" rather than "Authentication required".
- **API-key requests get `auth.user.uuid`.** It was set only by the auth enricher, from the
  session or JWT, so key requests had `auth.user` but no `auth.user.uuid`. The middleware now
  fills it from the authenticated identity when the enricher didn't.

### Added
- `ApiKeyAuthenticationProvider::apiKeyFromRequest(Request, bool $allowQueryParam)`: the key a
  request carries, from the sources the provider reads.

## [1.98.0] - 2026-12-04 — Amansinaya

Multi-condition join ON clauses, plus join-binding and `hasJoins()` fixes.

### Added
- **Multi-condition join ON clauses.** `join()`, `leftJoin()` and `rightJoin()` (query builder and
  ORM builder) accept a closure in place of the first column. The closure receives a
  `Glueful\Database\Query\JoinConditions` and builds the ON clause with `on()`/`orOn()` (column
  to column), `where()`/`orWhere()` (column to a bound value) and
  `whereNull()`/`whereNotNull()`/`orWhereNull()`/`orWhereNotNull()`. This lets a LEFT JOIN filter
  the joined table without dropping primary rows, e.g. skip a soft-deleted profile but keep the
  user:
  ```php
  $db->table('users u')
      ->leftJoin('profiles p', fn (JoinConditions $j) => $j
          ->on('p.user_id', '=', 'u.id')
          ->whereNull('p.deleted_at'))
      ->get();
  ```
  The soft-delete filter still applies to the primary table only; joined tables are filtered
  explicitly this way. Operators are allow-listed and values are bound, as in `where()`.

### Fixed
- **`QueryBuilder::hasJoins()` reported joins.** It read a join list that `join()` never filled,
  so it always returned `false`. As a result the ORM soft-delete scope never qualified
  `deleted_at` on joined queries; it now writes `table.deleted_at` when the query has a join.
- **`count()` and `max()` send the JOIN bindings.** They sent only the WHERE bindings, which would
  misalign placeholders once a join binds a value.

### Upgrade Notes
- `QueryBuilderInterface::join()`/`leftJoin()`/`rightJoin()` now take `string|Closure $first` with
  nullable `$operator`/`$second`, and `JoinClauseInterface` gains `newConditions()` and
  `addWithConditions()`. Code that only calls these methods is unaffected; a custom implementation
  of either interface must adopt the new signatures.

## [1.97.2] - 2026-12-03 — Amadioha

Soft-delete filtering fixes for joins and aliased tables.

### Fixed
- **Joining two soft-deletable tables no longer fails.** The query builder's soft-delete filter
  wrote an unqualified `deleted_at IS NULL`, so joining another table that also has `deleted_at`
  (for example users and profiles) failed with "column reference is ambiguous" on PostgreSQL and
  SQLite. The filter now names the primary table: `"users"."deleted_at" IS NULL`.
- **An aliased primary table is filtered again.** With an alias (`table('users u')` or
  `table('users as u')`) the filter looked for a `deleted_at` column on a table literally named
  `users u`, found none and skipped itself, so soft-deleted rows were returned. The alias is now
  split off: the column check uses the real table, and the predicate uses the alias
  (`"u"."deleted_at" IS NULL`). `withTrashed()` and `onlyTrashed()` behave the same way.
  Schema-qualified names without an alias (`public.users`) keep the unqualified predicate.

## [1.97.1] - 2026-12-03 — Amadioha

Request-boundary cleanup hardening for bound API keys.

### Fixed
- **Request-boundary callbacks no longer stop at the first failure.** `RequestLifecycle` used to
  skip the remaining `onBeginRequest` / `onEndRequest` callbacks when one threw, and
  `endRequest()` then skipped `resetRequestState()` too, so request state (for example a tenant
  pinned by a bound API key) could carry into the next request on a long-running worker. Every
  callback now runs, the request state is always reset, and the first failure is rethrown
  afterwards.

### Tests
- `apikey:create --binding` is covered: a bound key is stored, a malformed binding and an
  unenforced type are refused without creating a key, and the option stays optional.

## [1.97.0] - 2026-12-03 — Amadioha

Bound API keys and webhooks: an API key or webhook subscription can belong to one owner (for
example one business on a multi-tenant install), and core enforces that through a provider the
owning extension supplies.

### Added
- **Bindings: an API key or a webhook subscription can belong to one owner.** A binding is an
  opaque `type` + `id` pair (`Glueful\Bindings\Binding`) that core stores and compares but never
  interprets. An extension gives a binding type meaning by implementing
  `Glueful\Bindings\Contracts\BindingProvider` and tagging the service `bindings.providers`
  (`BindingProvider::CONTAINER_TAG`); for example the tenancy extension can own type `tenant`.
  The new `Glueful\Bindings\BindingRegistry` collects the providers: two providers claiming the
  same type throw a `LogicException`, `enforcing($context, $type)` is true only when a provider
  owns the type and is enforcing it right now, and `current($context)` returns the single active
  binding, or throws `AmbiguousBindingException` when more than one is active (ask by type then).
  With no provider registered, nothing is enforced and every binding is refused.
- **Bound API keys.** `ApiKeyService::create()` accepts an optional `binding`, and
  `apikey:create` a `--binding=type:id` option; `apikey:list` shows the binding. A bound key
  only works inside its binding: after the key and its user are verified, authentication refuses
  it unless that binding type is being enforced, then calls the provider's `enforce()` with the
  key's resolved user, and sets an `api_key_binding` request attribute (`['type' => …, 'id' =>
  …]`). This runs during authentication, so it applies on every route, whatever middleware the
  route has. A refused binding gets the same 401 "Invalid API key" as an unknown key. A
  conflicting selector (`BindingConflictException`, a `ForbiddenException`) is a 403: both
  `ApiKeyAuthenticationProvider` and `AuthMiddleware` rethrow it instead of turning it into a 401.
  If authentication fails after `enforce()` succeeded, the provider's `release()` runs.
  `rotate()` copies the binding to the successor key, and nothing changes a key's binding.
- **Bound webhook subscriptions.** `Webhook::subscribe()` takes an optional `Binding`. An event
  goes to the active subscriptions bound to the binding it was raised in, plus every unbound
  subscription; an event raised outside any binding goes to unbound subscriptions only.
  `WebhookDispatcher::dispatch()` takes the binding from the new `binding` option (a `Binding`,
  `['type' => …, 'id' => …]`, or `null` for "none") and otherwise asks the registry for the
  current one. A subscription's binding is set when it is created and can't be changed: a new
  owner needs a new subscription. That way queued and retried deliveries never reach another
  owner's URL. The management API returns `binding` (`{type, id}` or `null`) on subscriptions,
  accepts `binding` on create, filters the list with `?binding_type=&binding_id=`, and answers
  `422` to an update that includes `binding`.
- Creating a bound key or subscription for a binding type that is not being enforced right now
  throws `BindingRefusedException` (the management API answers `422`).

### Upgrade Notes
- Two new core migrations add nullable `binding_type` / `binding_id` columns and an index:
  `migrations/auth/004_AddApiKeyBinding` (`api_keys`) and
  `migrations/webhooks/002_AddWebhookSubscriptionBinding` (`webhook_subscriptions`). Run
  `php glueful migrate:run` to apply them. They are needed before you create a bound key or
  subscription, or filter the subscription list by binding.
- Nothing changes for existing keys and subscriptions: their binding columns stay null, unbound
  keys authenticate as before, and unbound subscriptions keep receiving every event.
- The new parameters are optional: `ApiKeyService::create()`'s `binding`,
  `Webhook::subscribe()`'s fourth argument, and `WebhookDispatcher`'s third constructor argument
  (a `BindingRegistry`; without it the dispatcher uses the container's).
- An API key or subscription row can no longer have its `binding_type` / `binding_id` changed
  through the model: `save()` throws a `LogicException`.

## [1.96.0] - 2026-12-03 — Alzirr

Route switches: config keys that turn route groups on or off, safe under the route cache, for the
framework, extensions and applications alike. The generic table routes can now be switched off,
and three existing config-gated route groups stop being served from a stale cached table.

### Added
- **Route switches: config keys that turn route groups on or off.** A service provider declares
  one in `register()` with `$this->declareRouteSwitch('shop.storefront.enabled', default: true)`,
  and its routes file registers the group with
  `$router->whenEnabled('shop.storefront.enabled', fn (Router $router) => ...)`
  (`$router->routeSwitchEnabled()` returns the value itself). The new
  `Glueful\Routing\RouteSwitches` registry resolves every declared switch when the Router is
  built, before it loads the cached route table, and folds the values into that table's
  signature, so flipping a switch in config or `.env` rebuilds the table instead of serving the
  cached routes. A plain `if (config(...))` in a routes file does not get this: the route cache
  signature covers route and config files, not env values. Declaring a switch after the Router
  was built, or using one that was never declared, throws a `LogicException`.
- **Application route switches in `api.route_switches`** (`config key => default`). Apps
  declare switches for their own routes in config (app service providers have no `register()`
  hook) and use them the same way with `$router->whenEnabled()`. An invalid entry fails boot
  outside production; in production it is skipped and logged.
- **`#[WhenEnabled('switch')]` for attribute-routed controllers.** On the class it gates every
  route of the controller; on a method, that action's routes. Repeatable: every listed switch
  must be on. An undeclared switch throws, as with `$router->whenEnabled()`.
- **`resource.routes.enabled` (`RESOURCE_ROUTES_ENABLED`, default `true`) switches off the
  generic table CRUD routes** (`/data/{table}` and `/data/{table}/{uuid}`, plus the bulk routes)
  for applications that serve only their own endpoints. With it off, the API docs no longer list
  the resource routes either, whatever `documentation.options.include_resource_routes` says.

### Fixed
- **Turning a config-gated framework route group off now removes it under the route cache.**
  The groups are route switches: the cookie session routes (`SESSION_COOKIE_ENABLED`,
  `/auth/session/refresh` and `/auth/session/logout`), the upload routes (`UPLOADS_ENABLED`) and
  the resource bulk routes (`RESOURCE_BULK_OPERATIONS`). Before, the route files checked config
  directly, and the cached route table's signature does not cover env values, so after a change
  in `.env` a cached table kept serving the routes registered under the previous value until the
  cache was cleared. For the session routes that meant disabling the cookie transport left its
  refresh and logout endpoints live.

### Upgrade Notes
- No defaults change: the generic table routes stay on (`RESOURCE_ROUTES_ENABLED=true`), and the
  session, upload and bulk routes follow their existing settings.
- A switched-off route is not registered, so requests to it get the router's standard `404`
  (or `405` when another method on the same path is still registered).
- Applications with their own `config/api.php` can add the `route_switches` block to declare
  switches for their routes; without it, none are declared.
- Route switches must be declared before the Router is built: in a provider's `register()`,
  never `boot()`.

## [1.95.0] - 2026-12-03 — Alya

Row locks in the query builder, the same clause for hand-written SQL, and two fixes that make
locked and pre-limited queries page and cache correctly.

### Added
- **Row locks in the query builder: `lockForUpdate()` and `sharedLock()`.** On
  `db($context)->table(...)` and `Model::query($context)`, they add the locking clause for the
  connection's database after `LIMIT`/`OFFSET`. PostgreSQL gets `FOR UPDATE` / `FOR SHARE`, MySQL
  gets `FOR UPDATE` / `LOCK IN SHARE MODE` (accepted by 5.7 and 8.x), and SQLite gets no clause:
  a SQLite write transaction already locks the whole database. The lock lasts until the
  transaction ends, so a locking read belongs inside `transaction()`.
- **`Glueful\Database\Query\RowLock`, the clause for hand-written SQL.**
  `RowLock::clause(db($context)->getDriverName(), RowLock::UPDATE)` returns the same clause the
  builder uses, so raw queries no longer need their own per-driver check. An unknown driver gets
  no clause instead of a syntax error. The refresh-token rotation in `RefreshTokenStore` now uses
  it.

### Fixed
- **A locking read is never served from the query cache.** The cache skipped only `FOR UPDATE`
  queries, so a cached `FOR SHARE` or `LOCK IN SHARE MODE` read came back without taking its lock.
  It now skips every locking clause, and a locking `get()` bypasses `cache()`.
- **`paginate()` works on a query that already has a limit and an offset.** The pattern that
  removes the existing `LIMIT` left `OFFSET n` behind, so the page query was invalid SQL. It also
  keeps a lock clause after the new `LIMIT ? OFFSET ?`, and the count query drops it (PostgreSQL
  rejects `FOR UPDATE` alongside `COUNT(*)`).

### Upgrade Notes
- `QueryStateInterface` gains `setLock()` / `getLock()`, `SelectBuilderInterface` gains
  `buildLockClause()`, and `QueryBuilderInterface` gains `lockForUpdate()` / `sharedLock()`. A
  custom implementation of any of these interfaces needs the new methods; code that only calls
  the builder is unaffected.

## [1.94.1] - 2026-12-02 — Aludra

A production framework log no longer carries a warning or an info line on every request.

### Fixed
- **A normal boot no longer logs a warning.** The boot profiler logged "Framework boot completed"
  at WARNING for any boot over 100ms, and a cold PHP-FPM boot routinely takes 150 to 500ms, so a
  production framework log carried a warning on most requests. An ordinary boot is now DEBUG;
  only a boot of one second or more is a WARNING, logged as "Slow framework boot"
  (`BootProfiler::SLOW_BOOT_SECONDS`).
- **Services-only providers no longer warn on every boot.** The skeleton's `AppServiceProvider`
  has only a static `services()` map, which the container loads. The extension manager also saw
  it in `serviceproviders.enabled` and logged "Provider is not a ServiceProvider" at WARNING on
  every boot. A class with `services()` is now skipped quietly (DEBUG); a class with neither is
  still a warning.
- **"DI container initialized" is DEBUG.** It was INFO and written on every request.

## [1.94.0] - 2026-12-01 — Aludra

Every log file rotates, `framework.log` included, errors reach `error.log`, and the rotation
settings do what they say.

### Fixed
- **Application errors are written to `error.log`.** `LogManager`'s `app.log` handler accepted INFO
  and above and stopped records there, so errors went to `app-*.log` and `error-*.log` was never
  created. Each file now takes one level range: DEBUG to `debug.log`, INFO to WARNING to `app.log`,
  ERROR and above to `error.log`. Each record is written once.
- **The framework channel rotates.** The container's PSR-3 logger, which the exception handler
  writes to, used a plain stream, so `storage/logs/framework.log` grew without limit even though
  `logging.channels.framework` declared `'driver' => 'daily'` and `'days'`. It now writes dated
  files (`framework-2026-12-01.log`) and keeps the channel's `days` (`LOG_ROTATION_DAYS`). Set the
  channel's `driver` to `'single'` to keep one file; a stream path such as `php://stderr` is never
  rotated.
- **`logging.rotation.strategy` is read.** `LogManager` ignored it and always rotated daily. It now
  accepts `daily` (the default) or `monthly`, which writes `app-2026-12.log` and keeps enough
  months to cover `logging.rotation.days`. `configureRotation()` rebuilds the file handlers, so a
  new strategy also applies its retention.
- **Old dev query logs are deleted.** The development query monitor's `queries-YYYY-MM-DD.log`
  files are pruned after `logging.rotation.days`, like the other log files.

### Removed
- **The `weekly` and `size` rotation strategies and `logging.rotation.max_size`.** They were never
  implemented: `weekly` kept seven daily files, and `size` logged a warning and rotated daily. Both
  now rotate daily. Rotation is shared through the new `Glueful\Logging\LogRotation`.

### Upgrade Notes
- Application errors move from `app-*.log` to `error-*.log`. Anything that searched `app-*.log`
  for errors should read `error-*.log`.
- After the update, new framework log lines go to `framework-YYYY-MM-DD.log`. The existing
  `framework.log` stops growing and is not deleted by rotation; archive or remove it when you no
  longer need it. Anything that reads `framework.log` (log shippers, `tail -f`) should follow
  `framework-*.log`.
- `logging.rotation.days` keeps the newest `days` daily files, counting only days that logged
  something, so retention can reach further back than `days` on a quiet app.
- Remove `max_size` from your `config/logging.php` (`LOG_MAX_SIZE` is no longer read). A
  `LOG_ROTATION_STRATEGY` of `weekly` or `size` behaves as `daily`.
- `LOG_ROTATION_STRATEGY` (`daily` or `monthly`) is now in `.env.example`; it was in the config
  before but had no effect.

## [1.93.4] - 2026-12-01 — Altais

Logs written during web requests land in `storage/logs`, not under the public web root.

### Security
- **A relative log path resolves from the project root.** The skeleton's `.env` sets
  `LOG_FILE_PATH=storage/logs`, and the framework handed that relative path to the log handlers
  as-is, so PHP resolved it from the working directory. Under PHP-FPM that is `public/`: web
  requests wrote `framework.log` and the application logs to `public/storage/logs`, where a server
  whose document root is `public/` served them to anyone, while console commands wrote to the real
  `storage/logs`. The logs carry request paths, IP addresses and user IDs. The application log
  directory and the framework channel's path now resolve against the project root (new
  `Glueful\Logging\LogPath`); absolute paths and streams such as `php://stderr` are unchanged.

### Upgrade Notes
- No configuration changes; an app's own `config/logging.php` is fixed by the update.
- Check for logs already written under the web root. If `public/storage/logs` exists, move its
  files into `storage/logs` (rename any that clash, such as `framework.log`), remove the folder, and
  review your web server's access log for requests to `/storage/logs`.
- Consider denying `/storage/` in the web server configuration as a second line of defence.

## [1.93.3] - 2026-12-01 — Altais

The mailer and HTTP client can no longer be installed at versions with known advisories.

### Security
- **The mailer and HTTP client require versions without known advisories.** `symfony/mailer` and
  `symfony/http-client` now require `^7.4.24` instead of `^7.4`, so an app updating the framework
  cannot keep a release affected by these advisories: `require_tls` bypassed, or a reply injected
  after STARTTLS, by a man in the middle (CVE-2026-133751, CVE-2026-133755); credentials shared or
  sent to other origins, and certificate pinning ignored, by `CachingHttpClient` and
  `NoPrivateNetworkHttpClient` (CVE-2026-133750, CVE-2026-133757, CVE-2026-133758); and a request's
  proxy header choosing the proxy for outgoing requests in HTTP workers running under the CLI SAPI
  (CVE-2026-134792).

### Upgrade Notes
- No configuration changes. An app whose lock holds `symfony/mailer` or `symfony/http-client` older
  than 7.4.24 updates with `composer update glueful/framework -W`, so Composer may move them too;
  without `-W` it keeps them and cannot resolve the update.

## [1.93.2] - 2026-12-01 — Altais

A deploy that changes an autowired class's constructor gets a container that matches it.

### Fixed
- **A class that gains a constructor argument gets a newly compiled container.** The compiled
  container is named by a signature of its definitions, and an autowired service was signed by its
  class name alone. A deploy that only added a dependency to a constructor kept the old artifact,
  which went on calling that constructor with the old arguments: every request that built the
  service failed with a 500. An autowired service's signature now includes its class file's
  modification time, found through Composer's class map without loading the class (one stat per
  autowired service per boot).

### Upgrade Notes
- No configuration changes. The first request after a deploy that edits an autowired class
  compiles a new container. A constructor inherited from a parent class in another file is not
  covered; clearing `storage/cache/container` on deploy covers every case.

## [1.93.1] - 2026-11-25 — Altais

A database-queue job runs no more often than its `maxAttempts` allows.

### Fixed
- **A database-queue job is delivered exactly its maximum number of times.** `DatabaseQueue`
  counted a delivery's attempt in the table but handed the worker the row it had read before, so
  every job ran one more time than its `maxAttempts`: a job allowed one attempt was retried once
  after failing. The job now carries the attempt it is on, as the Redis driver's already did.

### Upgrade Notes
- No configuration changes. On the database queue, a failing job now stops after `maxAttempts`
  deliveries instead of one more: a job allowed three attempts runs three times, not four. A job
  that leaned on the extra delivery should raise its `maxAttempts` (or the worker's `--tries`).

## [1.93.0] - 2026-11-25 — Altais

Resized images are made once and kept: each copy is a file beside its image until the image changes,
and copies can be made at upload so no visitor waits for one.

### Added
- **Resized images are stored as files, kept until the image changes.** A copy made by
  `GET /blobs/{uuid}?width=…` was base64 text in the app cache for `cache_ttl` (seven days), so it
  was rendered again each week, and a request that found it gone waited about a second. Each copy
  is now a file beside its image, on the image's own disk (local, S3, R2…), at
  `_variants/{uuid}/{version}/{settings}.{ext}`, served from there until the image is replaced.
  `uploads.image_processing.variant_disk` puts every copy on one disk instead;
  `max_stored_variants` (32) caps the copies per image version, so arbitrary sizes cannot fill
  the disk: past it a copy is served without being stored. A copy that cannot be stored is still
  served. Responses, headers and ETags are unchanged. `BlobVariantStore` and
  `BlobVariantRenderer` are the new services.
- **Copies made at upload (opt-in).** With `uploads.image_processing.pregenerate.enabled`, an
  uploaded image queues `GenerateBlobVariantsJob`, which makes each configured width in each
  configured format ahead of the first request. A queue that is down leaves the upload standing.
  `GenerateBlobVariantsJob::dispatchFor()` queues it for an image changed another way.
- **Stored copies on cloud storage are fetched from the store (opt-in).** With
  `uploads.image_processing.variant_redirect_ttl` above 0, a stored copy of a public image on a
  disk that signs URLs (every cloud driver: `glueful/storage-s3` and its R2, MinIO, Spaces and
  Wasabi presets, `glueful/storage-gcs`, `glueful/storage-azure`) is answered with a 302 to a
  signed URL instead of being streamed through the app; caches keep the redirect for half that
  time. A private image, or a disk that cannot sign (local), is streamed as before.
  `StorageManager::temporaryUrl($path, $ttl, $disk)` signs any file on such a disk, or gives null.
- **`blobs:variants:prune [--all]`** removes copies whose image is gone or has changed, including
  copies on a disk images have moved off. Purging a deleted blob removes its copies too.

### Changed
- The app cache no longer holds image variants. Existing entries are not read and expire within
  `cache_ttl`; nothing to migrate.

### Upgrade Notes
- Resized copies now take disk space beside your uploads (under `_variants/` on each image's disk)
  instead of app cache memory. At most `max_stored_variants` (32) per image version; set
  `variant_disk` to keep them elsewhere, or `cache_enabled` to `false` to store none.
- Pre-generation is off by default. To turn it on, set `UPLOADS_PREGENERATE_VARIANTS=true`, list
  `uploads.image_processing.pregenerate.widths` and run a queue worker on its queue.
- Schedule or run `php glueful blobs:variants:prune` occasionally if images move between disks.
- With images on cloud storage, set `UPLOADS_VARIANT_REDIRECT_TTL` (e.g. `3600`) so stored copies
  are fetched from the store, not streamed through PHP. The browser then loads them from the
  bucket's host, so a Content-Security-Policy `img-src` must allow it.

## [1.92.1] - 2026-11-18 — Alshat

### Fixed
- **Notification extensions that ask for every type now run.** An extension returning `['*']`
  from `getSupportedNotificationTypes()` was compared literally against the notification type, so
  `beforeSend()` and `afterSend()` never ran for it. `'*'` now means every type; named types
  still match exactly. Notiva declares `['*']`, so its push hook was being skipped.
- **Channels receive the notification's subject.** The dispatcher handed channels the
  notification's data without its subject, so a push channel had no title and, unless the
  sender added text to the data, sent an empty push: FCM accepted it and the phone showed
  nothing. The subject is now added to the channel data as `subject` unless the data already
  sets one.

### Upgrade Notes
- No configuration changes. Extensions that declare `['*']` now take part in every notification,
  as they always claimed to; with glueful/notiva this gives pushes a title from the subject. If you
  worked around the empty title by setting `title` in the notification data, it is kept. Text set
  in `body` now shows under the title, so drop it if it repeats the subject.

## [1.92.0] - 2026-11-10 — Alshat

### Added
- **Images can be cached for a year, by browsers and CDNs.** `GET /blobs/{uuid}?v=<version>` naming
  a public blob's current version answers `public, max-age=31536000, immutable`
  (`uploads.response.immutable_cache_control`). `Glueful\Uploader\BlobVersion::of($blob)` gives the
  version, a short code that changes when the blob is replaced in place.
  `UploadController::blobUrl()` adds it when given the blob row, and the upload and
  `GET /blobs/{uuid}/info` responses report it as `version`. A missing or outdated `v` gets the
  ordinary cache, so existing links keep working.

### Fixed
- **A private blob is never stored by a shared cache.** A blob served because the request was
  signed in, or carried a signed URL, was sent `public, max-age=86400`, so a CDN or proxy caching
  blob URLs could keep one person's private file and hand it to anyone. Such responses now carry
  `private, no-cache` (`uploads.response.private_cache_control`): the browser keeps the file but
  checks with the app each time, so a lost permission applies on the next view. This includes a
  public blob your `BlobAccessPolicy` shows only to signed-in users.

### Upgrade Notes
- No configuration changes are needed. Private, signed and signed-in-only blob responses now carry
  `private, no-cache` where they carried `public, max-age=86400`; browsers revalidate them with
  their ETag (a 304) instead of reusing them for a day. Set `UPLOADS_PRIVATE_CACHE_CONTROL` to
  change that, e.g. `private, max-age=3600`.
- To have a CDN cache public blobs, link them at their version (`UploadController::blobUrl()` with
  the blob row, or `?v=` from `BlobVersion::of()`) and, behind Cloudflare, add the cache rule in the
  file uploads guide.

## [1.91.7] - 2026-11-05 — Alshain

### Fixed
- **Range requests work on blobs from remote disks.** `GET /blobs/{uuid}` with a `Range` header
  answered 500 ("fseek(): Stream does not support seeking") on S3 and R2, whose read streams cannot
  seek. The stream now reads forward to the start of the range instead. Players that open media
  with a range request, such as AVPlayer on iOS, could not play private audio or video before.
- **Thumbnails of large images render.** `GET /blobs/{uuid}?width=...` rejected any source wider or
  taller than the image limits (2048px by default) with a 422, even when asking for a much smaller
  image. A resize is now limited by the size requested, which was already capped, and the source
  only has to fit `uploads.image_processing.max_pixels` (25MP by default), a setting that was
  defined but never read. A variant with no target size, such as `?format=webp`, keeps the source's
  dimensions and so still has to fit the image limits. glueful/media 1.2.1 makes the same change to
  the resize itself; both are needed.

## [1.91.6] - 2026-11-03 — Alshain

### Fixed
- **Login reports a confirmed email as verified.** The session user is now built with
  `email_verified_at` from the identity's claims, so the login response's OIDC `email_verified` is
  true once the address is confirmed. The core rebuilt the user from identity facts alone, which
  dropped the stamp, and every login reported `false` even for a verified account; a provider sets
  the claim (glueful/users 2.5.6 does) and the two-factor challenge already read it.

## [1.91.5] - 2026-11-02 — Alshain

### Fixed
- **A per-upload `path_prefix` no longer starts the key with a slash.** When `uploads.path_prefix`
  is empty, `POST /blobs` with a `path_prefix` built `/avatars/...`, which object stores show as an
  empty top-level folder. The override is now the whole path when there is no base prefix; with a
  base prefix the two are joined as before.

## [1.91.4] - 2026-10-31 — Alshain

### Fixed
- **Login events see the user on provider logins too.** `LoginResponseBuildingEvent::getUser()`
  was built from the nested `user` object that only the username/password route produces; a
  token or API-key provider login returns the identity flat, so listeners got an empty array and
  could not tell who signed in. The shaper now derives the event's user (`id`, `uuid`, `email`,
  `username`) from the flat result when there is no `user` object. The response body is unchanged.

## [1.91.3] - 2026-10-27 — Alshain

### Fixed
- **A job's `getMaxAttempts()` takes effect.** Jobs are pushed by class name, so the payload's
  `maxAttempts` (default 3) was written without asking the handler, and the worker never saw an
  override. The database and Redis queued jobs now ask the handler unless a `maxAttempts` was
  pushed with the data (which still wins; `queue:work --tries` still caps both). Built-in jobs
  that override it now get their intended attempts too: `DeliverWebhookJob` (when delivery throws; the
  `api.webhooks.retry.max_attempts` config, default 5), `QueueMaintenance` (2) and `SendNotification`.
- **`queue:work --timeout` is enforced.** The option (default 60s) was stored and never used. With
  the pcntl extension, a job that runs past it is released for another attempt (or failed when it
  has none left) and the worker exits so its process manager starts a fresh one. Without pcntl,
  jobs are still not timed out.
- **Jobs from `scaffold:job` keep their context.** The template's constructor took only `$data`,
  so `$this->context` was null in every scaffolded job; it now takes and forwards
  `(array $data = [], ?ApplicationContext $context = null)`.
- **`$schema->dropTable()` in a migration runs.** It only queues its SQL (as do `addColumn()`,
  `dropColumn()`, `addIndex()`, `addForeignKey()` and `dropForeignKey()` on MySQL/PostgreSQL), and
  the runner never flushed after `up()`/`down()`: a rollback deleted the ledger row and left the
  table. The runner now flushes after each step and clears the queue when a step fails, and those
  helpers flush before reporting success.
- **Route and query values work with typed `RequestData` fields.** They arrive as strings, so
  `#[FromQuery, Rule('integer')] public int $page` rejected `?page=2`, and `?page=abc` reached the
  constructor as a TypeError (500). A route/query string is now converted to the declared
  `int`/`float`/`bool` before the rules run (`true/false/1/0/yes/no/on/off` for booleans), and one
  that doesn't convert is a 422 ("The page field must be an integer.").
- **`min:N` / `max:N` rule strings compare numbers and arrays.** They were string-length checks,
  so `integer|min:1` failed every integer with "Expected string." They now check a string's
  length, a number's value or an array's item count (the new `Rules\Size`), as the OpenAPI
  generator already assumed. `new Rules\Length(...)` is unchanged.

### Removed
- **`scaffold:job --backoff`, `--timeout` and `--unique`.** The generated `getBackoff()` and
  `getTimeout()` were never read (retry delays come from `queue.workers.performance.backoff_*`,
  the timeout from `queue:work --timeout`), and `--unique` emitted `use ShouldBeUnique;`, a trait
  that doesn't exist, so the class was fatal. The generated job no longer declares a `$queue`
  property either (the queue is chosen at push time); `--queue` now only sets the printed
  dispatch example.

### Upgrade Notes
- **Retry counts can change.** A job class that overrides `getMaxAttempts()` now gets that many
  attempts (still capped by `queue:work --tries`); before, every such job got 3. Built-in webhook
  delivery (5 when it throws), queue maintenance (2) and notifications are affected the same way.
- **Long jobs are now stopped.** With pcntl, a job running past `queue:work --timeout` (default 60s)
  is released or failed and the worker exits. Run workers under a process manager that restarts
  them (Supervisor, systemd), and raise `--timeout` (and `queue.connections.*.retry_after`, which
  must stay above it) for jobs that legitimately run longer.
- **`scaffold:job --backoff`, `--timeout` and `--unique` are gone**; scripts that pass them get an
  unknown-option error. Already-generated jobs keep working; their `getBackoff()`/`getTimeout()`
  were never read, and a constructor taking only `$data` should forward the context:
  `__construct(array $data = [], ?ApplicationContext $context = null)`.

## [1.91.2] - 2026-10-27 — Alshain

### Fixed
- **`db:seed` runs app seeders.** It asked the container for the seeder, and the container only
  builds registered services, so every seeder generated by `scaffold:seeder` failed with
  "Service 'App\Database\Seeders\…' not found". `db:seed`, seeder dependencies and `Seeder::call()`
  now use the new `Seeder::make()`, which takes the container's definition when one exists and
  builds the seeder directly otherwise. With no argument, `db:seed` looks for
  `App\Database\Seeders\DatabaseSeeder` first.
- **`Model::factory()->create()` works.** `factory()` built its factory without an application
  context, so the documented `User::factory()->create()` always threw "ApplicationContext is
  required to create models". Factories now fall back to the app's model context set at boot;
  outside a booted app pass one with `Model::factory($count, $context)` or the new
  `Factory::withContext($context)`. Models from `make()` carry the context too, so they can be saved
  later. Factory lookup tries `App\Database\Factories\` before `Database\Factories\`.

### Added
- `Model::getDefaultContext()`, `Factory::withContext()`, `Seeder::make()`, and an optional
  `$context` parameter on `HasFactory::factory()` / `factoryUsing()`.

## [1.91.1] - 2026-10-27 — Alshain

### Fixed
- **`migrate:run` no longer fails in development on the query log's path.** With
  `APP_ENV=development` the development query monitor logs each query to a file, but it was never
  given the application context, so it resolved the path from the framework's own folder —
  `vendor/glueful/storage/logs` in an app — and a fresh app's `migrate:run` died on
  `file_put_contents()`. The monitor now receives the context at boot, writes to
  `<app>/storage/logs` (creating it), skips the file without a context, and never lets a failed log
  write break the command or request it observes.
- **`scaffold:model` writes models the app can autoload.** Models go to `app/Models` (`App\Models`)
  when `app/` exists instead of `api/Models`; the legacy path is kept only for projects without
  `app/`. Its "next steps" no longer suggest the nonexistent `Model::where()`.
- **`scaffold:model --migration` generates a runnable migration.** It writes
  `database/migrations/NNN_Create<Table>Table.php` implementing `MigrationInterface` (a
  `hasTable`-guarded `createTable`, `dropTableIfExists` on rollback, honouring `--table`) instead of
  a fatal file using nonexistent `Migration` / `Blueprint` classes.
- **`migrate:create` generates migrations the runner can load.** It wrote
  `001_create_tasks_table.php` declaring `class CreateTasksTable`, but the runner takes the class
  name from the filename, so `migrate:run` failed with "Migration class … not found". Files are now
  named after their class (`001_CreateTasksTable.php`), and the command writes into the app it is
  given rather than the directory it was started from.
- **`event:listener` prints a working registration.** The generated handler gets
  `#[AsListener(Event::class)]` and the hint is `EventService::subscribe(Listener::class)`, replacing
  a `[Listener::class, 'method']` that isn't callable for an instance method.
- **`scaffold:factory` / `scaffold:seeder` use autoloaded namespaces.** In an app they generate
  `App\Database\Factories` / `App\Database\Seeders` under `app/Database/`; the seeder hint names the
  full class.
- **`db:seed UserSeeder` finds app seeders.** A short name was only looked up in `Database\Seeders\`;
  it now tries `App\Database\Seeders\` first, then `Database\Seeders\` (as does the default
  `DatabaseSeeder` lookup).
- **`scaffold:test --feature` extends the app's `TestCase`.** Feature tests extend
  `App\Tests\TestCase` when `tests/TestCase.php` exists, so they boot the application instead of
  extending bare PHPUnit.
- **Console commands run against the app they are given.** 19 commands (`install`, `serve`,
  `db:status`, `db:reset`, `db:profile`, the `cache:*` commands, `extensions:list` / `info` /
  `summary` / `cache`, `system:memory`, `system:production`) declared `__construct()` with no
  parameters, discarding the booted container and context the console passes in. BaseCommand then
  built a fresh context from the working directory and a container that never booted, so `cache:*`
  read an unconfigured store and `extensions:*` saw no app-registered extensions. They now forward
  the injected container and context (or inherit BaseCommand's constructor).

## [1.91.0] - 2026-10-27 — Alshain

**Theme: features that do what they say** — a framework-wide correctness sweep driven by a full
audit of the documentation against the code. Security settings that were silently ignored now
apply (the CSRF config block, CORS origin patterns, route-cache scope checks), route attributes
attach their middleware, the ORM's soft deletes, relations, counts, pagination and model events
work as named, webhooks are wired end to end, and config keys nothing read are removed. Many
fixes change behaviour an app may have worked around: **read the Upgrade Notes before
upgrading** (also at docs → Upgrading).

### Upgrade Notes
- **Stacked `#[RequiresRole]` attributes now mean "any one of these roles".** They were enforced as
  "all of them", contrary to the attribute's own documentation, so a user holding one listed role
  was refused. Roles from the method, its class and parent classes form one set — a method-level
  role widens a class-level one. A route that relied on requiring several roles at once should use
  `#[RequiresPermission]` (still all required) or a single combined role.
- **`csrf:` and `request_logging:` route params now take effect.** Values written in a route
  definition (`csrf:3600,false,false`, `request_logging:both,true,true`) were ignored and the
  middleware ran on its defaults. Review routes that pass them: the values you wrote now apply.
- **`create:extension` scaffolds an enable-able package.** It writes `extra.glueful.migrations`
  (a default `on_enable` lane at the flat `migrations/` folder) and no longer creates
  `database/migrations` or calls `loadMigrationsFrom()`. Extensions scaffolded earlier need that
  declaration added by hand (or `"migrations": "none"`) before `extensions:enable` will run them.

- **CSRF config is now applied.** The container built the `csrf` middleware from constructor
  defaults, so `config/security.php`'s `csrf` block was ignored. With the shipped config, tokens now
  expire after 3600s instead of 7200s, the listed `exemptRoutes` (`auth/login`, `webhooks/*`,
  `public/*`, …) skip CSRF, and `CSRF_PROTECTION_ENABLED` / `CSRF_DOUBLE_SUBMIT` take effect. Review
  your app's `security.csrf` block before upgrading.
- **Origins matching `CORS_ALLOWED_ORIGIN_PATTERNS` now get CORS headers on real responses** (and every
  origin when `development_allow_all` is on in development). Make sure your patterns are anchored
  (`^…$`) before deploying.
- **JWT requests can now pass `#[RequireScope]` routes.** Scopes come from the token's `scopes` claim
  (or a `scope` array), the user record's `scopes`, or an `identity.claims_provider`. A JWT with no
  scopes is still denied — unlike an API key, empty does not mean unrestricted.
- **Clear `SESSION_COOKIE_REFRESH_PATH=/auth/session` from existing `.env` files** so the derived path
  (`api_prefix() . '/auth/session'`) applies, unless your session routes really are served there.
- **Gate-only apps: `requirePermission()` now consults the Gate.** Endpoints that call it (metrics,
  health, config, …) refused everyone with "Permission system unavailable" when no permission
  provider was installed; they now admit users whose Gate roles or voters allow it. Check your
  `config/permissions.php` voters before upgrading.
- **`LOG_LEVEL` now filters.** `LogManager` logged every level regardless of config; the environment
  profile default (e.g. `info`/`warning`) now drops lower-level messages that used to be written. Set
  `LOG_LEVEL=debug` to keep everything.
- **App `Handler::mapChannel()` mappings win** over the framework-origin heuristic and the built-in
  defaults, so mapped exceptions move to the app's channel.
- **The container's `CacheStore` / `cache.store` is an `EventDispatchingCacheStore` wrapper** (it fires
  cache hit/miss events). `instanceof <Driver>` checks against it fail; use `getInnerStore()`.
  Driver-only methods are forwarded.
- **`unique:` / `exists:` rules are enforced.** Requests that passed before may now get 422s. The rules
  fail closed: with no connection or context they throw `LogicException`. A `Validator` built by hand
  needs `new Validator($rules, $context)` (or `connection:`), or call `setConnection()` on the rule.
- **`nullable` / `sometimes` take effect.** Absent `sometimes` fields no longer appear in `filtered()`
  / `validated()`.
- **`useCurrentOnUpdate()` throws on PostgreSQL and SQLite** (no native clause) instead of being
  silently ignored. Use a trigger or set the value in application code.
- **`ChunkedDatabaseProcessor`'s constructor is typed `Connection|PDO|mysqli`.**
- **Apps with their own `config/schedule.php` must add the `scheduled_notifications` job** — an app's
  `schedule.jobs` list replaces the framework's (since 1.86), so without it scheduled notifications
  still won't send.
- **`queue:scheduler add|remove|enable|disable|history` are gone**, with their options. Manage jobs in
  `config/schedule.php`.
- **Signed blob URLs issued earlier point at an unrouted path**; generate new ones.
- **Locks created without a TTL now expire after `lock.ttl` (300s)** instead of never.
- **The container-built `tracing` middleware follows `TRACING_ENABLED` (default false).** Set it to
  true if you bind a real tracer.
- **Remove the deleted cache/capabilities keys** (below) from published config copies; they had no
  effect.
- **Routes using `->rateLimit()` or `#[RateLimit]` are now actually limited** — the `rate_limit`
  middleware is attached automatically, so they can return 429 with rate-limit headers.
- **`#[Fields]` routes project responses** by `?fields=` / `?expand=` (the `field_selection`
  middleware is attached automatically) and return 400 for strict whitelist violations.
- **`rate_limit:N,W,user|endpoint` strings key by user or endpoint** instead of IP.
- **Run `php glueful route:cache:clear` on deploy.** The route cache format moved to v3 (old files are
  also invalidated automatically on the next boot). Cached routes had been losing their rate limits,
  `#[Fields]` and `#[RequireScope]` config — scoped routes served from the cache let requests through.
- **Controllers with a class-level `#[RateLimit]` are now rate limited** on every route that has no
  method-level `#[RateLimit]` of its own. Check these limits before upgrading.
- **ORM `forceDelete()` (instance and builder) now permanently deletes** rows it used to only
  soft-delete; builder `restore()` updates only trashed rows; after a soft `delete()` the instance
  keeps `exists = true` so it can be restored or force-deleted.
- **Model event callbacks that return `false` now cancel** `save()` / `delete()` / `restore()` /
  `forceDelete()` (which return `false`). Check no such callback returns `false` by accident.
- **`AsEncryptedString` writes with `EncryptionService` (AES-256-GCM, `APP_KEY`).** Set `APP_KEY` and
  keep `ENCRYPTION_KEY` until every legacy CBC value has been re-saved; models using the cast must be
  constructed with an `ApplicationContext`.
- **`HasTimestamps::fromDateTime()` accepts `mixed`** — a subclass override with a narrower parameter
  type must widen it.
- **ORM `paginate()['data']` is a `Glueful\Database\ORM\Collection` of models**, not a list of
  arrays (other keys unchanged): change `$row['name']` to `$row->name`, or call `->toArray()`.
  `JsonResource` / `ModelResource::collection()` accept it as-is.
- **`whereHas()` / `has()` closures receive the related model's ORM `Builder`** (unknown methods still
  pass through to the QueryBuilder); `withCount()` closures receive the relation, like `with()`.
  Self-referencing relations and unsupported relation types now throw instead of returning wrong rows.
- **Listener classes that can't be built now fail at `subscribe()`** instead of being skipped silently.
- **Apps with their own `config/schedule.php` must add the `queue_maintenance` job** to get automatic
  failed-job pruning.
- **Shipped CSRF `exemptRoutes` now apply under `/api/v1`.** Check no route you meant to protect matches.
- **Put inbound third-party webhook receivers under `/webhooks/inbound/<provider>`.** The shipped
  exemption is now `webhooks/inbound/*` (it was `webhooks/*`, which never took effect before 1.91);
  receivers elsewhere need their own `exemptRoutes` entry or no `csrf` middleware.
- **Cookie-transport writes with no Origin/Referer now get `403 CSRF_ORIGIN_MISMATCH`.**
- **A split-subdomain SPA needs `CORS_ALLOWED_ORIGINS=<exact origin>` and
  `CORS_SUPPORTS_CREDENTIALS=true`** for session refresh/logout to accept `Sec-Fetch-Site: same-site`.
- **`Utils::buildSearchConditions()` and `FailedJobProvider::setMaxRetries()` / `getMaxRetries()` are
  removed** — use `QueryBuilder::whereContains()` / `orWhereContains()`; delete the max-retries calls.
- **Remove `TRACING_DRIVER`** and the `driver` / `drivers` keys from any app copy of
  `config/observability.php`.
- **`QueryExecutedEvent` listeners now run outside debug mode too.**
- **MySQL apps with SSL enabled and certificate paths set now connect over TLS with verification on**
  (set `DB_SSL_VERIFY_CERT=false` if needed).
- **OpenAPI tag names change** under the API prefix (e.g. "Api" → "Users"), which affects generated
  SDKs and grouping.
- **Run `php glueful migrate:run`** for the new `webhooks` migration leaf. Databases whose webhook
  tables the old lazy path created migrate cleanly.
- **`WebhookDeliveryService` deliveries changed signature format.** `X-Glueful-Signature: sha256=…` /
  `X-Glueful-Timestamp` are now `X-Webhook-Signature: t=…,v1=…` (HMAC of `"<ts>.<body>"`) and
  `X-Webhook-Timestamp` — the same scheme as subscription deliveries. Verify with `Webhook::verify()`.
- **New routes under `/api/v1/webhooks/...`** need `auth` plus `system.config.view` (reads) or
  `system.config.edit` (writes). Remove app routes that mounted `WebhookController` on the same paths.
- **Events marked `#[Webhookable]` or using `DispatchesWebhooks` now send webhooks.** If you registered
  `WebhookEventListener` yourself, remove that or each event dispatches twice.
- **`new WebhookDispatcher($connection, …)` drops its first argument.**
- **`API_RATE_LIMITING_ENABLED=false` / `api.field_selection.enabled = false` now switch those features
  off** — they were ignored. Check apps that set them.
- **`queue:scheduler --parallel` (`-p`) is gone**; remove it from scripts. Remove `TRACING_SERVICE_NAME`
  / `TRACING_SERVICE_VERSION` from `.env` (and the keys from app copies of `config/observability.php`).

### Added
- **`#[AsListener]` registers listeners.** The attribute existed but nothing read it, so annotated
  listeners never ran. `EventService::subscribe(Listener::class)` now registers `#[AsListener]` on
  public methods, and on the class (handler named by `method`, default `__invoke`), with priority —
  alongside or instead of `EventSubscriberInterface`. A class with neither is refused, as is an
  attribute naming a missing method.
- **Scheduled notifications are delivered.** A notification sent with `schedule` was stored and
  never sent: nothing processed due scheduled notifications. The new `scheduled_notifications` job
  (`ScheduledNotificationsJob`, every minute, `SCHEDULED_NOTIFICATIONS_ENABLED`) sends them; it is a
  no-op when `NOTIFICATIONS_DATABASE_STORE=false`.
- **`RequestEvent`, `ResponseEvent`, `CacheHitEvent` and `CacheMissEvent` are dispatched.** The HTTP
  kernel fires the request and response events; the container cache store fires hit/miss from
  `get()`/`remember()`. Each fires only when a listener exists, and a listener failure never breaks a
  request or a cache read.
- **`Glueful\Validation\Contracts\DatabaseAwareRule`**: the contract the Validator uses to hand its
  connection to database-backed rules.
- **Cookie sessions from the core login.** With `SESSION_COOKIE_ENABLED=true`, `POST /auth/login`
  with `"auth_transport": "cookie"` sets the session cookies (and a session-bound `csrf_token`) and
  returns no tokens in the body. Login responses now include `session_uuid`.
- **Same-site session refresh/logout.** `/auth/session/refresh|logout` accept `Sec-Fetch-Site:
  same-site` when the Origin is an explicitly allowed CORS origin with credentials enabled.
- **Built-in `queue_maintenance` scheduled job.** `QueueMaintenanceJob` runs queue maintenance daily
  (04:15), pruning failed jobs past `queue.failed.retention_days`; disable with
  `QUEUE_MAINTENANCE_ENABLED=false`.
- **`CSRFMiddleware::forContext()`** returns the instance sharing the `csrf` route middleware's token
  store; `Glueful\Notifications\UserNotifiable` is the rebuilt user recipient for scheduled sends and
  retries; `UserIdentity::normalizeScopes()` normalises array or space-delimited scope claims.
- **Webhook management routes.** `routes/webhooks.php` mounts all `WebhookController` actions under
  the API prefix, behind `auth`; reads require `system.config.view`, changes `system.config.edit`.
- **Webhook migration leaf.** `migrations/webhooks` (`glueful/framework:webhooks`) ships the
  `webhook_subscriptions` / `webhook_deliveries` schema.

### Deprecated
- **`QueryBuilder::optimize()`.** It never had any effect and is now a no-op returning the builder;
  use `QueryOptimizer::optimizeQuery()` directly.
- **`Glueful\Routing\Middleware\ValidationMiddleware`.** An unaliased subset of the `validate`
  middleware; use `->middleware(['validate'])`.
- **`#[Webhookable]`'s `only` / `except` arguments.** They never had an effect and never defined
  what a pattern matches.

### Removed
- **`queue:scheduler` stub actions.** `add`, `remove`, `enable`, `disable` and `history` printed "not
  yet implemented" yet exited 0. They and their options (`--job-name`, `--cron`, `--command`,
  `--description`, `--timeout`, `--history`) are gone; unknown actions fail and list `run, work,
  list, status, health`.
- **Unread config keys**: `cache.lock_ttl`, `cache.enable_tags`, `cache.distributed`,
  `cache.tags_store`, `lock.retry.times` (`LOCK_RETRY_TIMES` — `retry.max_wait` bounds the wait),
  `capabilities.metrics` (`METRICS_DATABASE_STORE`) and `capabilities.scheduler`
  (`SCHEDULE_DATABASE_STORE`). No code read them; core migrations install unconditionally since
  1.79, so the capability switches gated nothing.
- **`Utils::buildSearchConditions()`** (deprecated in 1.86.3). Use `whereContains()`.
- **`FailedJobProvider::setMaxRetries()` / `getMaxRetries()`** (deprecated in 1.86; never enforced).
- **`observability.tracing.driver` / `TRACING_DRIVER`** and the empty `drivers` block; only the no-op
  tracer exists.
- **`WebhookDispatcher::getSchema()`, `areTablesEnsured()`, `resetTablesEnsured()`** (runtime DDL)
  and the constructor's unused `$connection` argument.
- **`queue:scheduler --parallel`.** It was accepted and ignored.
- **`observability.tracing.service_name` / `service_version`** (`TRACING_SERVICE_NAME` /
  `TRACING_SERVICE_VERSION`). Nothing read them.

### Fixed
- **Route-definition params reach the CSRF and request-logging middleware.** The router passes
  params as strings and both middleware accepted only native ints/bools. A shared
  `MiddlewareParams` helper now reads `"300"`, `"true"`/`"false"`/`"1"`/`"0"` as well as native
  values; anything else keeps the configured default.
- **`system:check --production` validates `JWT_KEY`.** It checked `JWT_SECRET`, a variable nothing
  reads, so a correctly configured app was told to set the wrong one and a missing signing key went
  unreported.
- **The `create:extension` scaffold no longer throws when enabled.** Since 1.80 an installed package
  without a migrations declaration fails with `UndeclaredSchemaException`; the scaffold now declares
  its lane. Its commented `mergeConfig()` hint also points at the config file it actually writes.
- **The `csrf` middleware honours `config/security.php`'s `csrf` block.** The container autowired it
  with constructor defaults, so `enabled`, `tokenLifetime`, `useDoubleSubmit` and `exemptRoutes` were
  ignored (tokens lived 7200s and no route was exempt). It is now built via
  `CSRFMiddleware::fromConfig()`, falling back to the old defaults for any absent key.
- **CORS origin patterns and `development_allow_all` apply to actual responses, not just preflight.**
  Responses only got `Access-Control-Allow-Origin` for exact-list or `*` origins, so origins allowed
  by `CORS_ALLOWED_ORIGIN_PATTERNS` passed preflight and were then blocked by the browser. Preflight
  and actual responses now share one matcher (`Cors::originMatches()`); credentials still echo the
  specific origin with `Vary: Origin` and never go out with a wildcard.
- **The browser-session refresh cookie reaches the refresh and logout endpoints.** Its default Path
  was a bare `/auth/session`, but those routes live under the API prefix (`/api/v1/auth/session/*`),
  so browsers never sent it. With `SESSION_COOKIE_REFRESH_PATH` unset, the path is now
  `api_prefix() . '/auth/session'`; an explicit value still wins, and issuing and clearing share it.
- **`#[RequireScope]` no longer rejects every JWT request.** A JWT request passes when its `auth.user`
  identity carries the required scope(s) — any-of within one attribute, all-of across stacked ones,
  the same wildcard matcher as API keys. API-key behaviour is unchanged.
- **`PermissionManager` resolves by class name.** It was registered only as `'permission.manager'`, so
  resolving `PermissionManager::class` threw NotFound or fell back to an unconfigured singleton. The
  class is now the canonical id and `'permission.manager'` an alias to the same shared instance.
- **`requirePermission()` works in Gate-only apps.** With no permission provider installed it refused
  every call with "Permission system unavailable" (with its arguments swapped in the message), which
  broke `MetricsController`, `HealthController`, `ConfigController` and others. It now falls back to
  `PermissionManager::can()` so the Gate decides; unauthenticated calls are still refused and Gate
  denials still throw `UnauthorizedException`.
- **Custom `ValidationException` messages reach the response from the routing `ValidationMiddleware`.**
  It rendered a fixed "Validation failed"; an explicit message is now the envelope `message`.
- **`Handler::mapChannel()` mappings take effect.** Any exception with a `Glueful\` frame in its trace
  was logged to `framework` before app mappings were checked; app mappings are now checked first and
  the most specific class wins.
- **`LOG_LEVEL` sets `LogManager`'s minimum level.** `logging.application.level` was never read;
  unknown names fall back to `debug`.
- **`unique:` and `exists:` rules query the database.** The Validator passes its connection to them
  on every path (string rules, `#[Rule]` DTOs, `FormRequest`, `#[Validate]`); they silently passed.
- **`nullable` and `sometimes` work.** A null or empty value stops the rules after `nullable`; an
  absent field with `sometimes` skips all its rules.
- **SQLite unique violations return 409, not 500.** Bare `SQLITE_CONSTRAINT` errors are classified by
  SQLite's fixed message prefixes into the unique, foreign-key and not-null exceptions.
- **`useCurrentOnUpdate()` has an effect.** MySQL emits `ON UPDATE CURRENT_TIMESTAMP`; PostgreSQL and
  SQLite throw `UnsupportedSchemaOperationException` instead of ignoring it.
- **`ChunkedDatabaseProcessor` accepts a Glueful `Connection`.** Table chunking uses the real query
  builder (it called a nonexistent `chunkById()`); PDO and mysqli still work.
- **Persistent scheduled jobs no longer duplicate.** A `persistence => true` config job inserted a new
  `scheduled_jobs` row on every scheduler load, and each duplicate ran. Registration now updates the
  row by name and removes earlier duplicates.
- **`queue.failed.max_retries` / `retention_days` are read.** The database driver and
  `QueueMaintenance` hardcoded 5 and 30; pruning now uses `retention_days` unless
  `queue.maintenance.failed_jobs_cleanup_days` is set. `max_retries` is stored, not enforced.
- **`FileUploader::handleUpload()` accepts `$request->files->all()`.** With no `key` it always failed
  with a 500; a single file is now used, and several files return a 400 naming the keys.
- **Blob signed URLs include the API prefix.** They pointed at `/blobs/{uuid}`, which no route serves.
- **The `redis` and `database` lock stores work on a stock install.** LockProvider resolved `\Redis` /
  `DatabaseInterface`, which nothing binds; it now builds Redis via the new
  `CacheFactory::createRedisConnection()` and the DB store from the framework Connection, honouring
  `lock.ttl`, `stores.*.connection`, `retry.delay` and `retry.max_wait`.
- **`TRACING_ENABLED` gates the `tracing` middleware.** When disabled it passes requests through.
- **`cacheResponse()` stores its tags**, so `invalidateCache()` / `invalidateTags()` evict cached
  responses.
- **The file cache driver supports cache tags.** `addTags()` / `invalidateTags()` returned `false` on
  the default `file` store, so tag-based invalidation silently did nothing. Each tag now keeps a
  flock-guarded index file of its keys under the cache directory; invalidation deletes the indexed
  keys and the index, stale entries are harmless, `clear()` removes indexes, and `getCapabilities()`
  reports `tags => true`.
- **Memory alert emails are sent.** `MemoryAlertingService` only logged that it would send; it now
  delivers through a registered `email` notification channel, and with none logs one warning
  pointing to glueful/email-notification.
- **`scaffold:controller` writes to `app/Controllers` (`App\Controllers`) and prints the real
  registration step.** It wrote `api/Controllers` under a namespace the skeleton doesn't autoload and
  pointed at a nonexistent `ControllerServiceProvider`.
- **`DB_SQLITE_DATABASE=:memory:` is in-memory.** It was resolved to a file named `:memory:`.
- **`UPGRADE.md` and the `MigrationPriority::FOUNDATION` docblock are current** (the command manifest
  self-heals; core migrations run at FOUNDATION).
- **`#[RateLimit]` and `->rateLimit()` enforce their limit.** The limit was stored on the route but the
  `rate_limit` middleware was never attached unless added by hand. The router now attaches it once; an
  existing `rate_limit` / `rate_limit:…` / `enhanced_rate_limit` entry is not duplicated.
- **`#[Fields]` attaches `field_selection`, and `useAdvancedPatterns` works.** The flag makes `allowed`
  act as advanced whitelist patterns (`posts.*`, `-password`, `email:if(owner)`); strict mode rejects
  fields those patterns block.
- **`rate_limit:100,60,user` honours its third parameter** (`ip|user|endpoint`, as `->rateLimit(by:)`).
  Unknown values fall back to `ip`; before, every request was keyed by IP.
- **The rate limiter dispatches `RateLimitExceededEvent` on every 429.** Listener failures never block
  the 429.
- **A JWT's space-delimited `scope` claim is read.** OAuth-style tokens carry `scope` as one string
  (`"read:posts write:posts"`, RFC 6749 §3.3); only arrays were read, so those scopes were dropped and
  `#[RequireScope]` denied the token. The string is now split into the identity's scopes.
- **`docs/MIGRATIONS_AND_CAPABILITIES.md` is current.** It described capability-gated core migrations
  (unconditional since 1.79), a `capabilities.php` that gated schema, provider `loadMigrationsFrom()`
  for packages (manifest declaration since 1.80) and batch rollback; it now matches the code.
- **Routes loaded from the route cache keep their rate limits, `#[Fields]` and `#[RequireScope]`.**
  The compiled cache wrote only handler, middleware, path and constraints, so a cache-hydrated route
  lost its limits and cost (no `rate_limit`), its field projection (no `field_selection`), its version
  config, and its scope groups — `require_scope` then saw no requirement and **let requests through**.
  The cache now persists and restores that config (format v3).
- **`#[RateLimit]` on a controller class applies to every route in it.** Only method attributes were
  read; a method-level `#[RateLimit]` now replaces the class-level set for that method.
- **`fields:analyze` and `fields:validate` recognise `#[Fields]` routes.** They checked only explicit
  middleware and missed the auto-attached `field_selection`. New helper: `Route::hasFieldSelection()`.
- **Timestamped models save without datetime casts.** `created_at` / `updated_at` (and any
  `DateTimeInterface` attribute) are formatted with the model's date format before the write instead
  of binding a `DateTimeImmutable` to PDO; assigning a string to a `datetime`-cast attribute no longer
  throws.
- **`scaffold:model` output loads.** The template declared `protected bool $timestamps`, a fatal
  visibility mismatch with the public property on `Model`.
- **ORM soft deletes do what their names say.** `withTrashed()` includes trashed rows, `onlyTrashed()`
  returns them, `delete()` marks the instance `trashed()`, `restore()` clears `deleted_at`, and
  instance and builder `forceDelete()` issue a real `DELETE`.
- **All model events reach their callbacks, and `false` cancels.** `trashed`, `restoring`, `restored`,
  `forceDeleting` and `forceDeleted` callbacks were dropped; a `false` return from
  `saving`/`creating`/`updating`/`deleting`/`restoring`/`forceDeleting` now cancels the write.
- **`AsEncryptedString` uses the framework `EncryptionService`** (AES-256-GCM under `APP_KEY`,
  rotation-aware, AAD `<table>.<column>`); legacy AES-256-CBC values still decrypt and are
  re-encrypted the next time they are saved.
- **`belongsToMany` eager loading works, and `detach()` / `sync()` / `toggle()` change pivot rows.**
  `with('roles')` failed with "no such column" (the eager query skipped the pivot join), and
  `detach($ids)` matched no rows. `sync()` also reports `updated` for kept ids whose pivot changed.
- **Nested and through-relation eager loads load every parent.** With `with('posts.comments')` only the
  first post got its comments; `hasManyThrough` / `hasOneThrough` eager loads failed.
- **`withCount()` adds `{relation}_count` to results.** It was accepted and ignored; counts run as one
  grouped query per relation and honour a constraint closure.
- **`whereHas()` and related methods apply their constraint closure.** The closure was dropped, and
  belongsTo / belongsToMany / through relations were correlated on the wrong columns. Nested relations
  (`posts.comments`) are supported.
- **`loadCount()` counts are no longer saved.** A later `save()` tried to write the nonexistent
  `{relation}_count` column.
- **ORM `paginate()` returns models with eager loads.** It returned raw rows and ignored `with()` /
  `withCount()`.
- **Listeners that are not container services run.** `subscribe()` autowires unregistered listener
  classes instead of wiring a lazy reference that failed at dispatch and was silently skipped.
- **Scheduled notifications deliver on their requested channels.** The channels and failure policy are
  kept with the notification and used when it falls due, and the rebuilt user recipient routes
  `email` to the user's address (it was `no_recipient`). Email **retries** had the same gap and route
  through the same recipient.
- **The container's `FailedJobProvider` honours `queue.failed.*` config.** It always used 30 days.
- **CSRF exempt routes match under the API prefix.** `exemptRoutes` entries such as `auth/login` and
  `webhooks/*` now match `/api/v1/...`; full-path entries keep working.
- **Cookie-authenticated writes no longer skip the CSRF origin check.** `skip_for_bearer_auth` ignored
  that the `Authorization` header was injected by `session_cookie`.
- **Login CSRF tokens validate on the first authenticated write.** The token is bound to the new
  session and stored in the shared CSRF cache instead of nowhere.
- **`GET /csrf-token` tokens validate.** The endpoint issued tokens from a context-less middleware with
  no token store, so the `csrf` route middleware rejected them.
- **String `scope` claims no longer drop `auth.user`** in `AuthToRequestAttributesMiddleware`.
- **`security.api_keys.allow_query_param` is in the shipped config** (`API_KEY_ALLOW_QUERY_PARAM`,
  default `false`).
- **`withPurpose()` reaches query logs and `QueryExecutedEvent`.** The purpose never left the builder
  and the builder's logger had no context, so the event never fired. It now fires (debug or not) only
  when a listener exists. A purpose set on a `clone()` no longer tags the original's queries.
- **MySQL `ssl.*` config is applied.** CA / cert / key / `verify_cert` map to `PDO::MYSQL_ATTR_SSL_*`
  when SSL is enabled and at least one certificate path is set.
- **`uuid` accepts RFC 9562 v6/v7/v8 UUIDs.**
- **OpenAPI tags skip the API prefix.** Under `/api/v1` every operation was tagged "Api".
- **`generate:openapi --clean` keeps hand-authored fragments.** Only the generated `routes/` and
  `extensions/` folders are removed.
- **`#[Webhookable]` / `DispatchesWebhooks` dispatch webhooks.** `WebhookEventListener` was never
  registered; it now is at boot (when `events.enabled` and `api.webhooks.enabled` are on), and the
  dispatch options `queue`, `connection` and `delay` are honoured.
- **`Webhook::subscribe()` works on a fresh database.** Tables come from the migration; the runtime
  DDL in `WebhookDispatcher` is gone.
- **Webhook config is read.** `signature_header`, `signature_algorithm`, `retry.backoff` and the
  queue `connection` apply to deliveries, and the OpenAPI webhooks block documents the configured
  signature header.
- **One webhook signing scheme.** `WebhookDeliveryService` signs like subscription deliveries.
- **`api.rate_limiting.enabled` (`API_RATE_LIMITING_ENABLED`) switches rate limiting off.** It was
  never read, so limits always applied.
- **`api.field_selection.enabled` switches field selection off.** It was never read.
- **The shipped CSRF exemption no longer covers the webhook management API.** `webhooks/*` was meant
  for inbound receivers, but matching under the API prefix it also exempted the authenticated
  `/api/v1/webhooks/{subscriptions,deliveries}` routes. It is narrowed to `webhooks/inbound/*`.

## [1.90.0] - 2026-10-11 — Alsciaukat

### Upgrade Notes
- **An app without its own file-cache path now caches in `<app>/storage/cache`.** The framework
  config's `cache.stores.file.path` defaulted to the framework's own folder (under vendor/); it is
  now unset, and the file driver resolves the app's storage. Set `CACHE_FILE_PATH` to keep a
  different location. An app whose `config/cache.php` sets the path is unaffected.

### Fixed
- **The file cache lives in the app's `storage/cache`, never in vendor/.** The cache service was
  built without the application context, and the file driver looked up a config key no app
  defines, so file-cache entries landed in `vendor/glueful/framework/storage/cache` — unwritable
  wherever the web server cannot write the code, which left the site without a cache. The driver
  now uses `cache.stores.file.path` (`CACHE_FILE_PATH`), else `<app>/storage/cache`; services that
  create a cache or a logger without a context use the one set at boot.
- **Writing `.env` keeps its mode and group, and leaves an unchanged file alone.** Every write
  replaced it with a fresh temp file — mode 0600, in the writer's own group — so a web server that
  reads `.env` through its group lost access after the deploy user ran an install or provision.

## [1.89.0] - 2026-10-11 — Alsafi

### Added
- **`queue:restart`**: running workers exit after their current job once it is run, so a supervisor
  restarts them on newly installed code. The signal is a timestamp in the cache; a worker started
  after it keeps running, and without a cache store nothing is signalled.

## [1.88.5] - 2026-10-07 — Alrescha

### Fixed
- **An after-commit callback that writes in a transaction of its own no longer loops.** The
  outermost commit ran its after-commit callbacks before taking them off the queue, so a callback
  that opened and committed a transaction (an event listener recording something, say) found them
  still queued and ran them again — without end, until the request ran out of memory, long after
  the data had committed. Commit and rollback now clear a level's callbacks before running them; a
  rollback callback's own transaction no longer runs the rolled-back work's after-commit callbacks
  either.
- **API metrics that fail to flush are re-queued without a fatal error when no cache is
  configured.** The re-queue called the cache directly where every other call guards for a missing
  one. PHPStan 2.3.0 flagged it, along with four loops that reused a variable already in use; those
  are renamed, with no behaviour change.

## [1.88.4] - 2026-10-05 — Alrescha

### Fixed
- **A resized image over 1MB no longer answers 500 after its first request.** The image route
  caches each variant; the Redis driver's serializer wrote values of any size but refused anything
  over its 1MB limit on the way back, so every later request for that variant failed. The
  serializer now enforces the limit when writing too. The Redis driver answers `false` from `set()`
  for a value it cannot store and treats an entry it cannot read as a miss, as the file driver
  already did. The image route renders a variant again when the cache cannot answer, and serves one
  it cannot store uncached. Variants already cached over the limit are rendered again instead.

## [1.88.3] - 2026-10-03 — Alrescha

### Fixed
- **Turning an extension on over HTTP takes effect under OPcache.** `config/extensions.php` and
  `bootstrap/cache/extensions.php` are PHP files the framework writes and then requires. A
  PHP-FPM worker with OPcache kept reading its compiled old copy, so an extension enabled in a web
  request could rebuild the cache from the old list, and the next request booted without it.
  `ExtensionStateWriter` and the extension cache writer now invalidate the file they wrote. A
  change made from the CLI still reaches PHP-FPM only when OPcache next checks the file's
  timestamp (or after a reload, with `opcache.validate_timestamps=0`).

## [1.88.2] - 2026-10-03 — Alrescha

### Fixed
- **`extensions:cache` works before the database is set up.** Since 1.88 the extension-state lock
  was a PostgreSQL advisory lock on PostgreSQL, so `composer create-project` failed at its
  `extensions:cache` step while `.env` still held placeholder credentials. `ExtensionStateMutex`
  guards files, so it is now a file lock on every driver and needs no database. It is re-entrant
  within a process. Its `$db` parameter is accepted and ignored.

## [1.88.1] - 2026-10-03 — Alrescha

### Fixed
- **A change to the extension list that can't get the lock says so, and records it.** When
  `ExtensionStateMutex` times out because another change is still running, it throws
  `LockContentionException` (a `RuntimeException`, as before), so a caller can answer "busy, try
  again". The schema executor's `enable()` and `disable()` record that operation as failed, with the
  reason, instead of leaving it running.

## [1.88.0] - 2026-10-03 — Alrescha

### Added
- **Route-table signature inputs.** `ApplicationContext::setRouteSignatureInput($name, $value)` adds
  application state to the compiled route table's signature. A table compiled under one state is
  rejected by a context booted under another, including a table first built on a cold cache. Set it
  before routes are registered, from the state the routes are registered by.
- **One lock for every enabled-list change.** `extensions:enable`, `extensions:disable`,
  `extensions:cache` and the schema executor hold `ExtensionStateMutex`, from reading the list (or
  resolving providers) through rebuilding the extension cache, so two changes can't overwrite each
  other's edits to `config/extensions.php` or the cache. It's a PostgreSQL advisory lock on
  `glueful:extension-state`, or a file lock on other drivers. Applications that write the list
  themselves take the same lock (`ExtensionStateMutex::within()`). `ExtensionManager::rebuildCache()`
  is the locked rebuild `extensions:cache` now uses.

## [1.87.0] - 2026-09-22 — Alrakis

### Upgrade Notes
- **Set `MAIL_HOST` and `MAIL_FROM` if your app sends mail.** They no longer fall back to
  `smtp.mailtrap.io` and `noreply@glueful.com`; with either unset, the email channel reports
  itself unavailable.
- **A PostgreSQL search that relied on matching case now matches any case**, and a `%` or `_` a
  client sends is matched as that character. `WhereClauseInterface` gains the four text-match
  methods; a custom implementation must add them.
- **Uploaded images are now stripped of their metadata** by default. Set
  `UPLOADS_STRIP_EXIF=false` to keep it.
- **List `blob_purge` in your `config/schedule.php`** to purge deleted uploads: an app's schedule
  replaces the framework's list.

### Added
- **Deleted uploads are purged.** Deleting a blob only marked it, so its file stayed on the disk
  for good. `blobs:purge` and the new scheduled `blob_purge` job remove the file, through the disk
  the blob names, and then the row, once `uploads.purge_deleted_after_days` (30 by default,
  `UPLOADS_PURGE_DELETED_AFTER_DAYS`) have passed. A blob whose file cannot be removed keeps its row
  for the next run (`Glueful\Uploader\BlobPurger`).

### Deprecated
- `Utils::buildSearchConditions()` writes the search term into raw SQL unescaped. Use
  `QueryBuilder::whereContains()`; it is removed in 1.88.

### Fixed
- **Every response carries the baseline security headers.** JSON API responses and the API
  reference went out with none: the `security_headers` middleware is opt-in per route and only SPA
  documents set their own. The response chokepoint that applies CORS and the CSP now adds
  `X-Content-Type-Options: nosniff` and `Referrer-Policy: strict-origin-when-cross-origin`, only
  where a response has not set them (`Glueful\Http\BaselineSecurityHeaders`). Framing and HSTS
  stay per route and with whatever terminates TLS.
- **Two commands with the same name are reported.** Symfony keeps the last command added under a
  name, so two packages declaring one name shadowed each other in silence. The last one still
  wins, and the console now logs which class a name was taken from.
- **A command an extension discovers after the console exists gets the app's container.**
  `ServiceProvider::discoverCommands()` built such a command with no arguments, so a
  `BaseCommand` made itself a fresh, never-booted container and context and worked on different
  state than the app. It now gets the booted ones, as deferred commands already did
  (`Glueful\Console\CommandFactory`).
- **Unconfigured mail is reported as unconfigured.** `services.mail` defaulted the SMTP host to
  `smtp.mailtrap.io` and the sender to `noreply@glueful.com`, so an app that never set up mail
  looked configured: the email channel said it was available, and sends failed later or went out
  under a domain the app does not own. Both default to unset now.
- **Text search folds case on every database and matches the term literally.** Search and the
  `contains`, `starts` and `ends` filters wrote `column LIKE '%term%'` from user input:
  case-sensitive on PostgreSQL while MySQL and SQLite fold case, and a `%` or `_` in the term was
  a wildcard. They now use the new `whereContains()`, `orWhereContains()`, `whereStartsWith()` and
  `whereEndsWith()` on the query builder, which lower-case both sides and escape the term.
- **A resized image follows its blob when the file changes in place.** The variant cache and its
  ETag were keyed on the blob's uuid and the resize parameters, so after an image was optimized
  or replaced under the same uuid the old variant was served, and revalidated as unchanged, for as
  long as the cache lived (seven days by default). The blob's size and last update now version
  both.
- **A command a framework upgrade adds shows up in production.** The production command manifest
  was rediscovered only when a listed class disappeared, so a new framework command stayed
  missing until someone deleted `storage/cache/glueful_commands_manifest.php`. The manifest now
  records the framework version that wrote it and is rediscovered when that changes.
- **Uploaded images lose their embedded metadata, as `uploads.security.strip_exif` promised.**
  The setting was on by default and read by nothing, so a phone photo kept its GPS position,
  camera and timestamps in the stored original. JPEG, PNG and WebP uploads are now stripped of
  EXIF, XMP, IPTC and comments before they are stored, without re-encoding; a JPEG keeps its
  orientation (`Glueful\Uploader\ImageMetadataStripper`). `uploads.security.scan_uploads` is read
  too; the uploader only looked at `filesystem.security.scan_uploads`, which still applies when
  the new key is unset. The unread `validate_mime_by_content` and `max_filename_length` are gone:
  content is always inspected, and stored names are always generated.

## [1.86.2] - 2026-09-22 — Alpherg

### Fixed
- **An empty array in config adds nothing again.** 1.86.0 made a list replace the list below it,
  and PHP counts `[]` as a list: a package shipping `'source_roots' => []` wiped the uploads root
  another package contributed, so admin-started imports in Thallo could not find their file. An
  empty array now leaves the value below it alone, as it did before 1.86.0; a non-empty list still
  replaces.

## [1.86.1] - 2026-09-22 — Alpherg

### Fixed
- **A job that releases itself is retried.** The worker runs a fresh instance of the job class,
  with no driver, so a job's own `release($delay)` (a scheduled retry) only set a flag: the queue
  wrapper deleted the row and the job never ran again. A failed webhook delivery was marked
  "retrying" and never retried. `DatabaseJob` and `RedisJob` now carry out the release on the
  queued job, with the delay the job asked for (`Job::requestedReleaseDelay()`).

## [1.86.0] - 2026-09-22 — Alpherg

### Upgrade Notes
- **Config lists are replaced, not merged by position.** A list your app's config sets (a
  `config/schedule.php` `jobs` list, above all) now replaces the framework's list whole instead of
  being merged into it entry by entry. If you relied on framework entries past the end of your own
  list, add them to it. To get the new `webhook_cleanup` job, add it to your `jobs`.
- **Delete the config nothing read** from your own copies (listed under Removed). Leaving it
  changes nothing.
- **List your permission middleware** in `permissions.enforcing_middleware` if you enforce
  permissions in route middleware, so `permissions:diff` counts them.
- **`security:check` can now fail** where it used to pass: its checks run for real. Fix what it
  reports (a world-readable `.env`, a short signing secret, CORS `*` with credentials …).
- **A scheduled backup that makes no dump now fails its job** instead of logging "completed", and
  it takes the stock database config: a PostgreSQL or MySQL site needs `pg_dump` or `mysqldump`
  on the scheduler host.
- **"Send test event" refuses local and private addresses**, as queued deliveries already did;
  test against a public endpoint or a tunnel.

### Added
- **Failed queue jobs can be listed, retried and removed.** A job that exhausted its attempts went
  to `queue_failed_jobs` with no way back: no command, no screen. `queue:failed` lists them (job
  class, queue, error), `queue:retry <uuid>… | --all [--queue=]` puts them back as new jobs,
  `queue:forget <uuid>` deletes one and `queue:flush [--queue=]` deletes them all. They work on any
  connection whose driver implements the new `Glueful\Queue\Contracts\FailedJobStore`: the
  database driver (`queue_failed_jobs`) and the Redis driver (`queue:{name}:failed` lists) both do.
  A retry verifies the stored payload's signature first, so a payload altered after it failed is
  refused, never re-signed.
- **`webhook:cleanup` and a scheduled `webhook_cleanup` job.** `api.webhooks.cleanup`
  (`keep_successful_days`, `keep_failed_days`) was read by nothing, so delivery records, payloads
  included, were kept for ever. `Webhook::cleanup()` deletes delivered records past the first and
  failed records past the second; pending and retrying ones stay. `WebhookCleanupJob` runs it daily
  from the default `config/schedule.php` (`WEBHOOK_CLEANUP_ENABLED`). A site whose own schedule
  replaces the default adds the job itself.

### Fixed
- **An app's config lists replace the framework's instead of merging by position.** Config files
  were layered with `array_replace_recursive`, which merges lists index by index: an app's third
  scheduled job took every key it lacked (`enabled`, `parameters`, `queue` …) from the framework's
  third job, and framework jobs past the end of the app's list ran too. Maps still merge key by key;
  a list an app sets (or a package default a file overrides) now replaces the list below it.
- **`permissions:diff` sees permissions enforced by route middleware.** It read only
  `#[RequiresPermission]` / `#[RequiresRole]` attributes, so an app enforcing permissions as
  `->middleware('content_permission:content.view')` had every permission reported as declared but
  unenforced. List such middleware in the new `permissions.enforcing_middleware` config; their
  parameters (comma-separated) count as enforced.
- **`security:check` checks what it reports.** Five of its seven steps were hard-coded passes that
  printed "validated". Now: health checks the database answers; file permissions checks `.env` is
  private to its owner and `storage/` is writable; configuration checks `APP_KEY`, `JWT_KEY` and
  `TOKEN_SALT` are set and at least 32 characters; authentication checks access tokens live at most
  a day and refresh tokens at most 90 days; network checks CORS does not allow every origin with
  credentials. The security commands also receive the booted container and context instead of
  building an unbooted one.
- **The production validation recommends only what does something.** It recommended
  `FORCE_HTTPS` and `HSTS_HEADER`, which nothing reads, and judged `DB_PASSWORD` whatever the
  engine, so a PostgreSQL site with an empty password passed. It now judges the active engine's
  password (`DB_PGSQL_PASSWORD` for pgsql, `DB_PASSWORD` for mysql, none for sqlite).
- **A working database queue reports healthy.** `DatabaseQueue::healthCheck()` probed the
  connection with a table-less query the builder refuses, so it always reported the connection
  failed.
- **`LOG_RETENTION_DAYS` and the notification retry limit take effect.** The default schedule passed
  `retentionDays` and `limit` where `LogCleanupJob` and `NotificationRetryJob` read
  `options.retention_days` and `options.limit`.
- **Saved values are data, not SQL.** `QueryValidator` refused any value reading like `"; delete …"`
  or `"; drop …"`: a CMS import failed on the sentence "would be deleted; delete nothing". Values
  are always bound parameters, so the check protected nothing. It also raised a warning for any
  value over 64 KB, which the error handler turns into an exception, so a long article could not be
  saved. Values are no longer inspected; the empty-array check (an invalid `IN ()`) and the refusal
  of an UPDATE or DELETE without conditions stay.
- **`FailedJobProvider` works against the table the migration creates.** It was written for
  columns `queue_failed_jobs` never had (`retryable`, `retry_count`, `job_class`,
  `exception_class`, `last_retry_at`): `log()` failed on insert, `retry()`, `retryAll()` and
  `getStats()` failed on read, the requeue step was a stub that never put a job back, and the
  hourly trend used MySQL's `HOUR()`. It now records, lists, requeues (after verifying the stored
  signature), forgets, flushes, prunes and summarises over the stock columns on every engine, with
  the job and exception class read from the payload and message. Public signatures are unchanged;
  it gains `requeue()` (returns the new job's uuid and throws on a refused payload),
  `flushCount()`, `prune()` and an optional sixth constructor argument, the driver a retry pushes
  onto. The database driver and the `queue:*` failed-job commands now go through it, so there is
  one implementation. Filters other than `connection`, `queue`, `from_date` and `to_date` are
  refused rather than ignored. A stored failure's `exception` now starts with the exception class.
  `QueueMaintenance` reports the number of failures it pruned, not `1`.

- **Deleting a webhook subscription deletes its deliveries.** Nothing linked them (the tables are
  created at first use, with no foreign key), so the rows stayed, reachable from no endpoint.
- **`Webhook::reset()` also clears the context**, so state set by one test cannot leak into the
  next.
- **A model created through the ORM carries its own id.** `Model::performInsert()` took
  `insert()`'s return value as the new primary key, but `insert()` returns the affected-row count,
  so every auto-increment model came back with id 1: a queued job, child row or later update keyed
  on it pointed at the first row in the table. New `QueryBuilder::insertGetId()` (with
  `InsertBuilder::insertGetId()` and `QueryExecutor::executeInsertGetId()`) reads the generated id
  from the connection that ran the insert, and the ORM uses it. When an insert generates no id (a key
  filled by a column default rather than a sequence, where PostgreSQL has no `lastval`), it returns
  null and the model's key is left as the database set it, instead of failing the insert.
- **Webhooks deliver.** `WebhookDispatcher` and `Webhook::retry()` handed `QueueManager::push()` a
  `DeliverWebhookJob` object where it takes a class name, a `TypeError` under `strict_types`: every
  delivery row stayed `pending`, the event listener's error was only logged, and Retry answered 500.
  Both now queue through `DeliverWebhookJob::enqueue()`, which pushes the class and the delivery id;
  a retry goes to the configured `api.webhooks.queue`. The job scaffold's dispatch examples showed
  the same object form and now show `push(Job::class, $data, $queue)`.
- **A test webhook cannot reach private addresses.** `Webhook::test()` posted to any URL; only a
  queued delivery checked the destination. It now applies the delivery's guard (scheme, localhost,
  private, reserved, link-local and metadata ranges) and its DNS pinning before any request.
- **The scheduled database backup backs up.** `DatabaseBackupTask` read flat `driver`, `database`,
  `username` and `password` keys the stock `config/database.php` does not have, so every stock site
  took the `mysqldump` path with empty credentials; the `PGPASSWORD` it prepared was never passed to
  `pg_dump`, and the MySQL password went on the command line. It now reads `engine` and that
  engine's `host`/`port`/`db`/`user`/`pass`, runs the dump tool without a shell with the password in
  `PGPASSWORD` or `MYSQL_PWD` (and `PGSSLMODE` from `sslmode`), writes and prunes backups in one
  directory (`app.paths.backups`, else `storage/backups`), and logs "failed" instead of "completed"
  when no backup was made. `DatabaseBackupJob` passes its context to the task and fails when no
  backup was created, so the queue records it and `failed()` logs it.
- **Two database-queue workers never run the same job.** `DatabaseQueue::pop()` selected the next
  job and reserved it by uuid alone. The reservation is now a claim that lands only while the row is
  still unreserved; a worker that loses it tries the next candidate. No row locks are needed, so it
  holds on SQLite, MySQL and PostgreSQL.

### Removed
- **Config that nothing read.** The `sync` and `null` queue connections (no such drivers exist);
  the schedule's `settings` block, `queue_mapping`, and each job's `queue`, `timeout` and
  `retry_attempts` (config jobs run inline in the scheduler process; the file now says so);
  `app.force_https`; the `security.headers` block (the `security_headers` middleware is configured
  per route); the unused `force_https` keys in that middleware's profiles; and from `.env.example`,
  `HSTS_HEADER`, `FORCE_HTTPS`, `SCHEDULE_QUEUE_*` and `MAIL_BCC`. Delete them from an app's own
  copies of these files; leaving them changes nothing.

### Deprecated
- **`FailedJobProvider::setMaxRetries()` and `getMaxRetries()`.** A retry creates a new job with
  fresh attempts and the table keeps no retry count, so nothing enforces the value. Removal in
  1.88.

## [1.85.8] - 2026-09-15 — Alphard

### Fixed
- **A scheduled framework job never fails its tick on the logger lookup.** With their context
  restored (1.85.7), `NotificationRetryJob`, `SessionCleanupJob`, `LogCleanupJob`,
  `CacheMaintenanceJob` and `DatabaseBackupJob` resolved `LogManager` from the container
  unguarded, and a container that binds none — a skeleton install — failed every due tick with
  `Service 'Glueful\Logging\LogManager' not found`. The five jobs share one guarded lookup that
  falls back to the static instance.

## [1.85.7] - 2026-09-15 — Alphard

### Fixed
- **Scheduled framework jobs keep the application context.** `JobHandlerResolver` hands the
  context to a job's constructor, but `NotificationRetryJob`, `SessionCleanupJob`,
  `LogCleanupJob`, `CacheMaintenanceJob` and `DatabaseBackupJob` overrode that constructor
  without the parameter and dropped it. The notification retry job then threw
  `NotificationContextRequiredException` on every due tick (`queue:scheduler run` failed every
  tenth minute on a fresh install); the others ran context-less. Every one now forwards the
  context.

## [1.85.6] - 2026-09-13 — Alphard

### Fixed
- **A vector image served with a width hint is the original, not a 422.** `GET /blobs/{uuid}?width=160`
  took every `image/*` blob into the resizer, whose raster validator only knows JPEG, PNG, GIF and
  WebP, so an SVG answered `422 Unprocessable Content` to any thumbnail request. Only raster
  formats take the variant path now; SVG (and any other non-raster image type) falls through to
  the original bytes with the resize parameters ignored.

## [1.85.5] - 2026-09-13 — Alphard

### Fixed
- **A failed token generation can no longer poison every later login.** The JWT provider
  answers empty strings for both tokens when generation throws (a missing or invalid JWT key,
  an unsupported algorithm), and `createUserSession()` accepted them — an empty string is a
  string — stored a session, and issued a refresh token of `""`. Its hash is a constant, so the
  first such login left a row in `auth_refresh_tokens` and every login after it answered
  `409 A conflicting record already exists` on the unique token hash, with nothing in the logs.
  Empty tokens are a failed login now (`TokenManager::tokensAreUsable()`), the refresh-token
  store refuses an empty token outright, and the provider logs the swallowed cause.
- **Unique-constraint violations are reported.** They were on the handler's do-not-report list,
  so a 409 from the database left no trace. They are logged at warning with the driver's detail
  (the constraint name); the client response is unchanged.

## [1.85.4] - 2026-09-12 — Alphard

### Fixed
- **Jobs declared in `config/schedule.php` run.** The in-memory registration wrapped each job
  in a callback that only returned its handler class name, so `queue:scheduler run` logged
  "Executed job (0ms)" and never instantiated the handler: every config-declared job was a
  no-op unless it had been persisted to the `scheduled_jobs` table. Config jobs now resolve
  and run their handler exactly as database jobs do (`JobInterface` required, the application
  context handed over), and a job declared `enabled => false` is skipped, as the key always
  promised.
- **`queue:scheduler` runs with the booted context.** The command built the scheduler without
  a context, so `config/schedule.php` was resolved from the working directory and handlers
  that need the context could not run.
- **`queue:scheduler list` no longer fails** on a job without an `enabled` key.

## [1.85.3] - 2026-09-12 — Alphard

### Fixed
- **The boot environment is read the way `env()` reads everything else.** `Framework::create()`
  and a console command's default context chose the environment from `$_ENV['APP_ENV']` alone,
  which is empty under PHP's default `variables_order` whenever the process itself exports
  `APP_ENV` (a CI job, a container): Dotenv's immutable loader skips a key the real environment
  already holds. A CLI run then booted as `production` (a skeleton bootstrap as `development`),
  its `config/{env}/` overrides were not applied, and `extensions:cache` compiled the wrong
  enabled list for whoever booted next. Both read `env('APP_ENV')` now. The encryption cast's
  `ENCRYPTION_KEY` and queue maintenance's config fallback, the last `$_ENV`-only reads without
  a fallback, read through `env()` too.
- **The extension cache records the environment it was compiled for.**
  `bootstrap/cache/extensions.php` returns `['environment' => …, 'providers' => […]]`; a boot
  under a different environment logs the mismatch and resolves live outside production
  (production boots from its cache regardless). A bare-list cache written by an older framework
  is still honoured; `ExtensionManager::readCacheFile()` reads either shape, and cached classes
  are checked to be service providers exactly as live discovery checks them.

### Upgrade Notes
- A skeleton bootstrap that passes `$_ENV['APP_ENV'] ?? 'development'` to `withEnvironment()`
  has the same blind spot; pass `env('APP_ENV', 'development')` instead (the api-skeleton does
  as of this release).

## [1.85.2] - 2026-09-12 — Alphard

### Fixed
- **`env()` sees variables the real process environment holds.** The helper read `$_ENV` alone,
  which PHP fills only when `variables_order` includes "E" (the php.ini defaults do not) — and
  Dotenv's immutable loader skips any key the real environment already holds. Under a CI job
  or a container that exports `DB_*`/`APP_*`, every `env('DB_DRIVER', 'sqlite')` therefore
  returned the default until the installer published its credentials into `$_ENV`: a Postgres
  install's first connections (the shared repository connection created at boot, the RBAC
  provider) silently went to sqlite, and a fresh install's role grants failed with "no such
  table: permissions". `env()` now reads `$_ENV`, then `$_SERVER`, then `getenv()`, with the
  same boolean/null casting for all three. A test that wants a key absent must clear it from
  the real environment too (`putenv('KEY')`), as `LoggingConfigProfileTest` now does.

## [1.85.1] - 2026-09-12 — Alphard

### Fixed
- **`migrate:run` adopts previous sources even when nothing is pending.** The command returned
  at "No pending migrations found" before the adoption step ever ran, so a database whose rows
  were recorded under a lane's previous source names stayed that way until some other migration
  arrived. `MigrationManager::adoptPreviousSources()` is public and the run command calls it
  first (never in a dry run); every migration run still adopts before it starts.

## [1.85.0] - 2026-09-12 — Alphard

### Added
- **`previous_sources` on migration descriptors.** The ledger records every applied file under
  its source (the declaring package), so files that change owner — an application that becomes
  a package (rows recorded as `app`), a renamed package, a lane split out of a package — used to
  look brand new to every existing database. A lane may now declare the names its files were
  recorded under before (`"previous_sources": ["app"]` in `extra.glueful.migrations`, or the new
  fourth argument of `ServiceProvider::loadMigrationsFrom()`): rows under a previous source count
  as applied, and the next `migrate:run` / `migrateSources()` rewrites them to the current source
  (only for files the lane ships, so a previous source that is still a live lane keeps its own
  rows). `MigrationDescriptor::$previousSources`, `MigrationManager::addMigrationPath(...,
  $previousSources)`. Documented in `docs/MIGRATIONS_AND_CAPABILITIES.md`.

### Upgrade Notes
- No action required. The key is optional; without it nothing changes.

## [1.84.0] - 2026-09-11 — Alnitak

### Upgrade Notes
- **The API reference moved from `/docs` to `/api-docs`.** The reference UI and its
  `openapi.json` are now served at the path in `documentation.route_prefix` (env
  `API_DOCS_PATH`, default `/api-docs`), leaving `/docs` to the application's own
  documentation. Bookmarks, links and tooling that used `/docs` need the new address — or set
  `API_DOCS_PATH=/docs` to keep the old one. Regenerate the UI page
  (`php glueful generate:openapi --ui`) so it loads the spec from the configured path; a page
  generated before this release still points at `/docs/openapi.json`. Mirror `API_DOCS_PATH`
  into your `.env.example` if you keep one.

### Added
- **`API_DOCS_PATH`** (`documentation.route_prefix`) — the URL path of the API reference. One
  setting now drives the route group in `routes/docs.php`, the spec URL every generated UI page
  (Scalar, Swagger UI, Redoc) embeds, `app.urls.docs`, and the URL `generate:openapi` prints.
  Normalised to a leading slash and no trailing slash; empty or `/` falls back to the default.
  `Glueful\Support\Documentation\ApiDocsPath` is the resolver.

### Changed
- **Default API-docs path is `/api-docs`** (was `/docs`, hard-coded in four places). A framework
  claiming `/docs` collided with any application that documents itself there.

## [1.83.4] - 2026-09-11 — Alnilam

### Fixed
- **A mounted SPA document may frame itself and its own `blob:` documents.** The document CSP
  `SpaMountController` sends (`SecurityHeaders::DEFAULT_DOCUMENT_CSP`) had no `frame-src`, so
  `default-src 'self'` applied and a browser refused an iframe pointing at a `blob:` URL the
  page minted itself — a CMS admin previewing its rendered header/footer showed nothing but
  "Framing 'blob:…' violates … default-src 'self'". The policy now carries
  `frame-src 'self' blob:`. Framing the same origin and the document's own blobs is the
  document's own content; no third-party origin is allowed and `frame-ancestors 'self'` is
  unchanged. A mount's explicit `csp` override is untouched.

## [1.83.3] - 2026-09-09 — Alnilam

### Fixed
- **The production container is compiled once, atomically, under a signed name.** Every
  PHP-FPM worker compiled the container on its own boot and rewrote one shared
  `CompiledContainer.runtime.php` before requiring it: a 783 KB write per request, workers
  requiring a file another worker was mid-writing ("Unclosed '{' on line 9557" → silent
  runtime-container fallback), and — with OPcache not revalidating timestamps — workers executing
  whatever version of the file they cached first, long after a deploy rewrote it. The artifact is
  now `CompiledContainer_<signature>.php`, where the signature (new `DefinitionSignature`) is a
  cheap hash of the definitions it was built from: a boot reuses the artifact while nothing
  changed and compiles a new one — a path OPcache has never seen — when a service, alias, factory,
  tag or the framework version changes. Writes go to a temp file renamed into place, so a reader
  only ever sees a complete file; artifacts for other definition sets are pruned. Compiled
  containers now carry `DEFINITIONS_SIGNATURE`, and a `container:compile` artifact is used only
  when its signature matches this boot (unsigned, pre-1.83.3 artifacts are treated as stale).

## [1.83.2] - 2026-09-08 — Alnilam

### Fixed
- **The Installer publishes freshly written database credentials to the running process.** A
  fresh `create-project` boots with the sample's placeholder credentials and the operator types
  real ones at the provision prompt (or passes `--db-*`). The Installer wrote them to `.env` and
  migrated over an injected connection, but any migration that opens its OWN connection — pack
  permission seeds, Aegis's role seed — still read the boot-time placeholders and failed with
  "role your_database_user does not exist". After writing credentials the Installer now sets
  them on `$_ENV`/`$_SERVER`/`putenv` and drops the context's cached `database` config
  (new `ApplicationContext::forgetConfig()`), so every later connection in that process sees the
  real database. No change when `.env` already held real credentials.

## [1.83.1] - 2026-09-08 — Alnilam

### Fixed
- **A production recommendation no longer degrades the config health check.** `HealthService::checkConfiguration()`
  folded every `SecurityManager` recommendation (an empty `CSP_HEADER`, say) into its
  `warning` status, so a deliberately configured host reported degraded health to every
  monitor. Recommendations now ride along under their own `recommendations` key on the check
  while the status stays `ok`; production warnings still fail the check as before.
- **Production recommendations are logged once per boot cache, not once per request.**
  PHP-FPM boots the framework per request, so every applicable `[security] RECOMMENDATION`
  (e.g. an empty `CSP_HEADER`) landed in the error log on every hit. `RecommendationLog` keeps
  a marker under the app's `storage/cache`: the same set stays silent until it changes or the
  cache is cleared; an empty set drops the marker so a regression is logged again. Warnings
  keep their per-request logging.

## [1.83.0] - 2026-09-08 — Alnilam

### Upgrade Notes
- If your `.env` already carries a non-empty `CSP_HEADER`, that value is now sent as
  `Content-Security-Policy` on every response without a policy of its own. Review it before
  upgrading (or set `CSP_REPORT_ONLY=true` first and read the browser console). Empty stays a
  no-op, which is what every shipped `.env.example` has.

### Added
- **`CSP_REPORT_ONLY`** — when `true`, `CSP_HEADER` goes out as
  `Content-Security-Policy-Report-Only` instead, so a policy can be audited before it blocks.

### Fixed
- **`CSP_HEADER` does something.** The variable shipped in every `.env.example` and was nagged
  about at production boot ("CSP_HEADER not configured"), yet nothing in the framework read it —
  setting it changed no response. `Application::handle()` now sends it verbatim as
  `Content-Security-Policy` on every response that does not already carry a policy, so a mounted
  SPA's document policy and any explicit controller header keep precedence. New
  `CSP_REPORT_ONLY=true` sends the value as `Content-Security-Policy-Report-Only` so operators can
  audit a policy in the browser console before enforcing it. No other header is touched (no
  nonces, no HSTS/CORP/COOP). The production recommendation now says what the empty value means
  and how to fill it. Pinned by `ContentSecurityPolicyEnvTest` and `ProductionValidationCspTest`.

## [1.82.3] - 2026-09-07 — Alnasl

### Fixed
- **`router.php` (the `php -S` quickstart) serves deep links under a mounted SPA.** For
  `/admin/setup` with `public/admin/index.html` present, PHP's built-in server resolves the
  DIRECTORY INDEX (`SCRIPT_NAME=/admin/index.html`, `PATH_INFO=/setup`); Symfony's Request then
  infers `/admin` as a base path and strips it, so the application router saw `/setup`, the
  render catch-all answered, and every admin deep link (or reload) 404'd locally — while
  nginx/Apache served them. The router script now presents the front controller the way a real
  web server does (`SCRIPT_NAME`/`PHP_SELF`/`SCRIPT_FILENAME` = `index.php`). Pinned by an
  end-to-end test that spawns the built-in server.

## [1.82.2] - 2026-09-07 — Alnasl

### Fixed
- **A mounted SPA's index.html gets a document CSP, not the static-asset one.**
  `SpaMountController` applied `SecurityHeaders::defaultStaticAssetHeaders()` — whose
  `style-src 'self'` forbids inline styles — to the HTML document too. A built front-end
  injects style elements at runtime (component libraries apply their theme that way), so the
  admin rendered with those styles stripped: a primary button with no background, on every
  served admin in every environment. index.html now carries
  `SecurityHeaders::defaultDocumentHeaders()` (`style-src 'self' 'unsafe-inline'`, `img-src`
  with `data:`/`blob:`, scripts still self-only); assets keep the strict set. `serveFrontend()`
  accepts a `csp` option to override the document policy per mount.

## [1.82.1] - 2026-09-07 — Alnasl

### Fixed
- **Boot-time re-pins reach the compiled container.** Providers that re-bind a service after
  the container is built (`$this->app->load([...])` in `boot()`) used to guard on
  `instanceof Glueful\Container\Container`, which the compiled container is not — so with
  1.82.0 making compilation succeed, such re-pins silently no-op'd in production and the
  service reverted to whatever was compiled. The compiled container now implements the new
  `Glueful\Container\RebindableContainer` (as does the runtime `Container`) with a `load()`
  whose definitions win over compiled ones; guard on that interface, never the concrete class.
- **Compiled autowiring matches the runtime autowirer for optional dependencies**: a typed
  constructor parameter whose service the container does not hold now falls back to the
  parameter's default, then to `null` — decided at runtime, so a `load()`ed id is picked up —
  instead of an unconditional `get()` that threw "Service … not found" only in production. A
  default the compiler cannot express as code (`= new Foo()`) is evaluated at runtime through
  reflection rather than aborting the whole compile.

## [1.82.0] - 2026-09-07 — Alnasl

### Added
- **The compiled container works for real applications.** `ContainerCompiler` now emits static
  factories (`'Class::method'` / `[Class::class, 'method']`) as direct calls, hands closure and
  instance factories in after construction (`RUNTIME_FACTORY_IDS` / `withRuntimeFactories()`)
  instead of refusing them, and does the same for live objects it cannot express as code such as
  the `ApplicationContext` (`RUNTIME_VALUE_IDS` / `withRuntimeValues()`); the container
  self-reference compiles to `$this`. `ContainerFactory` hydrates both on every production boot
  and for a precompiled container. Previously every production boot logged
  `[Container][WARNING] container compilation failed` and ran the runtime container — the
  framework's own 86 core factories were all "unsupported". The compiled artifact now lives in
  the APP's `storage/cache/container` (a per-user, per-version temp dir only as fallback), not
  the framework package dir or a host-shared `/tmp` file. `container:compile`'s precompiled
  output is read from the same app path.
- `InstallState::isInstalled()` — first run is complete once `APP_KEY`, `JWT_KEY` and
  `TOKEN_SALT` are all present in `.env`.

### Fixed
- **"FORCE_HTTPS not enabled" no longer fires on correctly configured production hosts**: the
  boot-time recommendation read the raw variable, but in production an unset `FORCE_HTTPS`
  already means enabled (`config/app.php`). Only an explicit opt-out is flagged now.

### Changed
- **A never-installed production checkout boots quietly and bootstraps itself.** Until the
  security keys exist, production skips the boot-time security validation (every warning would
  be about state the installer is about to create; `doctor` reports the missing keys) and
  extension discovery resolves live ONCE and writes the extension cache instead of failing
  with "Extension cache missing in production". Once installed, both behave as before: a
  missing cache is a deploy mistake and fails loudly. Apps that copy a production-mode
  `.env.example` (Thallo, and any api-skeleton app that sets `APP_ENV=production` before
  `php glueful install`) no longer see a wall of warnings and a 500 on their first command.

### Upgrade Notes
- **Production now actually runs the compiled container.** If a service misbehaves only in
  production after this update, `APP_DEBUG=true` (or `APP_ENV` other than production) restores
  the runtime container for comparison; please report the difference. The compiled artifact
  and services map now live in `<app>/storage/cache/container/` — delete that directory to
  force a fresh compile; the old `/tmp/glueful_compiled_container.php` is no longer read.
- **`container:compile` output is read from `<app>/storage/cache/container/CompiledContainer.php`**
  (the command's default output dir); a precompiled container built before 1.82.0 is still
  loaded but gets no runtime values — recompile it once.
- No change for installed hosts: security validation and the mandatory extension cache behave
  exactly as before once `APP_KEY`, `JWT_KEY` and `TOKEN_SALT` exist.

## [1.81.2] - 2026-09-07 — Alnair

### Fixed
- **The production command manifest is app-owned and validated**: `ConsoleProvider` cached the
  discovered command classes in the framework package's own `storage/cache` — which does not
  exist in a dist install — so every host fell through to ONE shared
  `/tmp/glueful_commands_manifest.php`, and loaded it verbatim. A manifest written by an older
  framework (or another site's user) on the same host then fed phantom command classes into
  every boot: container compilation failed on the unknown class, and resolving the tagged
  commands threw a 500 out of the console itself (`Cannot compile autowire definition for
  unknown class: Glueful\Console\Commands\Archive\ManageCommand` on a host that once ran a
  pre-1.41 framework). The manifest now lives in the APP's `storage/cache` (per-user,
  per-version temp file only as a fallback), every cached class is re-validated with
  `class_exists()` and a stale manifest is rediscovered and rewritten. `commands:cache` /
  `commands:clear` work on the app path and also retire the two legacy locations.

## [1.81.1] - 2026-09-07 — Alnair

### Fixed
- **Providers loaded from the extension cache get `register()` called**: `discover()` used to
  construct the cached providers and return, so `register()` ran only on live (uncached)
  discovery — i.e. never in production, where the cache is mandatory. Anything a provider
  registers there (console commands, runtime bindings) silently vanished on every production
  boot. The cache now decides only which providers load; `registerProviders()` runs on both
  paths, with the same per-provider failure handling.

## [1.81.0] - 2026-09-06 — Alnair

### Fixed
- **Boot no longer writes `/tmp/boot_profile.log` on every request**: the boot profiler's
  phase-breakdown dump is now opt-in via `BOOT_PROFILE_LOG` (`true` for a per-user file under
  the system temp directory, or an explicit path) and is best-effort — a dump that cannot be
  written is skipped, never surfaced. Previously every boot wrote a hard-coded shared path
  unconditionally, so on any host where a second OS user (a second site, or a CLI run as root
  followed by one as the site user) had created the file first, the denied write became a
  fatal `ErrorException` under the framework's error handler and no command — including
  first-run provisioning — could boot.
- **`SessionCleanupJob` logs what was actually removed**: the completion log read a
  `cleaned_count` key the task never returns, so every run reported zero sessions cleaned.
  It now totals the task's four per-category counts. Surfaced by PHPStan 2.2.13's precise
  array-shape inference, which also retired three redundant guards in
  `PasswordHasher::getInfo()`.

### Upgrade Notes
- **`/tmp/boot_profile.log` is no longer written.** Nothing depends on it inside the framework;
  if external tooling tailed that file, set `BOOT_PROFILE_LOG=/tmp/boot_profile.log` to keep
  it, or `BOOT_PROFILE_LOG=true` for a per-user file under the system temp directory. The
  structured boot summary still reaches the framework logger exactly as before.

## [1.80.2] - 2026-08-19 — Almach

### Fixed
- **An untouched migration source classifies Pending, never Divergent**: `AdoptionState` gains
  `Pending`, and `AdoptionService` reports it for any source with ZERO receipts whose effects
  are absent or unverifiable — the healthy state of every disabled extension's schema on a
  fresh install. Previously such sources classified Divergent ("structural verifier refused
  …"), which made `migrate:verify` exit non-zero on perfectly healthy installs and broke the
  documented `migrate:run && migrate:verify` upgrade chain for any host shipping disabled
  engines. Divergence now strictly means CONFLICT: a partially receipted source with absent
  or unverifiable effects. The lost-ledger adoption path is unchanged — zero receipts with
  effects PRESENT (verifier passes) stays Adoptable.

## [1.80.1] - 2026-08-18 — Almach

### Fixed
- **`extension_operations.operation` widened to 32 characters**: 1.80.0's protected migration
  lane records `protected_migrate` (17 chars) into a column created as `string(16)` — fine on
  SQLite (which ignores varchar lengths, so the framework suite never saw it) but a hard
  `22001` truncation error on PostgreSQL, making `migrateProtected()` unable to record its own
  operation. The create migration now sizes the column for every operation the executor
  writes. The file's checksum changes with it: a database provisioned on exactly 1.80.0 will
  report this migration Divergent — re-provision, or widen the column and update the recorded
  checksum by hand.

## [1.80.0] - 2026-08-18 — Almach

**Theme: schema custody closure** — provision, protected providers, and unconditional
manifest enforcement complete the schema-on-enable program's framework half. Breaking for
any host still leaning on 1.79's legacy seams (none are known to exist): the undeclared-package
migration append and the legacy-alias receipt machinery are both gone.

### Added
- **Provision is a complete locked pass**: with a context, the installer builds its migration
  manager through `MigrationManagerFactory`, so install applies the app path AND every
  manifest core descriptor in one custody sequence — global-source snapshot, all-source lock,
  fresh pending read inside the lock, run-report-driven outcome. A failed migration is a
  FAILED install step naming the basename and error (with manual-repair wording when the
  driver could not roll it back atomically), never a quiet success; later files stay pending.
  Context-less installs keep a bare manager whose only global source is `app` under the same
  custody.
- **`ExtensionSchemaExecutor::migrateProtected(string $package, string $actor)`**: the
  migration lane for providers whose activation is owned elsewhere (`ProtectedProviders`).
  Same custody as `enable()` — bootstrap asserted, pending core sources plus the package's
  descriptor sources locked and migrated in order, readiness verified, outcome recorded as a
  `protected_migrate` operation — but it refuses non-protected packages, never writes
  extension state, and never recompiles the provider cache: those belong to the owning
  lifecycle flow.
- **Manifest declaration is unconditional**: a provider owned by an installed Glueful package
  that declares no `extra.glueful.migrations` manifest can no longer register migration paths
  at all — `loadMigrationsFrom()` throws `UndeclaredSchemaException` instead of falling back
  to the 1.79 append. Every installed Glueful package must declare descriptors or
  `"migrations": "none"`. Ownerless app-local providers keep their append lane — that lane is
  permanent, this release included.

### Removed
- **The legacy-alias receipt machinery**: `legacyAliases` on migration descriptors, the alias
  index and collision validation in `DescriptorInventory`, `ReceiptNormalizer` /
  `NormalizationReport`, the `migrate:normalize-receipts` command, and `SchemaReadiness`'s
  alias-divergence branch. The machinery existed solely to migrate beta-era ledgers whose pack
  receipts were recorded under pre-manifest source names; with no supported installs carrying
  such ledgers, upgrades from those pre-release ledgers are no longer supported — re-provision,
  or rewrite the ledger `source` values by hand before upgrading.

## [1.79.1] - 2026-08-18 — Alkaid

**Theme: first follow-through on 1.79.0's per-migration transaction** — a tolerant schema
operation that predates it learns to stay out of its way. Low risk: schema-internal, no
API/env/config changes.

### Fixed
- **Tolerant index drops no longer poison the per-migration transaction**: `dropIndex` now emits
  `DROP INDEX IF EXISTS` on PostgreSQL and SQLite. `SchemaBuilder::dropIndex()` has always
  swallowed a failed drop, but under 1.79.0's per-migration transaction the errored statement
  aborted the transaction (PostgreSQL 25P02) and failed every later statement — surfaced by
  fresh-chain migrations that defensively drop-then-recreate an index.


### Changed
- Release notes no longer reference the host application by name (1.79.0 intro and the 1.68.0
  config-override entry now describe the consuming application generically).

### Removed
- The pre-release ledger upgrade path in `ensureVersionTable()` (retrofitting a `source`
  column onto sourceless dev-era version tables): every real install's ledger was created
  with the column, and there are no external framework consumers to carry the seam for.

## [1.79.0] - 2026-08-17 — Alkaid

The framework half of the schema-on-enable program (schema policy design spec 2026-08-17,
Section B): manifest migration descriptors become the sole schema inventory, and extension
enablement becomes a bootstrap-ordered, lock-serialized, migrate-first operation with a
truthful persisted record.

### Added
- **`platform` (-50) migration priority name** — control-plane tiers that land after identity
  but before app/default; used by glueful/tenancy's control-plane descriptor.
- **Manifest migration descriptors** (`extra.glueful.migrations`): every Glueful package
  declares descriptor rows (stable id, relative path, closed priority enum, mode
  `core|on_enable`, legacy source aliases, optional structural-verifier FQCN) or the explicit
  string `"none"`. `PackageManifest::migrationDescriptors()` projects them for ALL package
  types; `undeclaredGluefulPackages()` lists legacy holdouts; malformed declarations fail
  closed (`migrations: []` is rejected — an empty schema declares `"none"`).
- **`DescriptorInventory`**: the validated global inventory (framework built-in leaves
  included, their receipt sources preserved byte-for-byte). Duplicate sources, duplicate or
  ancestor/descendant canonical paths, contested aliases, unresolvable or empty paths, and
  duplicate basenames within a descriptor all fail closed. Ownership resolves by declared
  provider or file containment.
- **Checksum-driven readiness** (`SchemaReadiness`): ready/pending/divergent per descriptor
  from ledger receipts and exact SHA-256s; never `hasTable` probes; ledger-absent means
  pending with zero DDL.
- **Receipt normalization** (`migrate:normalize-receipts`): checksum-verified rewrite of
  legacy-alias receipts to descriptor identity, duplicate reconciliation, ambiguity refusal.
- **Bootstrap-safe migration locks**: pg advisory (`pg_try_advisory_lock`, bounded waits),
  MySQL named locks, flock for SQLite/local — sorted acquisition, partial-custody rollback,
  no TTL. `MigrationLockFactory` is the single driver selector.
- **Source-scoped execution**: `MigrationManager::pendingForSources()` / `migrateSources()`
  with per-file outcome reports.
- **The enable executor** (`ExtensionSchemaExecutor`) + core-owned `extension_operations`
  table: bootstrap check, dependency dry-resolve, source locks, migrate-first,
  readiness-verified, enabled state written LAST, cache recompiled, terminal states
  `succeeded | failed | manual_repair | enabled_cache_stale` persisted with the failing
  migration. CLI (`extensions:enable/disable`) and the HTTP controller drive this one
  executor; `ExtensionStateWriter` is executor-internal (architecture-tested).
- **Verifier-gated adoption** (`migrate:verify`, `--adopt <source>`): three states
  (ready/adoptable/divergent) where adoptable requires the manifest-declared structural
  verifier to PASS every missing basename; adopt re-verifies under the lock and writes all
  receipts atomically with each shipped file's exact checksum. Nothing is ever dropped.

### Changed
- **UPGRADE NOTE — run `php glueful migrate:run` once after upgrading, before any extension
  enable**: the operation ledger (`extension_operations`) is a new core migration and the
  executor refuses (`SchemaNotBootstrappedException`) until it exists.
- **Core leaves now provision unconditionally** (`auth`, `extensions`, `locks`, `metrics`,
  `notifications`, `queue`, `scheduler`, `uploads`): configuration governs runtime behavior,
  not schema presence. The old config-gated registration in `CoreProvider` is gone.
- **Production enable/disable is allowed**: the `APP_ENV=production` refusals are removed
  from `extensions:enable`/`extensions:disable`; authority, locking, and audit are the
  safety boundary.
- **`loadMigrationsFrom()` validates descriptor-covered paths** instead of appending: a
  declared package's provider call must match its manifest exactly (a `migrations: none`
  package registers nothing); only undeclared/app-local providers keep the legacy append.
- **Global migration runs are policy-scoped and serialized**: `migrate:run` and the
  Installer take the migration lock over a single source snapshot with a fresh in-lock
  pending read; global runs skip disabled `on_enable` descriptors, and explicit
  `migrate($file)`/`migrate([$files])` arguments are validated against the same scope
  (`MigrationScopeException`) before any DDL.

### Fixed
- **Per-migration transactions on transactional-DDL drivers** (PostgreSQL, SQLite): a
  migration's DDL and its ledger receipt now commit or roll back together, closing the
  partial-DDL-without-receipt gap; non-transactional drivers surface `manual_repair`.

### Compatibility
- Packages without manifest declarations boot unchanged, and legacy global `migrate:run`
  still executes their appended paths. The NEW schema-on-enable, readiness, normalization,
  and adoption operations fail closed on them (`extensions:enable` now refuses undeclared
  packages with the manifest remedy).

## [1.78.4] - 2026-08-17 — Alioth

**Theme: the lazy-ledger contract completes 1.78.3.** That patch deferred database work in
the three migrate *commands*; this one removes it from `MigrationManager` itself, so
migration discovery and registration — including every extension provider's
`loadMigrationsFrom()` at boot — perform zero database work. Low risk: migration-internal,
no API/env/config changes.

### Fixed
- **`MigrationManager` construction no longer touches the database.** 1.78.3 made the three
  migrate console commands resolve the manager lazily, but every extension provider still
  constructed it at boot via `loadMigrationsFrom()` — and the constructor connected and ran
  `ensureVersionTable()` DDL, so any console or web boot with a reachable database created
  the `migrations` table as whatever role `.env` named. The manager now resolves its
  connection on first database operation and follows a lazy-ledger contract: `migrate()` is
  the only operation that ensures/creates the ledger; status and pending reads treat a
  missing ledger as zero applied migrations; `rollback()` reports nothing-to-rollback when
  the ledger is absent. Migration discovery and registration now perform zero database work,
  and read-only operational commands work with read-only database credentials.

## [1.78.3] - 2026-08-16 — Alioth

**Theme: the console works before the database does.** A patch for first-run installs:
every `glueful` invocation previously required a reachable, writable database just to
REGISTER commands. Low risk: console-internal, no API/env/config changes.

### Fixed
- **Migrate commands no longer open a database connection at console registration** —
  `migrate:run`/`migrate:rollback`/`migrate:status` resolved `MigrationManager` in their
  constructors, and its constructor connects AND runs `ensureVersionTable()` DDL. Because
  the console constructs every command at boot, `glueful list` (and every other command)
  died with a connection error on any install whose `.env` database did not exist yet —
  precisely the state a first-run provisioning command exists to repair. Resolution now
  happens on first use, pinned by a refusing-container regression test. (Surfaced by a
  clean-machine first-run install audit.)
- **PostgreSQL `hasTable()` no longer lies about tables the current role cannot access** —
  the existence check counted `information_schema.tables`, which is privilege-filtered, so
  a table owned by another role read as absent and the caller's guarded CREATE collided
  with a misleading "Duplicate table" error. Existence now reads `pg_catalog.pg_tables`
  (schema scoping preserved); access problems surface on the actual operation with
  PostgreSQL's own honest error. (Same first-run audit discovery.)

## [1.78.2] - 2026-08-15 — Alioth

**Theme: the Rector experiment concludes** — its one-time value harvested (`#[\Override]`
drift protection, dead reflection calls removed), the tool retired. Internal-only: no API,
env, config, or behavioral changes for applications. Low risk.

### Changed
- **`#[\Override]` adopted on every parent-class method override in `src/`**, and the
  long-dead `ReflectionProperty/ReflectionMethod::setAccessible(true)` calls (no-ops
  since PHP 8.1) are removed — the one-time harvest from Rector's advisory surface.
  Analyser enforcement of the attribute was evaluated and declined: PHPStan's
  `checkMissingOverrideMethodAttribute` follows full PHP semantics and would require
  the attribute on ~1,760 interface-implementation sites as well — churn out of
  proportion to value.

### Removed
- **Rector retired from dev tooling** (`rector/rector` dev dependency, `rector.php`,
  and the `composer rector`/`rector:fix` scripts). The experiment ran its course: the
  dry-run surface was ~660 findings across 451 files, none of them bugs — 40% declined
  on principle (constructor-promotion churn on a stable published framework; typed
  constants as a subclass-BC hazard), most of the rest cosmetic on an already-modern
  PHP 8.3 codebase whose correctness is enforced by PHPStan level 8 (no baseline) and
  the test suite. Rector's genuine sweet spot — PHP-version and PHPUnit major
  migrations — is episodic: reinstall it ad hoc when that day comes.

## [1.78.1] - 2026-08-14 — Alioth

**Theme: API documentation generates with the route cache in place** — a leftover
`storage/cache/routes_dev.php` made `generate:openapi` abort on a duplicate route name, and the
only workaround was deleting the (gitignored) cache by hand before every run. Low risk: a pure
bugfix confined to generation; runtime routing and dispatch are untouched.

### Fixed
- **`OpenApiGenerator::obtainRouter()` no longer re-registers the route files onto an
  already-loaded router.** When the `Router` had been hydrated from the compiled route cache,
  generation reset the `RouteManifest` guard and re-ran every route file against that same
  router instance. Boot (`Framework::initializeHttpLayer()`) has already loaded the manifest
  over the hydrated table, so the second pass re-registered every `->name()` and
  `Router::registerNamedRoute()` — which rejects duplicates — threw
  `Route name '…' already exists`, aborting `generate:openapi` until the cache
  file was removed. The reset bought no freshness it did not already have: `Router::add()`
  overwrites (static) or replaces (dynamic) the cache-hydrated entry for the same
  method + path, so every live route is a fresh `Route` object carrying the `name` / `where` /
  `rateLimit` / `requireScope` / `fields` metadata reflection needs by the time generation
  runs. Generation now relies on the manifest's idempotent load, which still performs a full
  load when it runs without a boot that loaded routes. Reflecting the container's router
  rather than rebuilding one also keeps extension routes in the spec — those are registered
  directly on that router by `Extensions\ServiceProvider`, and the manifest does not know
  about them. The emitted document is byte-identical with and without a populated cache.

## [1.78.0] - 2026-08-12 — Alioth

**Theme: credentials in URL paths stop reaching the logs.** Redaction has always been
keyed on parameter *names*, which covers query strings and body fields but not a secret
carried in the path itself. Applications that issue signed payment links, magic links or
one-time download URLs can now register those route templates and have the credential
segment masked in every framework log sink.

### Added
- **Configurable sensitive path redaction** — `SensitiveParamRedactor::configureSensitivePaths()`
  and `sanitizePath()` mask credential-bearing URL path segments. Applications register
  route templates under the new `logging.sensitive_paths` config key (or the
  `LOG_SENSITIVE_PATHS` comma-separated env var), and `Framework::boot()` wires them into
  the redactor after provider/extension config is merged:

  ```php
  // config/logging.php
  'sensitive_paths' => ['/checkout/pay/{token}', '/d/{signature}/file'],
  ```

  A `{name}` segment is replaced with `[REDACTED]`; a bare `*` segment matches any single
  segment and is kept; segments beyond the pattern are preserved. Matching is anchored at
  the start of the path and **mirrors `Router::match()`'s own normalization** — literal
  segments compare case-insensitively after percent-decoding, repeated slashes collapse,
  and `%2F` is treated as a segment boundary — so the spellings that reach a live route
  (`//checkout/pay/x`, `/checkout%2Fpay/x`) are redacted too, while a `%2F` *inside* a
  credential cannot split the secret across segments and half-redact it.

  Templates are written **without** the deployment's base URL. `Request::getBaseUrl()` is
  passed alongside every `getRequestUri()` value and stripped before matching, so one
  template covers both base-URL-mounted and root-mounted deployments.

### Security
- **The request logger and the exception handler no longer emit raw path credentials** —
  `Application::handle()` logged `'uri' => $request->getPathInfo()` verbatim at info level
  (dev/staging, or any profile with `APP_DEBUG` on), and `Handler::report()` logged the
  request URI at error level in *every* profile, because `SensitiveParamRedactor::sanitizeUrl()`
  redacted the query string but reassembled the path untouched. Both now route through
  `sanitizePath()`.
- **Every remaining request-path log sink was swept** — the request/response logging
  middleware's separate raw `path` field, `CSRFMiddleware` (error level, and the
  `SecurityException` details it raises), `AuthMiddleware`, `SecurityHeadersMiddleware`,
  `AdminPermissionMiddleware`, `VersionManager`, `FieldSelectionMiddleware`,
  `TracingMiddleware`'s span attributes and `MetricsMiddleware`'s `endpoint` — which is
  *persisted* to the metrics store, not just logged. Auth access logs and the activity
  subscriber inherit the fix through `sanitizeUrl()`. Rate-limit bucket keys are
  deliberately left raw: they are not a log sink, and redacting them would collapse every
  credentialed path onto one bucket.
- **`sanitizeUrl()` no longer mis-parses a schemeless `//…` request URI** — `parse_url()`
  read its first segment as a *host*, carrying the rest of the path past redaction
  untouched.

  Redaction happens at log-emission time only and never mutates the request, so routing,
  signature verification and handlers still see the original path.

  **Host obligation:** only the application knows which of its routes are credential-bearing,
  so nothing is redacted until it registers its patterns — with `logging.sensitive_paths`
  empty (the framework default) every path is logged exactly as before, byte-identical.
  Redaction also covers framework log sinks only: reverse-proxy, web-server and CDN access
  logs record the raw request line and remain the operator's responsibility. And redaction
  applies to path- and query-shaped *values*: an exception whose **message** interpolates
  the request URI is still logged verbatim (see `docs/SECURITY_NOTES.md`) — put the URI in
  the exception context, which is redacted, not in the message.

## [1.77.0] - 2026-08-09 — Alhena

**Theme: deterministic OpenAPI artifacts.** Generated specifications are now byte-stable
regardless of route registration order, so committed `openapi.json` artifacts produce
clean, reviewable diffs instead of order-churn.

### Fixed
- **Canonical OpenAPI path ordering** — `DocGenerator::getSwaggerJson()` canonicalizes
  `paths` after tag filtering and before schema pruning: path keys sort lexicographically,
  and each path item orders its operations `get, put, post, delete, options, head, patch,
  trace` followed by non-operation keys (e.g. `parameters`) lexicographically. Two
  generations over the same route set — in any registration order — now emit byte-identical
  JSON under both OpenAPI 3.0 and 3.1. Operation bodies, operationIds, tag lists, and
  schema pruning are unaffected.

## [1.76.0] - 2026-08-08 — Algol

**Theme: the database layer keeps its promises** — the complete native database-layer
roadmap in one release. Failures are typed (SQLSTATE + vendor codes, `\PDOException`-rooted
for full BC), retries are honest (one shared, configurable budget for deadlocks and
connection losses; commit-ambiguous losses are never replayed), SQLite alterations are
fail-closed (six silently-no-op paths now really execute via audited atomic rebuilds, or
throw before mutation), and connections recover (replay of provably-uncommitted
transactions, explicit idempotent reads, lazy reconnection). Moderate risk: new env keys,
three interface additions for external implementors (called out in Upgrade Notes), and
migrations that silently did nothing on SQLite now take effect or fail loudly — the point.

### Added
- **Typed database exceptions** (`Glueful\Database\Exceptions`) — database failures are
  now classified at the execution boundary into a typed hierarchy rooted at
  `DatabaseException extends \PDOException` (so every existing `catch (\PDOException)`
  keeps working): `UniqueConstraintViolationException`,
  `ForeignKeyConstraintViolationException`, `NotNullConstraintViolationException` (all
  under a `ConstraintViolationException` parent), `DeadlockException`,
  `SerializationFailureException`, `LockContentionException`, and
  `ConnectionLostException`, each carrying `sqlState()` / `driverCode()` / `driver()`
  accessors with the original message, code, `errorInfo`, and exception chained as
  `previous`. A stateless `ExceptionClassifier` maps SQLSTATE plus vendor codes with
  driver-specific codes taking precedence (MySQL reports deadlocks under SQLSTATE
  40001, so vendor-first is correctness, not style); no message matching. Retryability
  is declared on the types: `RetryableTransactionFailureInterface` (deadlock,
  serialization failure, lock contention) extends `TransientFailureInterface`
  (additionally connection loss). Under default SQLite configuration all constraint
  kinds are indistinguishable and classify as the generic parent; SQLite extended
  result codes are honored when an application enables them.
- **SQLite table rebuilds** (`Glueful\Database\Schema\Sqlite`) — the schema builder now
  performs SQLite's documented create-copy-swap procedure for alterations SQLite cannot
  express natively: modify column, drop column, add/drop foreign key, drop inline
  unique constraint, and combinations of those in one `alterTable()` call (exactly one
  rebuild per call). The rebuild is audited before any DDL runs (a preservation audit
  fails closed on anything it cannot reconstruct: generated columns, COLLATE, composite
  foreign keys, expression uniques, indexes/triggers/views referencing changed columns,
  `journal_mode=OFF`, an open transaction with `foreign_keys` ON), atomic (own
  transaction or savepoint; global `PRAGMA foreign_key_check` before mutation and
  before commit; `foreign_keys`/`legacy_alter_table` state captured, restored, and
  verified), and verified (the rebuilt table is re-introspected and canonically
  compared against the planned target — including preserved indexes, triggers, table
  options, rowids, and the `sqlite_sequence` high-water mark). Combined
  rebuild+rename requires SQLite ≥ 3.26.0. New
  `UnsupportedSchemaOperationException` carries table, operation, feature, and reason.
- **Reconnect resilience** (`Glueful\Database\Resilience`) — the database layer now
  recovers from connection loss at the two provably-safe boundaries. Outermost
  `Connection::transaction()` calls replay the callback after a connection loss the
  framework can prove uncommitted (begin- or callback-phase; the server rolls back on
  disconnect) — the same replay contract deadlock retries always had, under ONE shared
  budget: deadlocks, serialization failures, lock contention, and eligible connection
  losses all draw from the same configurable allowance
  (`DB_RETRY_MAX_ATTEMPTS`/`DB_RETRY_BACKOFF_MS`, default 3 total attempts with
  500 ms linear backoff; distinct from the pool's `DB_POOL_RETRY_*` acquisition
  settings). New `Connection::idempotentRead(callable)` re-runs a caller-declared
  idempotent read after reconnecting, and `Connection::reconnect()` re-establishes a
  connection outside transactions. A connection loss detected while COMMIT is in
  flight is NEVER replayed — the server may have committed before the acknowledgement
  was lost — and surfaces as the new non-retryable `CommitOutcomeUnknownException`
  with the connection invalidated for lazy reconnection.

### Changed
- **`TransactionManager` recognizes retryable failures by type, not by code list** —
  the mixed driver-code/SQLSTATE list is gone; the retry loop checks
  `RetryableTransactionFailureInterface`, `begin()` participates in the retry window,
  and after exhaustion the final typed failure is rethrown instead of a generic
  `Exception` (the `setMaxRetries(0)` zero-attempt edge keeps the historical generic
  exception). Retry count, backoff, and callback semantics are unchanged. `begin()`/
  `commit()`/`rollback()` classify their own PDO failures for direct callers. The
  constructor gains an optional trailing `?string $driver` (derived from the PDO when
  omitted).
- **`TransactionManager` retry mechanics**: retries are driven by an injectable
  `RetryBudget` + `SleeperInterface` (tests no longer really sleep); the historical
  sleep AFTER the final failed attempt is removed (~1.5 s saved at defaults);
  `transaction()` now catches `\Throwable`, so an `Error` thrown by a callback rolls
  the transaction back before propagating; rollback failures during exception handling
  follow explicit precedence (a connection loss during rollback of a retryable failure
  now surfaces the loss instead of retrying on a dead handle; a loss during rollback
  of a non-retryable failure preserves the primary and flags the connection for
  invalidation). `TransactionManagerInterface::transaction()` gained an optional
  trailing `?RetryBudget` parameter — external implementors must add it (BC note);
  `setMaxRetries()` keeps its exact historical semantics including the zero-execution
  edge.
- **Unique-constraint violations render as HTTP 409** with a fixed conflict message
  (in debug mode too — the driver message leaks column/value detail), are excluded
  from error reporting, and all typed database exceptions route to the `database` log
  channel.

### Fixed
- **PostgreSQL deadlocks (`40P01`) were never retried** — the old code list only
  matched serialization failure (`40001`); deadlock-victim transactions now retry.
  SQLite `SQLITE_BUSY`/`SQLITE_LOCKED` also become retryable.
- **`AlterTableBuilder::comment()` silently did nothing on every driver** — the last
  instance of the silent-no-op bug class: the change key was passed to generators that
  ignored it. Table-comment alteration now fails closed with
  `UnsupportedSchemaOperationException` before any operation is queued.
- **A failed savepoint rollback no longer leaks the outer transaction** — when rolling
  back a nested savepoint failed with a non-connection-loss error, the manager reset
  its bookkeeping to level 0, so the outer frame's rollback early-returned and the PDO
  transaction stayed open on the shared handle. The outer level is now preserved so the
  outermost rollback really executes.
- **Six SQLite alteration paths silently did nothing.** `modifyColumn`/`dropColumn`/
  `addForeignKey`/`dropForeignKey` generated SQL *comments* that executed as successful
  no-ops, and `alterTable()` discarded `rename_columns` and foreign-key changes
  entirely — migrations "passed" on SQLite while leaving the schema untouched. All six
  paths now take real effect (rebuild or native SQL) or throw before mutation.
- **`TableBuilder` compiled modified columns as additions** and dropped
  rename/drop-foreign-key changes from the change-set on every driver; MySQL and
  PostgreSQL generators now receive complete change-sets from the fluent alter path.
  The public builder now exposes table rename; `dropPrimary()` and alteration-time
  table comments, which remain outside this slice, throw explicitly instead of being
  silently discarded. Native multi-statement SQLite alteration calls execute as one
  transaction/savepoint.

### Upgrade Notes
- Migrations that previously "succeeded" on SQLite by silently doing nothing will now
  either take real effect or fail with `UnsupportedSchemaOperationException`. Audit
  SQLite-targeting migrations that modify/drop columns or foreign keys: their intent
  will now actually apply.
- Fluent `dropPrimary()` and table-comment alterations now fail closed until their
  cross-driver implementations are completed; they no longer report false success — as do
  `engine()`, `charset()`, and `collation()` table options and `->primary()` on an
  added/modified column inside an `alterTable()` callback, all of which were previously
  silently discarded on every driver. A migration calling e.g. `->engine('InnoDB')` in an
  alter callback now fails explicitly instead of passing while doing nothing.
- `MigrationManager`'s docblock claimed migrations run inside a transaction; they never
  did, and the docblock now says so (behavior unchanged).
- **For implementors of the schema interfaces:** `SchemaBuilderInterface` gained
  `executeSqliteRebuild()` and `executeSqliteNativeAlteration()`, and
  `TableBuilderInterface` gained `rename()` — external decorators or test doubles
  implementing these interfaces must add the new methods. In-repo implementations and
  PHPUnit mocks are unaffected.
- **`ColumnDefinition::$collation` on a modified column now fails closed on SQLite** (the
  generator cannot emit COLLATE); previously the flag was silently discarded. Portable
  migrations that set collation for MySQL must gate it by driver.
- **Tables with bare SQL-keyword column names** (`key`, `order`, `match`, `values`, …) cannot
  be rebuilt — the preservation audit fails closed on unscannable definitions. Quote such
  identifiers at creation time, or rename them first.
- **A rebuild cannot run while the caller holds an unconsumed read cursor** on the same
  connection (SQLite returns "database table is locked" for the swap's `DROP TABLE`). Consume
  or `closeCursor()` result sets before altering tables.
- Replay is available through `Connection::transaction()` and
  `Connection::idempotentRead()` only. `QueryBuilder::transaction()` delegates to its
  captured manager and cannot reconnect. Replay callbacks must build query chains
  INSIDE the callback from the supplied connection — prebuilt builders retain the
  stale PDO.
- Commit-phase connection loss previously surfaced as `ConnectionLostException`; it
  is now `CommitOutcomeUnknownException` (still a `PDOException` subclass). Code that
  retried on the old type was risking duplicate commits — audit any such handler.
- `Connection::transaction()` now derives its retry allowance from the `retry` config
  block; `TransactionManager::setMaxRetries()` no longer influences that path (it still
  governs direct manager use). Code tuning retries for `Connection::transaction()` /
  `db($context)->transaction()` should set `DB_RETRY_MAX_ATTEMPTS` instead.

## [1.75.0] - 2026-08-07 — Algieba

**Theme: the whole framework type-checks at PHPStan level 8 with zero suppressed errors** —
a 31-area campaign took the gate from level 6 (914 errors of debt) to level 8 with no baseline
file, on the PHPStan 2.x engine, with Rector adopted alongside as advisory dev tooling. The
sweep surfaced and fixed real latent bugs: a reachable `orHas()` fatal, auth request attributes
that were always `null`, an unreachable soft-delete branch, and more below. Moderate risk: the
diff surface is wide but behavior-preserving by construction — every area landed behind the
full test suite, and the handful of genuine behavior changes are called out in the Upgrade
Notes.

### Added
- **`QueryBuilder::orWhereRaw()` / `WhereClause::orWhereRaw()`** — raw WHERE condition joined
  with `OR`. Fixes a reachable fatal: the ORM's relation-count machinery dispatched to
  `orWhereRaw` for the `'or'` boolean, so `orHas()` / `orDoesntHave()` / `orWhereHas()` /
  `orWhereDoesntHave()` crashed with "Call to undefined method" (surfaced by the PHPStan 2
  upgrade; regression-pinned in `OrWhereRawTest`).

- **Rector adopted for dev tooling** (`rector/rector ^2.6`, dev-only). Conservative wave-0
  `rector.php`: PHP sets derived from `composer.json` (`^8.3`) plus PHPUnit upgrade sets —
  no dead-code or type-declaration sets yet (the level-8 campaign applies those per
  component), and `ReadOnlyClassRector` / `ReadOnlyPropertyRector` are skipped permanently
  as framework-BC hazards (extensions subclass framework classes). New scripts:
  `composer rector` (dry-run) / `composer rector:fix` (apply); Rector runs locally on
  demand, not in CI. Current advisory surface: 440 files.

### Changed
- **`src/Container` is level-8 clean — first lane of the level-8 campaign.** The seven
  remaining errors were real hardening: `class_exists` guards before reflection in the
  autowirer (clear `ContainerException` instead of a bare `ReflectionException`), the
  container compiler, and console-command discovery; the framework logger's level name is
  now validated against Monolog's known levels (invalid config falls back to `info`
  instead of throwing mid-boot). `composer run phpstan:di` is now enforced in CI
  ("Level-8 lanes" step) so the lane cannot regress.
- **Seven leaf areas are level-8 clean** — `Bootstrap`, `Development`, `Lock`, `Scheduler`,
  `Storage`, `Testing`, `Uploader` — ratcheted behind the accumulating
  `composer run phpstan:lanes` script in the same CI step. Notable substance: `FileUploader::calculateChecksum()` throws
  `UploadException` on an unreadable file instead of returning `false` typed as `string`;
  `PathGuard::normalize()` fails closed if PCRE ever errors; `Glueful\Testing\TestCase::app()`
  reports "Application not booted" instead of a null-method fatal; `LockManager` treats a
  `null` auto-release flag as the documented default (`true`) rather than crashing in
  Symfony Lock; `JobScheduler`'s jobs collection is honestly typed as a list (its
  `array<string, …>` docblocks were wrong, which had also mistyped five
  `SchedulerCommand` helpers).
- **Six more areas are level-8 clean** — `Extensions`, `Logging`, `Performance`, `Repository`,
  `Tasks`, `Validation` (55 errors) — appended to `composer run phpstan:lanes`; 14 of 31 areas
  are now clean and CI-enforced (760 remaining). The substance: mysqli
  `prepare()`/`get_result()` failures throw named `RuntimeException`s instead of fataling on
  `false`; every `strtotime()`-based retention cutoff (log pruner, session cleanup, orphaned
  blobs) guards the `false` case; `glob()` failures no longer crash cache-maintenance/backup
  tasks; the extension cache validates its `filemtime()`; `ExtensionCatalog` coerces cached
  Packagist data at the boundary instead of trusting it; log-level names are allowlisted
  before Monolog's `fromName()` (typos fall back to `debug` instead of throwing
  `ValueError`); `RepositoryFactory::get()` verifies cached instances with `instanceof`;
  `RequestData` hydration rejects nonexistent DTO classes by name; and
  `ProviderOrderer::order()`'s signature is now honest about accepting unverified provider
  FQCNs (its documented contract — instantiation layers own existence).
- **Five more areas are level-8 clean** — `Events`, `Helpers`, `Permissions`, `Services`,
  plus the src-root files `Application.php` and `Framework.php` (82 errors) — 19 of 31 areas
  now clean and CI-enforced (678 remaining). The substance: `Framework`'s boot phases route
  through `requireContext()`/`requireContainer()` guards with clear "not booted" failures
  instead of null-method fatals; `EventDispatcher`'s tracer property is non-nullable (the
  constructor always normalized to `NullEventTracer` — the declared type was the lie);
  `HealthService`'s cache/connection properties match their constructor guarantees;
  `PermissionManager` captures the active provider locally so its combine-mode closure can't
  race a provider swap, and its debug log is honestly a list; `PolicyRegistry::register()`
  validates the policy class implements `PolicyInterface` at registration; subscriber
  fallback listeners and string listeners are `is_callable`-verified with named exceptions;
  webhook/response payload-size math guards `json_encode`/`getContent()` `false`; and
  `Utils::getCache()` throws a clear "cache not available" instead of returning null typed
  as `CacheStore`.
- **Three more areas are level-8 clean** — `Cache`, `Queue`, `Support` (84 errors) — 22 of 31
  areas now clean and CI-enforced (594 remaining). The substance: a genuine retry-policy bug
  in `FailedJobProvider` — global exception classes (`Error`, `TypeError`, …) were mangled by
  `substr($class, strrpos($class, '\\') + 1)` when no namespace separator exists, so they
  never matched the non-retryable list and failed jobs retried when they shouldn't;
  `SignedUrl` verification returns `false` instead of a `TypeError` 500 when an attacker
  sends `signature[]=…` as an array; queue driver instantiation (registry, discovery,
  plugins) verifies `QueueDriverInterface` before calling driver methods on arbitrary
  classes; `toJson()` across queue contracts uses `JSON_THROW_ON_ERROR` instead of returning
  `false` typed as `string`; cache node/file drivers guard
  `fopen`/`file_get_contents`/`filesize`/`glob` falses; and the distributed cache
  constructor matches its non-null guarantee.
- **`Api` and `Security` are level-8 clean** (79 errors) — 24 of 31 areas now clean and
  CI-enforced (515 remaining). The optional search SDKs (`elasticsearch/elasticsearch`,
  `meilisearch/meilisearch-php`) joined require-dev so the search adapters type-check
  against real SDK classes for the first time — which immediately surfaced real contract
  gaps: the Elasticsearch adapter now narrows the SDK's sync/async response union before
  calling `asArray()`/`asBool()`, Meilisearch attribute updates filter to the
  `list<non-empty-string>` shape the SDK demands, and both adapters throw a named
  "client not initialized — install <package>" error instead of a null-method fatal when
  used without their SDK. Elsewhere: webhook SSRF checks pin every `filter_var()` to
  `!== false`; webhook event-name derivation and attribute lookups guard `class_exists`
  before reflection; `VulnerabilityScanner` folds its pervasive
  `glob`/`file_get_contents`/`filemtime` false-handling into three helpers;
  `ProductionSecurityValidator` makes ini-truthiness explicit via `iniEnabled()`; and
  `SecurityManager`/`RandomStringGenerator` match their constructor/range guarantees.
  Dev-dependency `squizlabs/php_codesniffer` bumped to 3.13.6 (CVE-2026-67434, command
  injection — dev-only tooling).
- **`Auth` and `Controllers` are level-8 clean** (81 errors) — 26 of 31 areas now clean and
  CI-enforced (434 remaining). The substance in the auth stack: `CidrMatcher` fails closed
  (no match) if `unpack()` ever fails; JWT header/payload encoding uses
  `JSON_THROW_ON_ERROR` instead of signing the string `"false"`; the JWT provider's
  query-param token fallback no longer calls `config()` before its own null-context check;
  token pairs are runtime-validated (`access_token`/`refresh_token` present and strings)
  at the refresh and session-store boundaries instead of trusted; the session cookie's
  `same_site` config value is validated with a named error; `SessionStore` skips caching
  a session that cannot be JSON-encoded rather than caching the string `"false"`; rollback
  operations throw a named error on malformed entries; and `AuthSessionUser`'s
  permissions/roles types now tell the truth (shape varies by RBAC provider). In
  controllers: config-file path containment fails closed when `realpath()` fails on either
  side; disk-usage/metrics endpoints survive `disk_*`/`glob`/`filemtime`/`sys_getloadavg`
  falses instead of fataling; and the resize-parameter contract documents its actual
  null-valued shape.
- **`Http` and `Notifications` are level-8 clean** (89 errors) — 28 of 31 areas now clean and
  CI-enforced (345 remaining). The substance: webhook signature generation
  (`WebhookDeliveryService`) throws on an unencodable payload instead of HMAC-ing the string
  `"false"`; the PSR-15 bridge validates provider-supplied PSR-17 factories with a named
  error and stops calling bridge methods on nullable statics inside its closure; resource
  collections (`AnonymousResourceCollection`, `CollectsResources`, `ModelResource`) validate
  their `collects` classes extend `JsonResource` at construction; `SecureErrorResponse`
  keeps the prior message when a sanitization pass fails (partially sanitized beats
  unsanitized); `NotificationMetricsService`'s cache is typed as the `CacheStore` it always
  was (28 errors from one `object` property); notification delivery metrics skip
  cleanly on a null notification uuid instead of a `TypeError`; and `ExternalApiService`
  can no longer throw null after a zero-attempt retry loop.
- **`Routing` is level-8 clean** (46 errors) — 29 of 31 areas now clean and CI-enforced
  (299 remaining). The substance: the router's closure reflection-cache key is prefixed —
  PHP was silently casting the bare numeric-string `spl_object_id` key to an int array key,
  so the cache's declared string-key type was never true; CSRF token caching uses
  `JSON_THROW_ON_ERROR` instead of caching the string `"false"` as a token record, and its
  context/fingerprint hashes guard encode failures; the request/response logger never falls
  back to the raw body when re-encoding a sanitized payload fails (the raw body may hold
  exactly what was being redacted); lockdown maintenance/blocked-IP state files read through
  a guarded JSON helper; attribute route loading and gate-attribute checks guard
  `class_exists` before reflection; `Route::where()` rejects a null constraint by name; and
  the auth middleware's query-param token gate null-checks its context before `config()`.
- **`Database` is level-8 clean and the CI gate is now PHPStan level 8 framework-wide** —
  the level-8 campaign is complete: all 31 areas clean, `phpstan.neon` raised from level 6
  to `level: 8` over `src/` + `config/`, and the per-lane ratchet scripts retired (the main
  `composer analyse` gate now guards everything they guarded; `types:validate` lanes all
  pass). The Database substance: the ORM relation machinery is truthfully typed — the base
  `Relation` and all six relation classes carry `Model` (not `object`) parents/related
  instances, relation definitions take `class-string<Model>`, and eager-load dictionaries
  read pivot/through keys via `getRelation()`/`getAttribute()` instead of undeclared
  dynamic properties; ~57 `preg_match` conditions pinned with the right operator; every SQL
  normalization/signature chain (query logger, hasher, monitors, optimizer, pagination)
  guards `preg_replace` nulls — fail-closed where the string feeds redaction or hashing;
  `WhereClauseInterface` is honest about accepting callables (closures previously violated
  its declared signature); `Model::toJson()`/`Collection::toJson()` throw named errors
  instead of returning `false` typed as `string`; pooled connections and batch inserts fail
  with named errors instead of null-method/`TypeError` crashes. One trap documented for
  posterity: `is_callable([$class, $method])` is always true on `Model` due to
  `__callStatic`, so trait boot-hook dispatch must use `method_exists` — the full test
  suite caught the one regression this campaign briefly introduced there.
- **PHPStan baseline eliminated** — all 111 frozen PHPStan-2 upgrade entries in
  `phpstan-baseline.neon` are fixed and the file is deleted; the framework-wide level-8
  gate now runs with zero suppressed errors. Substance beyond annotations: `array_filter`
  calls gained explicit callbacks (strict-rules `arrayFilter.strict`) across config files,
  CORS parsing, console commands, and session/permission plumbing; count-guarded token
  parsing in `EncryptionService` dropped its dead `?? ''` fallbacks; loose `==`/`!=`
  driver-metadata comparisons in the schema generators pinned with explicit casts; and
  `trait.unused` became a permanent documented ignore (the framework ships traits as
  public API for applications and extensions — zero in-repo users does not mean dead
  code). New `QueryBuilder::hasJoins()` supports the soft-delete fix below.
- **`Console` is level-8 clean** (85 errors) — 30 of 31 areas now clean and CI-enforced;
  only `Database` (214) remains. `BaseCommand` gains a protected `jsonForDisplay()` helper —
  JSON-encode for console output with an `'[unencodable]'` fallback — replacing ~30 raw
  `json_encode()` display calls that could pass `false` into `line()`/`text()`/`writeln()`.
  Elsewhere: scaffold/event generators pin their class-name `preg_match` validation;
  `db:profile` throws named errors on unreadable query files and guards empty benchmark
  samples; `system:production` guards env template/file reads; `serve`'s watcher and server
  process are held in non-null locals; container compile/validate guard `glob`/`filesize`;
  and load-average displays guard `sys_getloadavg()` returning `false`.
- **Static analysis upgraded to PHPStan 2.x** (`phpstan/phpstan ^2.0` with `phpstan-phpunit`,
  `phpstan-strict-rules`, and `phpstan-deprecation-rules` on their 2.x majors). The level-6 CI
  gate stays green: the 2.x engine's new findings are frozen in `phpstan-baseline.neon`
  (111 entries, identifier-tagged) to be burned down deliberately — the baseline must never
  grow. Removed the `checkGenericClassInNonGenericObjectType` config option (dropped in
  PHPStan 2). `composer run types:validate` gains the previously missing `phpstan:di` script
  (`src/Container` at level 8). Level-8 debt catalog re-surveyed under the 2.x engine:
  839 errors (`docs/LEVEL8_TYPING_DEBT.md`).

### Fixed
- **Request `email`/`username` attributes were always `null` after authentication** —
  `AuthToRequestAttributesMiddleware` read `UserIdentity`'s private properties with
  `?? null` (silently yielding `null` from outside the class) instead of calling the
  `email()`/`username()` accessors. Surfaced by the baseline burn-down.
- **Soft-delete restore/delete on joined queries never qualified the `deleted_at` column** —
  `SoftDeletingScope::getDeletedAtColumn()` read a nonexistent `$joins` property on the
  query builder, so the joined-query branch was unreachable since day one. It now asks the
  new `QueryBuilder::hasJoins()`.
- **`QueryCacheService`'s empty-`keyPrefix` fallback never fired** — the intended default
  prefix was guarded by a check that could not trigger; an explicit `!== ''` comparison
  activates it.
- **`RedisCacheDriver::zadd()` no longer errors on an empty score-value map** — it previously
  spread zero arguments into `Redis::zAdd()` (an `ArgumentCountError`); adding zero members
  now trivially succeeds.
- Small correctness cleanups surfaced by the sharper PHPStan 2 engine: integer array indices
  in median/`formatBytes` calculations (`intdiv`/`(int) floor` instead of float keys), a
  malformed `@SuppressWarnings` docblock in `CSRFMiddleware` that broke PHPDoc parsing, and a
  dead `is_bool` branch on `delete()`'s `int`-typed return in `BaseRepository`.

### Upgrade Notes
- **For applications: `composer update glueful/framework` is enough.** No new env vars, no new
  config keys, no migrations, no default changes.
- **Contract-visible changes to audit if you extend framework internals:**
  - `WhereClauseInterface` gained `orWhereRaw()` — a custom implementation of that interface
    (rare) must add the method.
  - `Model::toJson()` / `Collection::toJson()` now throw a named error on an unencodable
    payload instead of returning `false` typed as `string`; likewise
    `FileUploader::calculateChecksum()` throws `UploadException` on an unreadable file.
  - The ORM relation machinery is typed against `Model` instead of `object` — an extension
    subclassing `Relation` with non-Model parents would now fail analysis (it never worked at
    runtime).
- **Behavior restored by bug fixes** (previously broken, now working as documented): the
  post-auth request attributes `email`/`username` are populated instead of always `null`;
  soft-delete restore/delete on joined queries qualifies the `deleted_at` column; installs
  with an empty `keyPrefix` get `QueryCacheService`'s intended default prefix — their query
  cache re-keys once after upgrade (a one-time round of cache misses, not an error).
- **For contributors and CI forks:** the analysis gate is now `level: 8` over `src/` +
  `config/` with no baseline file — new findings are fixed at the source, not suppressed.
  PHPStan runs on the 2.x engine; `composer rector` exists as an advisory dry-run.

## [1.74.1] - 2026-07-30 — Algenib

**Theme: session enumeration no longer recurses into itself** — a mutual delegation between the
session store and its cache manager exhausted memory on any container-resolved call that listed,
counted, or bulk-managed a user's sessions. Low risk: a pure bugfix on a path the common
login / logout / refresh flows never touch.

### Fixed
- **`SessionCacheManager::findUserSessions()` no longer delegates to `SessionStore::listByUser()`.**
  The two called each other with no base case on the container-resolved path — `listByUser()`
  deferred to the cache manager, and the manager's `findUserSessions()` deferred back to the store —
  an unbounded mutual recursion that exhausted memory. It now enumerates from the cache user-index
  only, its sole authority. Any code that lists, counts, terminates-all, or refreshes permissions
  across a user's sessions (`SessionStore::listByUser`, `SessionCacheManager::getUserSessions` /
  `getUserSessionCount` / `terminateAllUserSessions` / `refreshPermissionsForAllUserSessions`) was
  affected on the container-resolved path; single-session login / logout / refresh (by token) were
  not, which is why it stayed latent. `revokeAllForUser()` was already a direct database operation
  and is unchanged. Making database enumeration authoritative — mapping rows to the token-bearing
  payload shape those callers depend on — is a deliberate later redesign, not part of this fix.

## [1.74.0] - 2026-07-30 — Algenib

**Theme: username validation matches the column, not a product rule** — one widened bound so an
application can use a normalized email as a username. Low risk: strictly more permissive, no
schema change, nothing previously valid becomes invalid.

### Changed
- **Username validation widened from 3–30 to 3–255 characters** (`UsernameDTO`, `UserDTO`, both via
  a new `MAX_LENGTH` constant). 255 is the `users.username` column width, so the framework now
  enforces only storage-safe invariants — required, trimmed, at least 3 characters, within the
  column, unique. A 30-character ceiling is a product rule, and the framework cannot know what a
  host's usernames are for: an application that uses a normalized email as the username needs the
  full width, since plenty of valid addresses exceed 30 characters. Applications wanting something
  narrower (slug-safe charsets, reserved names, shorter limits) impose it at their own input
  boundary. Deliberately not unbounded — accepting more than the column holds would only move the
  rejection to the database.

### Upgrade Notes
- Strictly more permissive: every username that validated before still validates. No migration is
  required; the column has always been `varchar(255)`.
- If your application relies on the framework rejecting usernames longer than 30 characters, add
  that rule at your own input boundary — it is no longer enforced centrally.

## [1.73.0] - 2026-07-29 — Algedi

**Theme: browsers get a first-class transport** — an opt-in HttpOnly cookie session alongside
the unchanged bearer path, one login orchestration both transports pass through, and a CSRF
binding fix that authenticated sessions depended on. Moderate risk: the transport is off by
default and bearer behavior is byte-identical, but the CSRF fix invalidates tokens held by
authenticated callers at upgrade time — read the upgrade notes.

### Added
- **Opt-in browser session transport.** The `session_cookie` middleware adapts an HttpOnly access
  cookie into the `Authorization` header the existing `auth` middleware already reads, and marks
  `auth_transport` on the request so cookie-authenticated writes can carry CSRF obligations that
  bearer requests do not. `SessionCookieIssuer` owns cookie attributes — HttpOnly, Secure,
  `SameSite=Lax`, host-configurable names, refresh cookie path-scoped to `/auth/session` — and
  accepts only a completed session, so cookies cannot be issued for a login still awaiting
  second-factor verification. New endpoints `POST /auth/session/refresh` and
  `POST /auth/session/logout` rotate and revoke without ever putting tokens in a response body;
  logout clears both cookies even when server-side revocation fails, and reports that failure
  rather than returning a green 200 over a half-completed logout. Mixed credentials are never
  silently resolved: a bearer and a cookie resolving to the same identity defer to the bearer,
  a mismatch is rejected. Off by default — while disabled the session routes are not registered
  at all. See `docs/BROWSER_SESSIONS.md`.
- **Transport-neutral login orchestration.** Password login runs through `LoginOrchestrator`,
  which returns a closed `LoginOutcome` (an authenticated session or a pending two-factor
  challenge, never both), so every transport passes the same two-factor gate and no second login
  path can reach session issuance around it. Token and API-key credential exchange is unchanged
  and deliberately stays outside the orchestrator: those providers return an identity payload
  with no tokens. JSON login responses are byte-identical.

### Fixed
- **CSRF tokens now bind to the session, not to a request fingerprint.** `getSessionId()` looked
  only for `user['session_id']`, a key no provider emits — JWT authentication returns `sid` and
  `session_uuid` — so every authenticated request fell through to fingerprinting on IP and
  User-Agent. Two visitors behind one NAT using the same browser therefore shared a CSRF
  identity, and a token issued to one validated a write from the other. Tokens now key on the
  session uuid, and `generateTokenForSession()` lets login response shaping bind the token to the
  session it just issued (login runs before any identity is attached to the request).
  Unauthenticated forms still fall back to fingerprinting.

### Upgrade Notes
- CSRF tokens issued to **authenticated** callers before this release were fingerprint-bound and
  stop validating after it. There is no compatibility window and no automatic recovery: an
  affected client receives a `403` and must fetch a new CSRF token or reload the page. Old
  fingerprint-keyed cache entries expire on their own. Unauthenticated forms are unaffected.
- The browser session transport is opt-in and off by default; no action is required to keep
  bearer-only behavior.

## [1.72.1] - 2026-07-26 — Alderamin

**Theme: activation writes recompile from what was just written** — one targeted fix to the
extension cache recompile; no new config, no behavioral change for anything outside the
enable/disable surfaces. Low-risk patch — upgrade and run.

### Fixed
- **Stale extension-cache recompile after an activation write** — no-arg
  `ExtensionManager::writeCacheNow()` now clears the context config cache before resolving, so
  it recompiles from the just-written `config/extensions.php` instead of the enabled list
  cached earlier in the same process. Every activation surface runs a read→write→recompile
  sequence (`extensions:enable`/`disable`, the admin toggle): reading the enabled list primes
  the config cache, `ExtensionStateWriter` mutates the file, and the recompile previously
  resolved through the stale cache — persisting the PRE-write activation state (a just-enabled
  provider missing from the compiled cache, a just-disabled one still present). Config
  defaults and overrides survive the clear; explicit-list calls are unchanged.

## [1.72.0] - 2026-07-26 — Alderamin

**Theme: providers get one order, one owner, and one gatekeeper** — three additive extension
seams: a declarative cross-phase provider load order, type-agnostic provider→package
attribution, and a protected-provider guard on the generic activation surfaces. One new config
key (`extensions.protected`, default `[]`). Hosts adopting none of the new contracts see
byte-identical behavior — upgrade and run.

### Added
- **Declarative cross-phase provider ordering** — new `DeclaresLoadOrder` contract (static
  `loadAfter()`/`loadPriority()`, readable from class strings without construction) and a pure
  deterministic `ProviderOrderer` applied inside `ProviderClassResolver`, so container
  compilation, live discovery, cache generation (implicit AND explicit `writeCacheNow()`
  lists), and cached production boot all start from ONE ordered class list. Cycles (including
  self-dependencies) throw `ProviderOrderCycleException` naming every blocked provider —
  resolution fails loudly, never a silent fallback. The legacy instance-level `OrderedProvider`
  keeps its exact semantics for boot-only third-party ordering, but can no longer move
  declarative participants relative to each other — including through its logged cycle
  fallback, which now re-applies the declarative contract. Hosts using neither contract see
  byte-identical behavior.
- **Type-agnostic provider→package attribution** — `PackageManifest::providerOwnership()` maps
  `extra.glueful.provider` to its owning composer package across ALL installed packages
  regardless of type (FQCN-normalized; duplicate ownership is a fatal configuration error), and
  permission `managed_by` attribution now uses it — a library-typed, app-integrated provider
  package keeps its package attribution instead of degrading to `app`.
- **Protected-provider activation guard** — a host config map (`extensions.protected`:
  provider → `{reason, managed_by}`) that generic activation surfaces consult BEFORE any
  same-state short-circuit or writability check: `extensions:enable`, `extensions:disable`, and
  the extensions admin toggle all refuse listed providers with the recorded reason (CLI failure
  / HTTP 409). Protects providers owned by domain lifecycle flows (e.g. glueful/tenancy's
  enablement state machine) and bundled-required sets; `ExtensionStateWriter` stays policy-free
  so owning flows keep using it directly.

## [1.71.3] - 2026-07-25 — Alcor

**Theme: discovered console commands join the booted world** — a one-line-in-spirit console fix
with a wide blast radius: extension-discovered commands no longer run inside a parallel,
never-booted container. Pure fix: no new env vars, no migrations, no default changes, no API
changes.

### Fixed
- **Console: discovered commands ran in a parallel, never-booted world** —
  `Application::registerDeferredExtensionCommands()` instantiated non-container-registered
  commands bare (`new $class()`), sending `BaseCommand` down its no-args path: a fresh
  `ApplicationContext` plus a fresh container in which extension `boot()` never ran, so
  discovered commands silently operated without capabilities, boot-registered contributors,
  or listeners. Bare instantiation now passes the console's own container and
  `ApplicationContext` when the class is a `BaseCommand`, matching container-resolved commands.

## [1.71.2] - 2026-07-22 — Alcor

**Theme: connection reuse scoped to framework-managed connections** — a follow-up fix to 1.71.1's
non-pooled PDO reuse. Reuse now applies only to connections constructed WITH an `ApplicationContext`
(the DI container path that leaked); an ad-hoc `new Connection([...])` without a context always opens
a fresh backend. Pure fix: no new env vars, no migrations, no default changes, no API changes.

### Fixed
- **Ad-hoc `new Connection([...])` (no context) no longer shares a backend with the framework's
  managed connection — fixes config-identical session pairs deadlocking.** 1.71.1 keyed non-pooled PDO
  reuse by connection identity (DSN + user + schema) for every construction. But a caller hand-building
  a Connection is usually asking for an INDEPENDENT session — e.g. a test or job that holds a
  lock/transaction open on one session while another session (or a child process) contends with it.
  When such a pair's config happened to resolve identically to the managed connection (typical in CI,
  where DB settings come from real environment variables so every construction path sees the same
  values), 1.71.1 silently collapsed them into one PG session — turning session-level semantics
  (advisory locks, open transactions) into self-interactions. Concretely: a race-style test held a lock
  on its "second connection" (secretly the same session), spawned a child process that blocked waiting
  on that lock, and then blocked reading the child's pipe — a permanent, CI-only deadlock. Reuse is now
  gated on the constructor's `$context` parameter: framework-managed constructions (the container's
  `database` factory passes the context) still share one identity-keyed backend — the 1.71.1 leak fix
  is fully preserved — while context-less constructions always get their own PDO, restoring 1.71.0
  semantics for hand-built connections. SQLite behavior unchanged (never reused).

## [1.71.1] - 2026-07-22 — Alcor

**Theme: non-pooled connection reuse & OPcache-off warmup** — two runtime bugfixes surfaced by a
connection-heavy test suite. Without pooling, `Connection` opened (and leaked) a fresh database
backend per instance, exhausting the server's connection ceiling under many short-lived containers;
and route-cache warmup threw on every boot when OPcache was loaded but disabled. Both are pure fixes:
no new env vars, no migrations, no default changes, no API changes.

### Fixed
- **Non-pooled `Connection` no longer leaks a backend per instance — fixes "too many clients" under
  many short-lived containers.** With connection pooling disabled, `new Connection(...)` opened a fresh
  PDO in its constructor and never reused it, so each additional container (e.g. a test harness that
  boots the framework repeatedly, or any process that constructs several `Connection`s) opened another
  server connection that was only released on GC — which cyclic container graphs and cached contexts
  prevent. Enough of them exhausted the server's `max_connections` (`SQLSTATE[08006]/FATAL: sorry, too
  many clients already`) and slowed runs to a crawl. Server engines now reuse a process-global PDO keyed
  by the **full connection identity** (DSN + user + schema), so equivalent connections share one backend
  while a connection opened for a *different* schema/host/db/user still gets its own — preserving
  intentional isolation (e.g. a caller that opens a private-schema connection). **SQLite is excluded**
  (a `:memory:` database is private to its connection; file databases are cheap), so its pooling-off
  behavior is byte-unchanged. Pooled mode is untouched.
- **Route-cache warmup no longer throws when OPcache is loaded but disabled.** `RouteCache::save()`
  guarded `opcache_compile_file()` with `function_exists()` alone; when the extension is present but off
  (e.g. `opcache.enable_cli=0`, the default in CI) the call throws "Zend OPcache has not been properly
  started, can't compile file". The throw was caught upstream but spammed logs and aborted HTTP-layer
  warmup on every boot. Warmup now runs only when OPcache reports itself enabled for the current SAPI.

## [1.71.0] - 2026-07-20 — Alcor

**Theme: outbound-webhook security & reliability seams** — three additive, application-agnostic
building blocks extracted while hardening the commerce marketplace's seller webhooks: a strict
event-dispatch path that surfaces listener failures instead of swallowing them, a shared SSRF-safe
outbound-target resolver with a dedicated strict webhook profile, and an API-key rotation that
returns the successor's identity and can only ever shorten a predecessor's lifetime. No new env
vars, no migrations, no default changes. One behavioral note for API-key rotation (see Upgrade Notes).

### Added
- **`EventService::dispatchOrFail()` — strict, at-least-once event dispatch.** Alongside the existing
  fault-isolating `dispatch()` (which logs and continues past a throwing listener), `dispatchOrFail()`
  stops at the first failing listener, logs, and rethrows the original exception so the caller's
  transaction can roll back. `dispatch()` is byte-unchanged — a pure insertion guarded by regression
  tests; the strict path is opt-in per call site, for events whose delivery is a correctness invariant
  (e.g. a financial webhook that must not be silently lost). The PSR `EventDispatcherInterface` alias
  resolves to the concrete `EventDispatcher`, so the strict path is reachable through the container.
- **`SafeOutboundTargetResolver` + `ResolvedOutboundTarget` (`src/Http/Security/`) — one place that
  turns a URL into a validated, IP-pinned outbound target.** Two profiles: `resolveSafeFetch()`
  preserves the exact behavior of the existing `Client::safeRequest*()` SSRF checks (byte-for-byte —
  existing callers are unaffected), and `resolveWebhook()` applies a stricter third-party-delivery
  profile: HTTPS only; rejects embedded credentials, fragments, non-default ports, IP-literal hosts,
  and malformed/ambiguous IDNA; resolves every A/AAAA record and refuses if any resolves into a
  blocked range (loopback, private, link-local, CGNAT `100.64/10`, and reserved/embedded-v4 IPv6).
- **`Client::safeWebhookRequestAsync()` — SSRF-safe outbound POST with no TOCTOU window.** Resolves the
  target exactly once via `resolveWebhook()` and pins the checked IP into the request's resolve map, so
  the address that was validated is the address that gets connected; redirects are never followed.

### Changed
- **`ApiKeyService::rotate()` now returns the successor key's `new_uuid`** — an additive field on the
  returned array, so existing consumers that ignore it are unaffected — and **clamps the predecessor's
  expiry to `min(existing, now + grace)`** so rotation can only ever shorten a superseded key's life,
  never extend it (an unparsable/absent existing expiry falls back to `now + grace`). The successor's
  own expiry is captured before the clamp and is unaffected.

### Upgrade Notes
- **API-key rotation no longer extends a predecessor's expiry.** Before 1.71.0, rotating a key with a
  grace window could push a superseded key's `expires_at` later than its original value; it now takes
  the earlier of the two. If you relied on rotation to lengthen an old key's lifetime, issue a fresh
  key instead. Otherwise no action is required — the new `new_uuid` field on `rotate()`'s result is
  purely additive.
- No new env vars, no migrations, no default changes. The event and HTTP additions are opt-in seams;
  `dispatch()` and the existing `safeRequest*()` SSRF behavior are byte-identical to 1.70.x.

## [1.70.0] - 2026-07-16 — Albireo

**Theme: blob-policy composition + two long-standing database fixes** — a registry seam that
lets multiple extensions contribute blob access policies simultaneously, plus `whereIn()` on
write operations and plain create-table indexes on SQLite/PostgreSQL now actually working.
Additive API; no new env vars, no migrations, no default changes. One operational note for
pre-existing dev databases (see Upgrade Notes).

### Added
- **`BlobAccessPolicyRegistry` + `CompositeBlobAccessPolicy`** — a composition seam over the
  existing `BlobAccessPolicy` extension point. Applications and extensions register named
  contributors into the shared `BlobAccessPolicyRegistry` (a normal DI service bound by
  `StorageProvider`; no static accessor, no process-global fallback); `UploadController` now
  always receives a `CompositeBlobAccessPolicy` wrapping today's primary policy (bound
  `BlobAccessPolicy`, or the `Null` fallback) AND-composed with every current registry
  contributor (veto semantics — any denial denies, short-circuiting in primary-then-insertion
  order). The composite holds the registry object itself, not a snapshot, so a contributor
  registered during a later extension's `boot()` is enforced immediately, even though the
  controller was already constructed. With zero contributors, behavior is byte-identical to
  the previous unwrapped primary-or-Null policy.

### Fixed
- **`whereIn()`/`whereNotIn()` now work on `update()`/`delete()`.** The write path's condition
  reparser only recognized single-placeholder raw conditions, so `whereIn`'s multi-placeholder
  `col IN (?, ?, …)` was rejected with "Complex WHERE conditions … not yet supported" — even
  though the UPDATE/DELETE builders already emit `IN`/`NOT IN` for array-valued conditions.
  The reparser now recovers the column, operator, and bound values (binding offsets preserved
  when composed with other predicates). `whereIn(col, [])` on a write still throws, as before
  (the always-false raw condition has no simple-map representation).
- **`createTable()` no longer silently discards plain (non-unique) indexes on SQLite and
  PostgreSQL.** Inline `->index(...)` definitions in a create-table callback were only ever
  emitted by the MySQL generator (as inline `KEY` clauses); the SQLite/PostgreSQL generators
  inlined UNIQUE constraints only, so plain indexes vanished without error. `TableBuilder::create()`
  now emits every plain index as a follow-up `CREATE INDEX` statement uniformly across drivers
  (the same artifact kind the `alterTable()` path produces — real and droppable), and the MySQL
  generator no longer inlines plain indexes (unique/fulltext stay inline) so nothing is created
  twice. Existing SQLite/PostgreSQL databases migrated before this fix are missing those indexes;
  re-running the relevant `CREATE INDEX` statements (or re-migrating dev databases) restores them.
  Performance-only: query results were never affected.

### Upgrade Notes
- **SQLite/PostgreSQL databases migrated before 1.70.0 are missing every plain index declared
  inline in a `createTable()` callback** (they were silently discarded — see Fixed). Fresh
  migrations are correct automatically. For existing databases, re-run the relevant
  `CREATE INDEX` statements or re-migrate dev databases. Performance-only; no data or query
  results were ever affected.
- No other action required: the registry seam is additive (zero contributors is byte-identical
  to the previous unwrapped policy), and the `whereIn()` write fix turns a previously throwing
  call into the behavior its builders already advertised.

## [1.69.0] - 2026-07-14 — Albali

**Theme: boot-time config override seam** — one additive `ApplicationContext` method that lets
applications and extensions override configuration during boot, with a hard freeze once boot
completes. No new env vars, no migrations, no default changes; existing apps are unaffected.

### Added
- **Process-local config overrides.** `ApplicationContext::overrideConfig(string $key, mixed $value)`
  applies a config override that wins over file/env/default config (precedence: extension defaults <
  file/env < override). Overrides accept dot-path keys, deep-merge into nested config, and survive
  `clearConfigCache()` (which only empties the loaded/cached layers). The window is **boot-only**:
  `Framework::boot()` calls `ApplicationContext::markBooted()` once all boot phases (including
  extension/provider boot) complete, after which `overrideConfig()` throws — mid-request config
  mutation would create split-brain services that read config at different times. Built for (and
  consumed by) host applications that persist a base domain + default hosts and apply them over
  config at boot; the seam itself is application-agnostic.

## [1.68.0] - 2026-07-10 — Ain

**Theme: blob route extensibility** — two generic, unbound-by-default seams over the blob
endpoints plus a reusable `auth:optional` mode, and a fix that makes signed URLs actually
usable under globally-private uploads. No new env vars, no migrations; the VIEW route's auth
posture changes (see Fixed — the controller remains the authoritative gate, so response
shapes are unchanged).

### Added
- **Generic blob route and public-origin seams.** Applications may contribute per-action blob
  middleware through `BlobRouteMiddlewareProvider` (consulted at route registration, inserted
  after authentication and before rate limiting; `BlobRouteAction`: upload/view/info/delete/
  sign) and choose the origin used for signed/public blob URLs through `BlobPublicUrlProvider`
  (signatures cover path + query only, so overriding the base host never invalidates a grant);
  both are unbound pass-throughs by default — the framework binds neither and route behavior
  is unchanged when unbound.
- **Optional route authentication.** `auth:optional` authenticates credentials when supplied,
  passes requests with no credentials, and still rejects malformed or invalid credentials.

### Fixed
- **Signed blob URLs now work with globally private uploads without breaking authenticated direct
  reads.** Blob VIEW uses optional authentication and controller-level signature/access checks
  (previously, route-level `auth` under `uploads.access=private` rejected anonymous requests
  carrying a valid signed grant before the controller could validate the signature);
  all private access aliases (`private`, `true`, `'true'`, `1`) now share the same retrieval rule.

## [1.67.0] - 2026-07-10 — Adhil

**Theme: extension seams** — four opt-in extension points (independent DB sessions, around-execution
wrappers, write-side row hooks, and blob lifecycle/authorization hooks) that are exact pass-throughs
until an application binds them. No new env vars, no migrations, no default changes.

### Added
- **Blob lifecycle + authorization seams on the upload pipeline.** Two optional contracts let an
  application observe and gate the framework's blob endpoints without replacing the controller:
  - `Glueful\Uploader\Contracts\BlobCreatedHook::onBlobCreated(string $blobUuid, ?string $uploaderUserUuid)`
    runs after a blob row is persisted; **throwing rejects the upload** and the controller compensates —
    it deletes the stored object (checked, not assumed) and hard-deletes the blob row via the new
    `BlobRepository::forceDelete()`, falling back to a verified `status='deleted'` quarantine so a failed
    hook can never leave a servable, unattributed blob.
  - `Glueful\Uploader\Contracts\BlobAccessPolicy::authorizeAccess(array $blob, BlobAccessContext $ctx)`
    runs after the framework's own visibility/auth/signature checks on `show`/`info`/`delete`/`signedUrl`,
    receiving a `BlobAccessContext {action: BlobAction, authenticatedUserUuid, signatureValid}` (the
    signature is computed once per request and reused). Returning `false` yields a 404.
  Both resolve softly from the container (`NullBlobCreatedHook`/`NullBlobAccessPolicy` pass-through
  defaults — the framework binds nothing), so existing applications are byte-for-byte unaffected.
- **Deferred thumbnail generation.** `FileUploader::generateThumbnailFor()` generates an upload's
  thumbnail *after* the fact; the upload controller now defers thumbnail creation until the
  `BlobCreatedHook` has accepted the blob, so a rejected upload never leaves an orphaned public
  thumbnail. Thumbnail failures after acceptance are logged and degrade to `thumb_url: null` — a
  committed upload never 500s on a thumbnail error.
- **Independent database sessions.** `Connection::newPdo()` opens a non-pooled PDO using the
  connection's resolved configuration for advisory locks and other session-scoped infrastructure.
- **Around-execution database wrappers.** `QueryExecutor::addExecutionWrapper()` composes generic
  `ExecutionWrapperInterface` implementations around the actual prepare/execute operation, allowing
  extensions to hold locks or other resources for the full statement boundary. The registry is
  process-level and resettable through `clearExecutionWrappers()`.
- **Process-level write hooks on `Connection` — the write-side counterpart to the existing `table()`
  read hooks.** `Connection::addInsertHook(\Closure $hook)` registers a
  `fn(string $table, array $data): array` that runs, in registration order, over the row of every
  `QueryBuilder` `insert()`, `insertBatch()`, and `upsert()`, so an extension can transparently stamp or
  transform columns (a tenant key, `created_by`, an encrypted field, …) in one place instead of in every
  repository. `clearInsertHooks()` resets the process-global registry (mirrors `clearTableHooks()`) and
  `applyInsertHooks()` is the seam the query builder calls. Batch inserts are hardened around hook
  output: a hook that produces a non-uniform column set across the batch, or a list-shaped
  (non-associative) row, raises `\UnexpectedValueException` before SQL generation, and each row's key
  order is normalized to the first row's so a reordered-but-equal column set cannot misalign positional
  binding. When no hook is registered the seam is a pass-through — no behavior change for existing code.

## [1.66.3] - 2026-07-06 — Adhara

### Fixed
- **Route caching crashed dynamic routes whose `where()` constraint contained parentheses
  (e.g. a non-capturing `(?:…)` group).** When the compiled route table was reconstructed from
  cache, each dynamic route's path was reverse-engineered from its compiled regex by
  `Router::patternToPath()`, whose group-matching regex mistook the constraint's inner `(?:…)`
  group for the parameter's own capture group. The reconstructed route then compiled to a pattern
  with more capture groups than parameter names, so the first matching request raised
  `ValueError: array_combine(): Argument #1 ($keys) and argument #2 ($values) must have the same
  number of elements` in `Route::match()`. This surfaced in 1.66.2, which re-enabled route caching
  for apps that mount an SPA (caching had been silently disabled by the closure handlers 1.66.2
  removed). Reconstruction now rebuilds each route from its **authoritative original path and
  `where` constraints** — newly serialized into the compiled cache — and recompiles the pattern
  identically to registration, instead of reverse-engineering it from the regex. The compiled
  cache format version is bumped so any pre-existing route cache regenerates automatically on
  upgrade.

## [1.66.2] - 2026-07-06 — Adhara

### Fixed
- **Serving an SPA via `serveFrontend()` silently disabled route caching for the whole
  application.** `ServiceProvider::serveFrontend()` registered its mount root and `/{rest}`
  catch-all as **closures**, and `RouteCache` refuses to cache a route table containing any
  closure — so every app that mounts an admin/SPA bundle ran with route caching off and logged
  `[RouteCache] Skipping cache: N route(s) use closure handlers … Convert to [Controller::class,
  "method"] syntax.` on each boot. The seam now registers controller handlers
  (`[SpaMountController::class, 'root'|'asset']`) backed by a new `FrontendMountRegistry` that
  resolves the owning mount from the request path by longest-prefix match (so multiple mounts —
  `/admin`, `/portal`, … — are supported by one mount-agnostic controller). Asset/index serving is
  byte-for-byte identical: mime typing, static-asset security headers, the immutable-vs-revalidate
  cache split, ETag/`304`, path-traversal + dotfile + `.php` denial, and the SPA deep-link fallback.
  New public classes `Glueful\Routing\FrontendMountRegistry` and `Glueful\Routing\SpaMountController`
  (registered as shared services in `CoreProvider`); the `serveFrontend()` signature and behavior are
  unchanged. Apps mounting an SPA regain route caching automatically — no code or config change and
  no new env vars.

## [1.66.1] - 2026-07-06 — Adhara

### Changed
- **The extension installer is now synchronous — no background job, no polling.** The 1.66.0
  installer spawned `composer require` as a detached background process and exposed a job-polling
  endpoint, but forking a long-lived PHP CLI from a web SAPI (Apache mod_php, php-cgi, nginx+FPM)
  proved unreliable: `PHP_BINARY` there is not a CLI interpreter, so the detached job silently never
  started (stuck in `queued`). `POST /extensions/install` now runs `composer require` **inline** and
  returns the outcome in a single response (`status: installed | failed`, with composer output on
  failure); the extension installs **disabled** and is activated with the normal enable toggle
  (WordPress-style install → activate). composer is invoked as `<cli-php> <composer> require …` with
  an explicit child environment (including `COMPOSER_HOME`), so it no longer depends on the web
  process's `PATH`, on `putenv()`, or on a writable `HOME`. **Removed:** the
  `GET /extensions/install/{jobId}` poll endpoint, the `queued|running|…` job states, and the
  internal `DetachedRunner`, `InstallJobStore`, `extensions:install-run` and
  `extensions:enable-installed` machinery.

### Fixed
- **Installing any extension with release history failed with "Not an installable Glueful
  extension".** `ExtensionCatalog::hydrateVersion()` re-verified the `glueful-extension` type by
  iterating **every** Packagist release and dropping the package the moment one wasn't typed — but
  older tags predate the type (Packagist omits the field when it defaults to `library`), so any
  extension with a version history (e.g. `glueful/entrada`, whose latest is typed but whose older
  tags are not) was excluded from the catalog and the install allowlist rejected it with a `422`.
  Type re-verification now judges the **latest release only**, matching Packagist's
  `type=glueful-extension` search.

### Upgrade Notes
- **The install API changed shape.** `POST /extensions/install` now returns the final result
  directly (`{ status: 'installed' | 'failed', … }`) instead of a job id, and the
  `GET /extensions/install/{jobId}` poll endpoint has been removed — clients await the single
  request. (The 1.66.0 detached installer never functioned under a web SAPI, so this affects no
  working integration.)
- **Env** (all optional): `EXTENSIONS_INSTALL_PHP_BINARY` — absolute path to a CLI php used to run
  composer; leave blank to auto-detect (set it when the web SAPI's php is not a usable CLI
  interpreter, e.g. `/usr/bin/php` behind nginx+FPM). `COMPOSER_BINARY` — absolute composer path if
  it is not on the web `PATH`. `EXTENSIONS_INSTALL_AUTO_ENABLE` has been removed (there is no
  auto-enable step).
- After upgrading, run `php glueful cache:clear` so the corrected installable-extension catalog is
  rebuilt (the 1.66.0 catalog cache can hide affected packages until its TTL lapses).

## [1.66.0] - 2026-07-05 — Adhara

### Added
- **Extensions: install a Glueful extension from the admin UI, no SSH required.** A new
  install pipeline lets an operator run `composer require` for a catalog extension from the
  browser instead of the server terminal. `ExtensionInstaller::start()` validates the package
  (catalog-membership allowlist + `glueful/` vendor prefix, no shell), then spawns a **detached**
  `composer require` via `extensions:install-run` (`proc_open` with array argv + `setsid`, so it
  survives an FPM recycle); on success it auto-enables the extension in a **fresh PHP subprocess**
  (`extensions:enable-installed`) to sidestep the running worker's stale autoloader, then writes
  the extension cache. Progress is polled through a `CacheStore`-backed `InstallJobStore`
  (status enum `queued|running|succeeded|failed|installed_not_enabled`, 64 KB output cap). New
  building blocks: `src/Extensions/Install/` (`ExtensionInstaller`, `InstallJobStore`,
  `HostCapability`, and `InstallDisabled`/`PackageNotAllowed`/`HostNotWritable` exceptions),
  `src/Support/Process/` (`DetachedRunner`, `ComposerBinaryResolver`, `ProcessRunner` +
  `SymfonyProcessRunner`), `ExtensionCatalog` (two-stage Packagist fetch filtered to
  `type=glueful-extension`), and a batteries-included `ExtensionsController` at
  `/api/v1/extensions` (index / catalog / install / install-status / enable / disable),
  registered in `CoreProvider`.
- **Security guardrails on the install path.** Guarded by the `system.config` permission tier and
  the `EXTENSIONS_INSTALL_ENABLED` kill-switch (off in production by default); a host-writability
  preflight returns `409` on a read-only deploy; the package must be a member of the resolved
  Packagist catalog (not a substring match). Every install is audited via the injected logger.

### Fixed
- **Uploads: SVG (and any type the app's allowlist permits) no longer 400s on the content check.**
  `FileUploader::validateFileContent()` re-checked the detected mime against the hard-coded
  `DEFAULT_ALLOWED_MIME_TYPES` constant, overruling the configured `uploads.allowed_types` that
  `validateMimeType()` had already honored — so `image/svg+xml` passed the claimed-mime gate under
  `image/*` and then failed content validation ("Invalid file type"). The content check now uses the
  same configured allowlist (wildcards included; unconfigured installs still fall back to the
  default constant), and the extension→mime map learned `svg` → `image/svg+xml`. Safety posture
  unchanged: SVG stays out of `isSafeInlineMime` (served as attachment, never inline) and the
  hazard scan still rejects `<script>`-bearing payloads — both regression-tested.

### Upgrade Notes
- **New env vars for the extension installer** (all optional; safe defaults):
  - `EXTENSIONS_INSTALL_ENABLED` — master kill-switch. **Defaults to on outside production and off
    in production** (`APP_ENV=production`). Leave unset unless you want to override that default.
  - `EXTENSIONS_INSTALL_AUTO_ENABLE` (default `true`) — auto-enable an extension right after a
    successful install.
  - `EXTENSIONS_INSTALL_TIMEOUT` (default `600`) — seconds before a `composer require` run is
    considered timed out.
- No migrations, no config file is required to change — the new `install` block in
  `config/extensions.php` ships with working defaults. To expose the installer in production you
  must explicitly set `EXTENSIONS_INSTALL_ENABLED=true` and ensure the deploy's vendor/ tree is
  writable by the web user.

## [1.65.3] - 2026-07-03 — Acrux

### Fixed
- **Security: `RandomStringGenerator::generate()` could read past its random-byte buffer.** The
  rejection-sampling inner loop (`while ($idx >= $charsetLength)`) consumes bytes but had no refill
  guard — only the outer loop refills — so rejections clustering at the buffer end walked past it
  ("Uninitialized string offset N"). Inherently flaky (~1% per 16-char generate with a 79-char
  charset), it surfaced as intermittent CI failures in consumers generating passwords
  (`csv_user_import_failed`). Quieter correctness angle: outside strict error handling, `ord('')`
  returns 0 — silently biasing generated secrets toward the charset's first character. The inner
  loop now refills before reading; a regression test hammers the worst-case charset (65 chars,
  ~49% rejection) with warnings escalated.
- **Extensions: static assets served via `serveFrontend()` no longer get content-sniffed MIME
  types.** `frontendAssetServer()` asked Symfony's `MimeTypes::guessMimeType()` first, which
  content-sniffs via finfo — and CSS/JS carry no magic bytes, so finfo answers `text/plain`. Since
  the same response sends `X-Content-Type-Options: nosniff`, browsers are REQUIRED to refuse the
  stylesheet/module script outright (broken theme CSS on any `serveFrontend` mount, including
  admin SPA bundles). The extension map now wins for known extensions (`css` → `text/css`);
  sniffing remains the fallback for extensionless files.

## [1.65.2] - 2026-07-02 — Acrux

### Fixed
- **FieldSelection: array-valued `fields`/`expand` query params no longer 500.** `FieldSelector::fromRequest()`
  and `fromRequestAdvanced()` read `fields`/`expand` via `Request::query->get()`, which — since Symfony
  HttpFoundation's `InputBag` non-scalar guard — throws a `BadRequestException` when the parameter is sent
  as an array (e.g. `?fields[]=a&fields[]=b`). On a public endpoint that builds its selector from the
  request (a delivery/read API), that surfaced as an unhandled **500**. Field selection is inherently a
  scalar syntax, so both factories now read via `query->all()` and treat any non-string value as absent —
  landing on the existing "no field selection" fast path instead of throwing. Scalar `fields`/`expand`
  parse exactly as before.

## [1.65.1] - 2026-07-01 — Acrux

### Fixed
- **Extensions: `extensions:enable`/`disable` no longer leave a trailing-whitespace line in
  `config/extensions.php`.** `ExtensionStateWriter::writeList()` captured the whitespace before the
  closing bracket and re-emitted a literal indent in front of it, producing a dangling 4-space line
  above `]` on every enable/disable — which then trips `Squiz.WhiteSpace.SuperfluousWhitespace` in
  phpcs/CI. The writer now folds that whitespace into the match and writes the closing indent and
  bracket cleanly.
- **Console: CLI commands no longer collide with Symfony's global option shortcuts.** Four commands
  declared options whose shortcuts (or, for `install`, the name too) clashed with the reserved
  globals, so Symfony threw `An option with shortcut "…" already exists` when the command's
  definition merged with the application's — on both run and `help`, making the command unrunnable:
  - `serve` `--queue` dropped its `-q` shortcut (clashed with `-q/--quiet`).
  - `cache:expire` `--verify` and `di:container:compile` `--validate` dropped their `-v` shortcut
    (clashed with `-v/--verbose`).
  - `install` `--quiet` (which meant "non-interactive, use env vars", not "suppress output") was
    **renamed to `--unattended`** — it collided with the global `--quiet`/`-q` on both name and
    shortcut. The global `-q/--quiet` now resolves normally on that command.

  All long options are preserved (`--queue`, `--verify`, `--validate`, `--unattended`); only the
  colliding shortcuts were removed.

## [1.65.0] - 2026-06-30 — Acrux

### Added
- **Database: `QueryBuilder::forceDelete()`** — permanently deletes matching rows, bypassing
  soft-delete even on a soft-deletable table (one with a `deleted_at` column). Previously the only
  way to hard-delete such a row (e.g. to re-insert the same unique key in an upsert) was raw SQL,
  since the hard-delete path was reachable only internally from `delete()`. Added to
  `QueryBuilderInterface`.
- **Validation: coercion `MutatingRule`s** — `CastToInt`, `CastToBoolean`, `CastToDate`. The
  `Validator` rule set could validate but not coerce (`filtered()` returned uncoerced input); these
  cast input before the validating rules run, so a rule pipeline can both normalize and validate.
- **Validation: `DbUnique` exclude-by-column** — a fifth `$exceptColumn` constructor argument
  (default `'id'`) so a record keyed by a non-`id` primary column (e.g. `uuid`) can exclude the
  current row on update. The except-column is identifier-validated like the table/column.
- **Auth: `api_key_uuid` request attribute** — `ApiKeyAuthenticationProvider` now also sets the
  acting key's own uuid (alongside `api_key_scopes`), so callers can attribute an action to the
  specific API key (audit, rate-limit keying) without re-reading the `api_keys` table.
- **Extensions: `ServiceProvider::resetLoadedRoutes()`** — resets the process-global
  loaded-routes latch so a fresh `Framework::boot()` in the same process re-registers route files
  (the latch otherwise silently skips extension routes after the first boot — e.g. across test boots).

### Fixed
- **Routing: `AuthMiddleware` now always populates `auth.user`.** After a successful auth it
  synthesises a basic `UserIdentity` (uuid, roles, scopes, email/username/status) when the optional
  enricher (`auth_to_request`) has not set one, so `auth.user` is never silently null. Previously a
  route running `auth` without the enricher left `auth.user` unset — silently fail-closing permission
  gates that read it and dropping actor/audit attribution.
- **Routing: `RequireScopeMiddleware` now enforces file-defined routes.** It only read the
  `#[RequireScope]` attribute config and fell **open** when absent, so a route declaring its scope
  as a middleware param (`->middleware('require_scope:read:content')`) got no enforcement. It now
  falls back to the middleware params (a single any-of group) and enforces them **fail-closed**.
- **Database: `TableBuilder` now applies column drops.** `executeAlterations()` did not forward
  `drop_columns` to the SQL generator, so `dropColumn()` during `alterTable()` was a silent no-op.

### Upgrade Notes
- **Scope enforcement tightened (`RequireScopeMiddleware`).** A route that declared its required
  scope as a middleware param — `->middleware('require_scope:read:content')` — was previously **not**
  enforced (it fell open when no `#[RequireScope]` attribute was present). It now enforces
  **fail-closed**. If any such route relied on that missing check, requests lacking the scope will now
  correctly receive `403`. Routes using the `#[RequireScope]` attribute are unaffected.
- No config defaults changed; no new env vars; no migrations.

## [1.64.0] - 2026-06-28 — Zosma

### Added
- **API key prefix is configurable.** The generated key prefix (`gf_live_…` / `gf_test_…`) is no
  longer hard-coded — `ApiKeyService` reads the brand from `auth.api_keys.prefix` (env
  `API_KEY_PREFIX`, default `gf`). Set it to rebrand keys per app (e.g. `lm` → `lm_live_…`). Only the
  first 16 chars are stored as the indexed lookup prefix, so keep it short. Backward compatible — the
  default reproduces the existing `gf_*` keys.
- **API key lifecycle is auditable.** `ApiKeyService::create/rotate/revoke` now emit framework entity
  events (`EntityCreatedEvent`/`EntityUpdatedEvent` for the `api_keys` table) so an audit consumer can
  record who minted, rotated, or revoked a key — previously these went through `Model::save()` and
  emitted nothing. The event payload is **identity only** (uuid, name, key_prefix, scopes, …) and
  never carries the plaintext or the `key_hash`. Best-effort dispatch — a failed audit never breaks
  the key operation. Covers every path (HTTP, CLI, any `ApiKeyService` caller).

### Fixed
- **Webhook list endpoints no longer 500 on the query validator.** `WebhookController::listSubscriptions`
  and `listDeliveries` chained `->offset()->limit()`, but the strict query validator rejects OFFSET
  set before LIMIT (`OFFSET requires LIMIT to be set`). Reordered to `->limit()->offset()`.
- **`WebhookSubscription` inserts no longer fail on PostgreSQL.** The model didn't set
  `$timestamps = false`, so the ORM bound `DateTimeImmutable` `created_at`/`updated_at` values
  (DB-defaulted columns) through the string-bind path, throwing on insert. Now disabled like
  `WebhookDelivery`/`ApiKey`, letting the DB fill the timestamps.
- **Webhook UUID columns widened to fit the generated ids.** `webhook_subscriptions`/
  `webhook_deliveries` declared `uuid varchar(12)`, but ids are `wh_sub_`/`wh_del_` + a 16-char nano
  id (23 chars). SQLite ignores the length so it was never caught; PostgreSQL overflowed every insert.
  The auto-create path now uses `varchar(32)`.

> These webhook fixes were latent: the framework ships `WebhookController` but does not register its
> routes, so the endpoints were never exercised against PostgreSQL until an application mounted them.

- **Uploaded blob visibility is now persisted.** `FileUploader::saveBlobRecord()` never wrote the
  `visibility` column, so every blob fell back to the `private` DB default regardless of the
  `visibility` requested at upload — the response *echoed* `public` but the row was `private`, so the
  blob then 401'd on retrieval (`GET /blobs/{uuid}`), breaking any `<img>` use of a "public" upload.
  `uploadMedia()` now forwards its options to `saveBlobRecord()`, which persists the requested
  visibility (falling back to `uploads.default_visibility`).

## [1.63.5] - 2026-06-27 — Yildun

> **Theme: the webhook management API is now fully typed in OpenAPI.** 1.63.4 added operation
> summaries to `WebhookController`; this fills in the schemas — query parameters, request bodies, and
> response shapes — so an application that mounts the controller gets a precise spec (and a typed
> client) for subscriptions and deliveries, not just path stubs. **Patch release** — documentation
> metadata only (new doc-only DTOs + attributes), no behavioral change, no new env, no migrations, no
> action required.

### Added
- **Full OpenAPI schemas on `WebhookController`.** Added `#[QueryParam]` for the list/stats query
  parameters (active / status / subscription / page / per_page / days), `#[ApiRequestBody]` for
  create/update, and `#[ApiResponse(schema: …)]` for the subscription, delivery, list, and stats
  responses — backed by new documentation-only DTOs under `Glueful\Api\Webhooks\DTOs`. The
  controller's runtime behavior is unchanged; the DTOs are reflected for docs only (never hydrated),
  the same approach the auth controller uses for `login`.

## [1.63.4] - 2026-06-27 — Yildun

> **Theme: the webhook management API is now self-documenting.** The framework ships a complete
> `WebhookController` (subscription + delivery management), but its methods carried no OpenAPI
> attributes — so an application that mounts these routes got working endpoints that were invisible to
> `generate:openapi` / the typed client. Added `#[ApiOperation]`/`#[ApiResponse]` to all 11 endpoints.
> **Patch release** — documentation metadata only, no behavioral change, no new env, no migrations, no
> action required.

### Added
- **OpenAPI annotations on `WebhookController`.** All 11 webhook-management methods (subscription
  list/create/get/update/delete, rotate-secret, test, stats; delivery list/get/retry) now carry
  `#[ApiOperation]` + `#[ApiResponse]` attributes. Applications that mount the controller (the core
  doesn't auto-register these routes) now get them in the generated `openapi.json` and typed schema,
  the same as any annotated controller. No routes, behavior, or signatures changed — only the
  attributes the docs generator reads.

## [1.63.3] - 2026-06-26 — Yildun

> **Theme: blob writes are now auditable.** `BlobRepository` was constructed without an
> `ApplicationContext`, so its create/update/delete never dispatched entity events — meaning blob
> uploads emitted no `EntityCreatedEvent` and couldn't be audited. **Patch release** — bugfix, no new
> env, no migrations, no action required.

### Fixed
- **`BlobRepository` is now constructed with the `ApplicationContext`**, so its create/update/delete
  dispatch their `Entity{Created,Updated,Deleted}` events (`BaseRepository::dispatchEvent()` no-ops
  without a context). Blob uploads now emit an `EntityCreatedEvent` and can be recorded by an audit/
  activity consumer — previously they were silently un-audited.

## [1.63.2] - 2026-06-26 — Yildun

> **Theme: image-variant caching fix.** A single bugfix — serving a resized blob variant
> (`GET /blobs/{uuid}?width=…`) with the variant cache enabled 500'd, because the rendered binary was
> cached through a JSON-based serializer. **Patch release** — bugfix only, no new env, no migrations,
> no action required.

### Fixed
- **On-the-fly image variants no longer 500 when the variant cache is enabled.** `UploadController`'s
  resized-blob serving (`GET /blobs/{uuid}?width=…`) cached the rendered variant as **raw image bytes**,
  which a JSON-based cache serializer (e.g. the Redis driver's `SecureSerializer`) cannot encode — raw
  bytes aren't valid UTF-8 — so every cached resize threw `JsonException: Malformed UTF-8` and returned
  500 (the un-resized original was unaffected). The variant bytes are now stored **base64-encoded** and
  decoded on read, so caching works across all serializers. A legacy/corrupt cache entry that fails to
  decode falls through to a re-render.

## [1.63.1] - 2026-06-25 — Yildun

> **Theme: resilient event dispatch + dead auth events.** Related fixes that together restore delivery
> of auth/security events (logins, logouts, failed logins, rate-limit/security violations) to their
> listeners. `ActivityLoggingSubscriber` — the first listener on every auth/security event — was
> **unresolvable** (it required a `LogManager` the container never registers), so resolving it threw;
> and the dispatcher did **not** isolate listener failures, so that throw aborted the whole dispatch
> before any later listener (cache invalidation, an audit extension, …) ran. The session-event
> dispatcher swallows dispatch errors, so logins silently succeeded with nothing logged. **Patch
> release** — bugfixes, no new env, no migrations, no action required.

### Fixed
- **A throwing event listener no longer aborts the dispatch and starves the listeners after it.**
  `EventDispatcher::dispatch()` now catches each listener's `Throwable`, logs it, and continues to the
  next listener (on both the hot and traced paths) — a single broken or misconfigured listener can no
  longer take the rest of the chain down with it. Previously the first listener to throw ended dispatch
  for that event entirely.
- **`ActivityLoggingSubscriber` is now resolvable.** It required a non-nullable `LogManager`, which is
  not a container-registered service, so the autowiring resolver could not construct it — making the
  subscriber throw on every auth/security event. Its constructor now takes `?LogManager $logger = null`
  and falls back to `LogManager::getInstance()`. Combined with the dispatcher fix, auth/security events
  are delivered to all listeners again (the framework's own activity logging, plus any app/extension
  subscriber such as glueful/audit).
- **Failed logins now emit `AuthenticationFailedEvent`.** The event was declared and listeners subscribe
  to it, but nothing ever dispatched it — so failed login attempts were invisible to activity logging and
  audit consumers. `AuthenticationService::verifyCredentials()` now dispatches it (best-effort,
  context-guarded, never breaks the login flow) when credentials are rejected (`invalid_credentials`) or
  the resolved account is disabled (`user_disabled`), carrying the attempted username plus the request's
  client IP and user-agent when available.

## [1.63.0] - 2026-06-25 — Yildun

> **Theme: entity-deletion event + subclass domain-event dispatch.** `BaseRepository` now emits an
> `EntityDeletedEvent` on a successful delete — completing the create/update/delete triplet so audit,
> cache-invalidation and notification consumers can react to deletes, not just writes. And the
> repository's event-dispatch helper is now `protected`, so repository subclasses (including those in
> extensions) can emit their own domain events through the same best-effort, context-guarded path.
> **Minor release** — additive: a new event (fires only if something subscribes) plus a visibility
> widening; no breaking changes, no new env, no migrations.

### Added
- **`Glueful\Events\Database\EntityDeletedEvent`**, dispatched from `BaseRepository::delete()` after a
  successful delete (`affected_rows > 0`). It carries the **pre-delete** record (read before the delete)
  so consumers can derive the entity's identity/labels, plus metadata matching the create/update events
  (`entity_id`, `primary_key`, `affected_rows`, `operation: 'delete'`). Mirrors `EntityCreatedEvent`'s
  surface (`getEntity()`/`getEntityId()`/`getTable()`/`getCacheTags()`/`isUserRelated()`, with a
  `getOriginalData()` alias). Completes the entity CRUD event triplet; no-op deletes (missing row / zero
  affected) emit nothing.

### Changed
- **`BaseRepository::dispatchEvent()` is now `protected`** (was `private`), so repository subclasses —
  including those in extensions — can emit their own domain events through the framework's best-effort,
  context-guarded dispatch helper (it no-ops when the repository was constructed without an
  `ApplicationContext`). No behavior change to existing repositories.

## [1.62.0] - 2026-06-24 — Xuange

> **Theme: user-record enrichment seam.** A new core contract lets an authorization (or other)
> extension attach fields to the user *records* an identity store returns — the read-side symmetric
> of the existing `identity.claims_provider` seam (which enriches the one authenticated identity at
> login). It exists so glueful/users can surface a user's `roles` on `/users`, `/users/{uuid}` and
> `/me` without depending on glueful/aegis, and so a future extension can attach teams/etc. the same
> way. **Minor release** — additive contract, no behavior change unless an extension registers an
> enricher, no new env, no migrations.

### Added
- **`Glueful\Auth\Contracts\UserRecordEnricherInterface`** + the `users.record_enricher` container
  tag. An implementation receives a batch of user UUIDs and returns additive fields to merge per
  record (e.g. `{roles: […]}`); a consumer (the identity store's read endpoints) collects every
  tagged service and folds their output into each record. Implementations must be batch-friendly
  (one query, no N+1) and additive (they cannot change identity facts). Mirrors
  `IdentityClaimsProviderInterface` for read payloads rather than the authenticated principal.

## [1.61.2] - 2026-06-23 — Wezen

> **Theme: permission gate fail-closed fix.** Every `#[RequiresPermission]` / `gate_permissions` route returned **403 for fully authorized users** because the `auth.user` principal the gate reads was never populated — `AuthMiddleware`'s enricher lookup used a leading-backslash container id that never matched, so the enricher silently never ran. The gate then saw a null principal and denied. Plus a companion cache-key fix so file/Memcached backends accept the framework's colon-namespaced keys (login could fail on those drivers). **Patch release** — bugfixes, no new env, no migrations, no action required.

### Fixed
- **`#[RequiresPermission]` routes no longer fail closed (403) when the auth-attribute enricher is registered.** `AuthMiddleware::autoEnrichRequest()` looked the enricher up by a leading-backslash string id (`'\Glueful\Permissions\Middleware\AuthToRequestAttributesMiddleware'`), but the container registers it under the `::class` form (no leading backslash) and does not normalize the two. `Container::has()` therefore returned false, the enricher never ran, and the `auth.user` `UserIdentity` it sets was never populated — so `GateAttributeMiddleware` (which every `#[RequiresPermission]` / `gate_permissions` route relies on) saw a null principal and returned 403 for every permissioned request, even for a fully authorized user. The lookup now uses `AuthToRequestAttributesMiddleware::class`, matching the container key. No new env, no migrations.
- **File and Memcached cache drivers no longer reject colon-namespaced keys.** `FileCacheDriver` and `MemcachedCacheDriver` listed `:` among PSR-16's reserved characters and threw `CacheException::invalidCharacters` on any key containing one. But the framework namespaces every cache key with a colon (`session:`, `provider:`, `user_permissions:`, `user_sessions:`), so logging in on a file (or Memcached) cache backend failed with `Cache key 'session:…' contains invalid characters` the moment `SessionCacheManager` tried to store the session. Both drivers now allow `:` (the file driver md5-hashes the key into the filename, so it is filesystem-safe; colons are valid Memcached keys), matching `RedisCacheDriver`, which already permitted it. No new env, no migrations.

## [1.61.1] - 2026-06-22 — Wezen

> **Theme: CORS on every response.** The framework applied CORS headers only to the OPTIONS preflight, so cross-origin **regular** responses — and especially **error/exception** responses (422, 401, …) — shipped without `Access-Control-Allow-Origin`, and browsers withheld the body. A separately-served frontend (e.g. a Vite dev SPA on another origin) calling the API would therefore get an empty/unreadable body for any validation or error response. `Application::handle()` now applies CORS to the **final** response — in both the dispatch and exception-handler branches — so the headers that were always intended for these responses are actually present. **Patch release** — bugfix, no new env, no migrations, no action required.

### Fixed
- **Cross-origin error/regular responses are now readable.** `Application::handle()` applies CORS headers to the final response in both the normal **and** exception-handler branches, so a cross-origin client (e.g. a dev SPA on a different origin) can read the body of a `422`/`401`/etc. Previously only the OPTIONS preflight carried CORS headers, leaving regular and error response bodies blocked by the browser. Same-origin requests and disallowed origins are unaffected.

### Added
- **`Cors::applyToResponse(Request, Response)`** (supporting the fix above). Applies the regular-request CORS headers (`Access-Control-Allow-Origin`, `Vary: Origin`, plus `Access-Control-Expose-Headers` / `Access-Control-Allow-Credentials` per config) to an already-built response. No-op when there is no `Origin`, the origin is not allowed, or the header is already set (e.g. a preflight response), so it never clobbers the router's preflight handling.

## [1.61.0] - 2026-06-20 — Wezen

> **Theme: API-docs tag filtering.** The OpenAPI generator gains a tag allow/deny filter (`documentation.options.tags.include` / `.exclude`, env-driven) so a consumer-facing spec can drop infrastructure groups (e.g. `Health`, `Documentation`, `Security`) without turning off whole route sources (`include_framework_routes` / `include_extensions`). Plus a small config cleanup — the dead `route_definitions` / `extension_definitions` doc-config keys (unread by the reflect generator) are removed. **Minor release** — additive: filtering defaults off (empty lists), no breaking API changes, no new migrations, no behavioral change to existing specs.

### Added
- **OpenAPI tag allow/deny filter.** New `documentation.options.tags.include` / `.exclude` (both default empty = no filtering; comma-separated env `API_DOCS_INCLUDE_TAGS` / `API_DOCS_EXCLUDE_TAGS`) drop operations from the generated spec by tag, *before* write — so a consumer-facing spec can exclude infra groups (e.g. `Health`, `Documentation`, `Security`) without turning off whole route sources (`include_framework_routes` / `include_extensions`). Allow-list empty = keep all; deny-list wins over allow; dropped operations take their now-unreferenced tags + schemas with them. The filtering logic is a pure, unit-tested static `DocGenerator::filterPathsByTags()`.

### Removed
- **Dead doc-config keys `documentation.paths.route_definitions` and `documentation.paths.extension_definitions`.** They pointed at the removed comment generator's `json-definitions/{routes,extensions}/` output dirs and are unread by the reflect generator, which merges only top-level `docs/json-definitions/*.json` fragments.

## [1.60.0] - 2026-06-19 — Vega

> **Theme: Engine-agnostic installer + first-run setup seams.** `php glueful install` now configures and migrates **any** database engine (MySQL/PostgreSQL/SQLite), not just SQLite, with reconnected interactive credential prompts. A new `Glueful\Installer\` toolkit (`EnvWriter`, `ConnectionTester`, `Installer`, `DatabaseConfig`, `InstallState`) lets an app drive first-run setup from CLI **or** a UI without shelling out — under two hard invariants: a failed DB test mutates nothing, and the tested credentials are exactly what migrations run on. Plus `.env` writes are now quoted + atomic (one `EnvWriter`, replacing two unsafe copies), and `MigrationManager` accepts an injected `Connection`. **Minor release** — additive (no breaking API changes, no new env, no migrations). **Has `### Upgrade Notes`** (the now-interactive `install`).

### Added
- **Engine-agnostic installer + `Glueful\Installer\` seams.** `php glueful install` now configures and migrates **any** database engine (MySQL/PostgreSQL/SQLite), not just SQLite, with reconnected interactive credential prompts. New reusable services — `EnvWriter` (atomic, quoting), `ConnectionTester` (transient probe of explicit creds, typed result, with a short connect timeout so an unreachable host fails fast instead of hanging), `Installer` (preflight-first pipeline, step-based `InstallResult`), `DatabaseConfig`, `InstallState` — let an app drive first-run setup from CLI or a UI without shelling out. Two hard invariants: a failed DB connection test mutates nothing (`.env` untouched), and the tested credentials are exactly the connection migrations run on.

### Changed
- **`MigrationManager` accepts an optional injected `Connection`** (appended 4th constructor arg) so the installer migrates the just-tested connection rather than the already-loaded config. Behavior is unchanged when none is injected.

### Fixed
- **`.env` writes are now quoted/escaped and atomic.** The two private `updateEnvFile()` copies (in `install` and `generate:key`) — which wrote unquoted values and could corrupt `.env` on a password containing spaces/`#`/`=`/quotes — are replaced by the single `EnvWriter`.

### Upgrade Notes

- **`php glueful install` is now engine-agnostic and interactive.** By default it prompts for the database engine + credentials (previously it silently set up SQLite only). **Non-interactive callers** (CI, a `post-create-project-cmd`, scripts) should pass **`--quiet`** to use the existing `.env` without prompts, or **`--skip-database`** to skip DB setup/migrations entirely. The bundled api-skeleton's `post-create-project-cmd` is updated to `install --force --quiet`. No env or config changes; no migrations.

## [1.59.0] - 2026-06-19 — Unukalhai

> **Theme: First-party frontend serving + OpenAPI doc ergonomics.** A new `ServiceProvider::serveFrontend()` seam serves a built SPA or static bundle at any **literal** path (e.g. `/admin`) with secure asset serving, an `index.html` deep-link fallback, and a content-hash-aware cache split — replacing the `/extensions/{mount}`-only `mountStatic()` (removed, along with the dead `SpaManager`/`StaticFileDetector`/`SpaProvider`). Alongside: the OpenAPI reflect generator now gives inferred `401`/`403`/`429` responses a JSON body schema and lets `#[FromQuery]`/`#[FromRoute]` carry `description`/`example` (cutting repeated controller attributes), and a router fix makes `HEAD` requests to any file response safe. **Minor release** (new features + a breaking `mountStatic()` removal, per the pre-public policy); no migrations, no env changes. **Has `### Upgrade Notes`.**

### Added
- **OpenAPI: inferred error responses now include JSON body schemas.** The reflect generator's automatic `401`/`403` (secured routes) and `429` (rate-limited routes) responses now carry a default `{success,message}` JSON schema, while keeping rate-limit headers and preserving explicit `#[ApiResponse]` precedence. New `documentation.errors` config lets apps swap in a reflected DTO schema and opt into always-emitted statuses such as `500`.
- **OpenAPI: `#[FromQuery]` and `#[FromRoute]` can document source parameters.** Both source attributes now accept optional `description` and `example` arguments, and the reflect generator includes them on generated query/path parameters. Hydration remains presence-based and unchanged.
- **`ServiceProvider::serveFrontend(string $path, string $dir, array $options = [])`** — serve a first-party SPA or static bundle at any literal path (e.g. `/admin`), with secure asset serving (traversal/dotfile/`.php` denial, mime, ETag/304), an `index.html` deep-link fallback for client-side routing (`spaFallback`, default true), and a cache split (immutable content-hashed assets, `no-cache` shell). Request trailing slashes are handled by the router; the mount argument itself is strict.

### Fixed
- **`HEAD` requests to a `BinaryFileResponse` no longer 500.** `Router::dispatch()` stripped the HEAD body with `setContent('')`, which `BinaryFileResponse` rejects; it now swaps in a body-less `Response` preserving status and headers. Affects any file/download route, not just `serveFrontend()`.

### Removed
- **`ServiceProvider::mountStatic()`** and the unused `SpaManager` / `StaticFileDetector` / `SpaProvider` — superseded by `serveFrontend()`, which serves at any literal path (not just `/extensions/{mount}`) and adds the SPA deep-link fallback `mountStatic()` lacked. No production consumers existed.

### Upgrade Notes

- **`mountStatic()` is removed — migrate to `serveFrontend()`.** Replace `$this->mountStatic('foo', $dir)` (which served at `/extensions/foo`) with `$this->serveFrontend('/foo', $dir)` (any literal path, plus an `index.html` deep-link fallback). The mount path is now a strict literal (leading `/`, lowercase `[a-z0-9-]` segments, no trailing slash). For a **plain** static bundle that should `404` on a miss (the old no-SPA behavior), pass `['spaFallback' => false]`. Note `serveFrontend()` no-ops with a warning if the bundle has no `index.html` (when `spaFallback` is on).
- **`SpaManager` / `StaticFileDetector` / `SpaProvider` are removed** (dead code — `SpaProvider` is dropped from the container's provider list). They had no callers; if you somehow resolved `StaticFileDetector` from the container, it is gone.

## [1.58.1] - 2026-06-15 — Thuban

> **Theme: OpenAPI response-schema fidelity.** Three additive generator fixes so reflected `ResponseData` DTOs document response bodies accurately: the success envelope marks `success`/`message`/`data` `required`, and `#[ArrayOf]` resolves array `items` in **response** mode (previously request-mode only). `#[ArrayOf]` is relaxed to target any class so response DTO item types need not implement `RequestData`; the request-DTO element constraint moves into the hydrator (fails loud, behavior unchanged). **Patch release; no migrations, no config/env changes.**

### Fixed
- **OpenAPI: success envelope marks `success`/`message`/`data` as `required`.** The single-object success envelope now matches the flat-pagination envelope, which already marked them. Additive; those keys are always present at runtime.
- **OpenAPI: `#[ArrayOf]` is honored in response mode.** `ClassSchemaReflector` now resolves array `items` from `#[ArrayOf]` for `ResponseData` DTOs too (previously request-mode only), falling back to the `@var Foo[]` docblock. `#[ArrayOf]` is now the consistent array element-type source for both request and response DTOs. `ArrayOf` itself is relaxed to accept any existing class (not just `RequestData` implementations), so response DTO item types can be decorated without implementing `RequestData`.
- **Hydrator: `#[ArrayOf]` on a request DTO still requires a `RequestData` element class** — now enforced in the hydrator (the constraint moved off `#[ArrayOf]` so response DTOs can use it). Fails loud (`LogicException`), consistent with the other v2 hydrator structural-misuse guards (dual-source, nested-source-attribute).

## [1.58.0] - 2026-06-15 — Thuban

> **Theme: Typed request-DTO hydration v2.** `RequestData` DTOs gain array & nested-DTO hydration (failing as a clean `422`, never a `TypeError`/500), path/query field merging via `#[FromRoute]`/`#[FromQuery]`, `#[ArrayOf]` as the sole array element-type source for request DTOs, a `ValidatesSelf` cross-field hook, and app-registered custom rules via a built-in-aware `RuleRegistry`. Fully additive — flat scalar v1 DTOs are byte-identical, with no config or env changes — and closes the request-DTO v1 boundaries shipped in 1.57.0. **Minor release; no migrations.**

### Added
- **Typed request-DTO hydration v2 — closes the v1 request-DTO boundaries** (the "v1 sharp edges" noted under 1.57.0 no longer apply). `RequestData` DTOs now hydrate arrays and nested DTOs (failing as 422, never a `TypeError`/500 — the non-scalar/un-ruled-param sharp edge is gone), pull fields from path/query via `#[FromRoute]`/`#[FromQuery]` (v1 was JSON-body-only), declare array element types with `#[ArrayOf]` (the sole element-type source for request DTOs — `@var` is not read), run cross-field checks via the `ValidatesSelf` contract, and resolve app-registered custom rules through a built-in-aware `RuleRegistry`. Source-attribute misuse (a field with both `#[FromRoute]` and `#[FromQuery]`, or a source attribute on a nested DTO, or a `#[FromRoute]` with no route placeholder) fails loud. Flat scalar DTOs are unchanged. See `docs/REQUEST_DTOS.md`.

## [1.57.0] - 2026-06-14 — Sargas

> **Theme: Types-first I/O & a single code-first OpenAPI generator.** A typed-DTO request/response convention (`RequestData`/`ResponseData`, `CollectionResponse`/`PaginatedResponse`, `#[Rule]`/`#[ResponseStatus]`/`HasResponseMessage`) where types drive both runtime enveloping and the generated spec, plus auto-`422`, `JsonResource`/`ResourceCollection` auto-normalization, and a `scaffold:dto` command. The OpenAPI generator is consolidated to a single **code-first `reflect`** engine: the legacy docblock-parsing `comments` generator is removed, structure is derived from the live route table + types, and a minimal typed attribute surface (`#[ApiOperation]`/`#[QueryParam]`/`#[ApiRequestBody]`/`#[ApiResponse]`) documents only what types can't express. **Minor release** (new features + the comment-generator removal + default changes), per the pre-public cadence. **Has `### Upgrade Notes`.**

### Added
- **OpenAPI `reflect` generator: hand-authored override attributes (Phase 3 Stage 1).** Four method-level attributes in `Glueful\Routing\Attributes\` let you fill the gaps the code-first `reflect` generator cannot infer from types alone — structure (paths, params, security, request/response schemas) stays inferred; these cover what types cannot express. `#[ApiOperation]` overrides the derived summary, description, tags, operationId, and adds `deprecated`; every field is optional and omitting a field keeps the derived value. `#[QueryParam]` (repeatable) documents arbitrary query parameters (`?days=30`, `?status=active`) not expressible as PHP types; parameters are merged path → field-selection → `#[QueryParam]` and deduped by `(name, in)` with `#[QueryParam]` winning over a generated param of the same name (e.g. overriding the auto-generated `fields` param). `#[ApiRequestBody]` documents a request body the generator can't infer from a *hydrating* `RequestData` param (a handler that must stay manual — polymorphic login, resource store/update — or a non-JSON body) via a two-parameter, type-first API: `schema:` is a DTO **class** reflected to a raw object schema for a (usually `application/json`) doc-only body, while `inlineSchema:` is a raw OpenAPI array for **non-JSON** bodies only (multipart file uploads, `application/octet-stream`, etc.). Exactly one of the two must be set (XOR), and `inlineSchema` with `contentType: 'application/json'` is rejected with `InvalidArgumentException` at load time (it would recreate the inline-JSON mini-language). When present the attribute still wins over `RequestData`/`#[Validate]` inference; when absent that inference is unaffected. `#[ApiResponse]` gains a new `body:` parameter (`'binary'|'text'|'object'`) for **non-JSON response bodies** a DTO cannot model (file downloads, HTML pages, opaque blobs); `body:` is honored only when `schema` is null — when both are set the DTO class schema wins; an invalid value throws `InvalidArgumentException` at load time. All four attributes are read by `RouteReflectionDocGenerator` and are fully guarded (generation never throws). See `docs/OPENAPI_REFLECT.md` for the complete override surface and DTO-first usage guide.
- `Glueful\Http\Contracts\HasResponseMessage` — a returned `ResponseData`/`CollectionResponse`/`PaginatedResponse` may now supply its own envelope `message` via `responseMessage()` (defaults unchanged — `'Success'`/`'Created successfully'`/`'Data retrieved successfully'` — when not implemented).
- **Typed response DTOs: a controller method returning a `ResponseData` is automatically enveloped into the standard `{success, message, data}` response.** A new empty marker interface `Glueful\Http\Contracts\ResponseData` is the only contract required — when `Router::normalizeResponse()` receives a `ResponseData` return value it delegates serialization to the new pure `Glueful\Serialization\ResponseDataSerializer::toArray()` and wraps the result in `Response::success($data)` (200), `Response::created($data)` (201), or an equivalent envelope for other 2xx codes. A new method attribute `Glueful\Routing\Attributes\ResponseStatus` sets the success status (`#[ResponseStatus(201)]` → 201 Created); the attribute constructor rejects non-2xx codes with `InvalidArgumentException` at load time (fail-loud, not silently discarded). `ResponseDataSerializer` reflects public typed properties, skips uninitialized ones, and maps values: backed enum → `->value`; pure enum → `->name`; `DateTimeInterface` → ISO-8601 (`format('c')`); nested `ResponseData` → recursed; arrays → element-wise; a DTO that declares its own `toArray()` method bypasses reflection entirely (escape hatch). A cycle/depth guard (`MAX_DEPTH = 5`) terminates self-referential DTOs with `null` rather than looping. In `documentation.generator='reflect'` mode `RouteReflectionDocGenerator` infers the success-response OpenAPI schema from the handler's `ResponseData` return type (envelope-wrapped DTO schema at the `#[ResponseStatus]` status, defaulting to 200), providing symmetry between the runtime payload and the generated spec; an explicit `#[ApiResponse]` at the same status still overrides, and 4xx/error responses still come from `#[ApiResponse]` alone. **v1 boundaries:** `ResponseData` only — `JsonResource`/`ResourceCollection` (the rich transformation path) keep their own `->toResponse()` envelope rather than the `ResponseData` envelope (and are auto-normalized through it — see the Resource auto-normalization entry below); public typed properties serialized (or a custom `toArray()`); success response only (error/4xx via `#[ApiResponse]`); collections and pagination are not first-class (wrap a list in a plain array property). See `docs/RESPONSE_DTOS.md` for the usage guide.
- **Typed request DTOs: a controller parameter implementing `RequestData` is auto-hydrated and validated from the JSON body.** A new marker interface `Glueful\Validation\Contracts\RequestData` and attribute `Glueful\Validation\Attributes\Rule` (targets: parameter, property) let you express the request contract as a plain PHP class with constructor-promoted properties. When the router (`Router::resolveMethodParameters()`) encounters a method parameter whose type implements `RequestData`, it decodes the JSON body, validates each field against the parameter's `#[Rule('required|email|…')]` constraints via `RequestDataHydrator` → `RuleParser` → `Validator`, and passes the constructed, type-coerced DTO directly to the handler. Validation failure throws `ValidationException` (→ 422); malformed JSON throws `ValidationException::forField('body', …)` (→ 422). In `documentation.generator='reflect'` mode the OpenAPI request-body schema is inferred automatically from the DTO's constructor parameters and their `#[Rule]` constraints — no `#[Validate]` attribute needed. **v1 boundaries:** JSON body only (no form/multipart fallback); constructor-promoted properties only (non-promoted/non-public properties are not documented); use a `RequestData` parameter *instead of* `#[Validate]` for the body — in reflect docs a `RequestData` param supersedes `#[Validate]`, but at runtime `#[Validate]` is enforced by the opt-in `ValidationMiddleware` before parameter resolution, so combining both on one route is unsupported; a non-scalar or un-ruled promoted param can surface a `TypeError` (500) rather than a 422. *(These were the boundaries of request-DTO **v1** as shipped in 1.57.0; all of them — JSON-body-only, no array/nested hydration, and the non-scalar/un-ruled `TypeError` edge — are superseded by request-DTO **v2** (see `[Unreleased]`), which hydrates arrays/nested DTOs as 422, merges path/query via `#[FromRoute]`/`#[FromQuery]`, and adds the `ValidatesSelf` cross-field hook.)* See `docs/REQUEST_DTOS.md` for the usage guide.
- **OpenAPI: `reflect` generator documents response bodies from typed DTO classes via `#[ApiResponse]`.** A new repeatable method attribute `Glueful\Routing\Attributes\ApiResponse` declares a route's responses by status (`#[ApiResponse(200, UserData::class)]`, `#[ApiResponse(404, description: 'Not found')]`). In reflect mode each instance is reflected into an OpenAPI response object whose body schema is derived from the typed `$schema` DTO class by the new pure reflector `Glueful\Support\Documentation\ClassSchemaReflector::toSchema()`. The reflector maps a class's public, non-static typed properties to an OpenAPI object schema: scalars (`string`/`int`/`float`/`bool`), nullable `?T`, `DateTimeInterface` → `date-time`, backed enums → typed `enum` values (pure enums → case names), nested DTO classes (recursive, with a depth/cycle guard so self-referential DTOs terminate), and `array` properties whose item type is taken from a `@var Foo[]`/`@var array<Foo>` docblock when resolvable (otherwise `items: {}`); it is pure and never throws (a missing/uninstantiable class yields `{type: object}`). `#[ApiResponse]` options: `collection: true` wraps the schema as an array, and `envelope: true` (default) wraps it in Glueful's success envelope `{success, message, data}` (matching `Response::success()`); a schema-less attribute produces a description-only response. Attribute responses overlay the generator's default response set keyed by status — an explicit `200` replaces the minimal default while the auto `401`/`403`/`429` remain — so handlers with no `#[ApiResponse]` are unchanged. Handler-method reflection is shared with `#[Validate]` request-body inference and is fully guarded.
- **OpenAPI: `DocGenerator` now normalises inline path schemas for OpenAPI 3.1.** `getSwaggerJson()` previously ran the 3.1 nullable transform (`nullable: true` → `type: [T, 'null']`) only over `components.schemas`; it now also walks each operation's `parameters[].schema`, `requestBody.content.*.schema`, and `responses.*.content.*.schema`, so inline schemas (e.g. a reflected DTO's nullable property) render in the correct 3.1 array form. No-op under 3.0.x; benefits both `reflect` and `comments` modes.
- **OpenAPI: `reflect` generator infers JSON request bodies from `#[Validate]`.** In reflect mode, POST/PUT/PATCH operations now gain a `requestBody` derived from the `#[Validate(...)]` attribute on the route's handler method. A new pure mapper `Glueful\Support\Documentation\ValidationRuleSchema::toObjectSchema()` turns Laravel-style rule strings (`field => 'required|email|min:8'`, or per-field arrays) into an OpenAPI object schema: `required`/type rules (`string`/`integer`/`int`/`numeric`/`boolean`/`bool`/`array`), string formats (`email`/`uuid`/`url`→`uri`/`date`/`datetime`+`date_format`→`date-time`), `in:` → `enum`, and `min:`/`max:` as `minLength`/`maxLength` (strings) or `minimum`/`maximum` (numbers); unrecognised rules (`confirmed`, `unique:`, `exists:`, `nullable`, `sometimes`, …) are ignored and untyped fields default to `string`. The example payload reuses `ExampleDeriver`. Only body-bearing verbs are considered — `#[Validate]` on GET/DELETE/HEAD/OPTIONS (query validation) yields no body — and handler reflection is fully guarded, so closures, invokables, and unresolvable handlers simply produce no request body and never throw. Response bodies are documented separately via `#[ApiResponse]` (above).
- **OpenAPI: code-first `reflect` generator.** New `documentation.generator` switch (env `API_DOCS_GENERATOR`) selecting `'comments'` (default, unchanged docblock/JSON-fragment parsing) or `'reflect'`. In reflect mode `OpenApiGenerator` derives the spec's `paths` directly from the live route table instead of parsing docblocks: per-route `security` is computed from the route's real middleware via the configured `SecuritySchemeRegistry`, path parameters (with `where()` constraints as `pattern`) and GraphQL-style `fields`/`expand` query params come from the route definition, required scopes are documented in prose, and rate-limited routes gain a `429` with the standard rate-limit headers. The Router is loaded the same way as `route:debug` (`RouteManifest::load()` + attribute scan); if it was built from the compiled route cache (which strips per-route metadata) the manifest is reset and rebuilt so reflection sees fresh `Route` objects. The same registry instance is shared between the `DocGenerator` and the reflect generator. Resource-route expansion (`include_resource_routes`) still applies. *(Introduced this release as opt-in alongside the comment generator; later in this same release `comments` was removed and `reflect` became the sole, unconditional generator — see Removed.)*
- **OpenAPI: opt-in pruning of unreferenced default schemas.** New `documentation.options.prune_unreferenced_schemas` (env `API_DOCS_PRUNE_UNREFERENCED_SCHEMAS`, default `false`). When enabled, `DocGenerator::getSwaggerJson()` drops the built-in default component schemas (`LoginRequest`, `User`, `Notification`, …) that no path or webhook references, so SDK/codegen tools stop emitting dead types. Reachability is computed transitively from `paths`/`webhooks`, so referenced schemas and their dependencies are kept, and schemas contributed by route/extension fragments are always retained. Off by default for backward compatibility.
- **Typed collection and pagination response DTOs: `CollectionResponse` and `PaginatedResponse` (`Glueful\Http\Responses\`).** Two new final value objects complete the typed-I/O response story for list endpoints. A handler returning `CollectionResponse` is rendered as Glueful's standard success envelope (`{success, message, data: [...]}`) at the handler's `#[ResponseStatus]` status (default 200, honored). A handler returning `PaginatedResponse($items, $page, $perPage, $total)` is rendered as the flat pagination envelope produced by `Response::paginated()` — keys `success, message, data, current_page, per_page, total, total_pages, has_next_page, has_previous_page` — **always at HTTP 200** (`#[ResponseStatus]` has no effect on a `PaginatedResponse`; use `CollectionResponse` for a non-200 collection status). Items in both wrappers are serialized element-wise via `ResponseDataSerializer` (ResponseData DTOs → arrays; plain arrays/scalars and non-ResponseData objects pass through). `PaginatedResponse`'s constructor validates its metadata at construction time: `page >= 1`, `perPage >= 1`, `total >= 0` (invalid values throw `InvalidArgumentException` immediately, preventing a division-by-zero in `Response::paginated()`).
- **OpenAPI: reflect-mode list-schema inference from `@return CollectionResponse<Item>` / `@return PaginatedResponse<Item>` docblocks.** `RouteReflectionDocGenerator` now infers OpenAPI item schemas from the generic type parameter in the handler's return docblock. A fully-qualified class name or a same-namespace short name is resolved and reflected via `ClassSchemaReflector::toSchema()`; when the docblock is absent or the type cannot be resolved (including `use`-aliased names — aliases are not resolved), the items fall back to `{type: object}`. A `CollectionResponse` handler documents an envelope-wrapped `{type: array, items: <Item schema>}` at the `#[ResponseStatus]` status; a `PaginatedResponse` handler documents a flat paginated schema with all pagination keys in the `required` list, always at status 200. An explicit `#[ApiResponse]` at the same status overrides the inferred schema.
- **OpenAPI: auto-derived 422 response for handlers with a `RequestData` parameter.** In `documentation.generator='reflect'` mode, any handler whose parameter list includes a `RequestData`-typed parameter now automatically documents a `422 Unprocessable Entity` response matching the runtime validation-error body (`{success: false, message: string, errors: {<field>: [string]}}`). No annotation is required. An explicit `#[ApiResponse(422, …)]` on the same handler overrides the auto-derived entry.
- **`scaffold:dto` command.** `php glueful scaffold:dto <Name>` generates a request DTO stub (implementing `RequestData` with a sample `#[Rule]` property) in `app/DTOs/` (or `src/DTOs/` in framework-dev mode). Pass `--response` (`-r`) to generate a response DTO stub (implementing `ResponseData`) instead. Pass `--force` (`-f`) to overwrite an existing file without prompting.
- Returning a `JsonResource`, `ResourceCollection`, or `PaginatedResourceResponse` from a controller is now auto-normalized through its own `->toResponse()` (the manual call is no longer required; `#[ResponseStatus]` is threaded as the status). Resource bodies are not reflectable, so document Resource-returning endpoints with `#[ApiResponse]`.

### Fixed
- Reflect-mode docs no longer emit a vestigial description-only `200` response alongside a non-200 inferred success (e.g. a `#[ResponseStatus(201)]` handler now documents only `201`).
- **`ClassSchemaReflector` schema fidelity.** A `@var array<…>` property whose type sat on its own docblock line no longer leaks a bogus `description: "*"` into the generated schema (the same-line description regex was tightened). A DTO with no public typed properties now reflects to `{type: object, properties: {}}` (valid OpenAPI) instead of a malformed `properties: []` — the honest representation of a generic open object.
- **OpenAPI generator: documentation config flags are now honored.** The `documentation.options.include_extensions` and `documentation.options.include_routes` flags were never read in `src/` (dead flags) and `documentation.sources.include_framework_routes` was applied only on the `--force` path. `OpenApiGenerator::processExtensionAndRouteDocs()` now reads all three (each defaulting to `true`, so existing specs are unchanged): `include_extensions=false` skips generating/merging extension fragments, `include_routes=false` skips app route fragments, and `include_framework_routes=false` now excludes the framework's own route files on both the force and non-force paths. An app can now produce a spec of only its own routes through config alone.
- **OpenAPI generator: stale-fragment leakage eliminated.** The spec's `paths` were assembled by globbing the whole `json-definitions/{routes,extensions}` directories, so per-file fragments written by previous runs (including framework routes from an earlier `--force`) were re-merged on every subsequent run regardless of config. The generator now merges only the fragment files produced by the current run: `forceGenerateExtensionDocs()`/`forceGenerateRouteDocs()` return the files they generated, the non-force `CommentsDocGenerator::generateAll()` list is split into extension vs route fragments by directory, and the resulting lists (after flag gating) are merged via the new list-based merge methods.
- **`generate:openapi --clean` now removes nested fragments.** `cleanDefinitionDirectories()` previously called `@rmdir()` on the `routes/`/`extensions/` subdirectories (which silently fails on non-empty dirs) and only `unlink`-ed `*.json` at depth 0, so `routes/*.json` and `extensions/<ext>/*.json` survived `--clean` and were re-merged on the next run. Cleaning is now recursive: every file at any depth is unlinked, then the now-empty subdirectories are removed deepest-first. The operation never throws if a path is already gone and reports an accurate file/directory count.

### Changed
- **Reference example: `AuthController::refreshToken()` now uses typed request and response DTOs** (`Glueful\DTOs\RefreshTokenData` for the request, `Glueful\DTOs\RefreshedTokenData` for the response) instead of manual body extraction and `Response::success(...)`. The enveloped response body is byte-identical to before: `data` carries `access_token`, `refresh_token`, `expires_in`, `token_type`, `user` in the same declaration order; the envelope message (`'Token refreshed successfully'`) is supplied via `HasResponseMessage` and stored in a private property so it is not serialized into `data`. A missing or blank `refresh_token` field is rejected by `#[Rule('required|string')]` as a 422 Validation Error — the SAME status as before (the old code threw `ValidationException::forField('refresh_token', …)`, already a 422), so there is NO error-path status change. The `login` method was intentionally left manual (request is polymorphic — token/api_key shortcut vs credentials — and the response is polymorphic: full session vs 2FA challenge).
- **Reference example: `ResourceController::destroy()` now returns a typed response DTO** (`Glueful\Controllers\DTOs\ResourceDeletedData`) instead of `Response::success(...)`. The enveloped body is byte-identical to before: the `data` payload keeps its own `affected`/`success`/`message` keys (public promoted properties serialized into `data`), while the distinct outer envelope message (`'Resource deleted successfully'`) is supplied via `HasResponseMessage` and stored in a private property so it is not leaked into `data`. `ResourceController::index()` was intentionally **left unchanged** — its `Response::successWithMeta()` body flattens the repository's pagination meta (`current_page, per_page, total, last_page, has_more, from, to, execution_time_ms`), a key set that differs from `PaginatedResponse`/`Response::paginated()` (which emits `total_pages, has_next_page, has_previous_page` instead of `last_page, has_more, from, to, execution_time_ms`); migrating would drop and add keys, breaking the response contract. Permission-denied / not-found paths still return a plain `Response`.
- **Reference example: `UploadController`'s `info`/`signedUrl`/`delete` endpoints now return typed response DTOs** (`Glueful\Controllers\DTOs\BlobInfoData`, `SignedUrlData`, `BlobDeletedData`) instead of `Response::success(...)`. The enveloped bodies are byte-identical to before — `BlobInfoData` uses the serializer's `toArray()` escape hatch to pass the blob row through verbatim (preserving arbitrary column order and the omit-when-absent `native_url` key), `SignedUrlData` declares `native_url` as an uninitialized typed property (skipped by the serializer when absent, emitted last when present), and each DTO supplies its envelope `message` via `HasResponseMessage`. `notFound`/`unauthorized`/disabled paths still return a plain `Response`.
- **Reference example: `HealthController::readiness()` now returns a typed response DTO** (`Glueful\Controllers\DTOs\ReadinessData`, `ResponseData` + `HasResponseMessage`) on its 200 success path — body byte-identical (the per-request `timestamp` passes through unchanged); the 503 "not ready" branch still returns a plain `Response::error(...)`. **`HealthController::database()` was intentionally NOT migrated**: it wraps its success in `privateCached()` to attach `Cache-Control` headers, which the `ResponseData` return path cannot carry — so endpoints that set response-level headers (caching, custom headers) stay manual. This is a documented convention boundary: a typed `ResponseData` return controls body + status + message, not headers.
- **OpenAPI: `DocGenerator` gains explicit-file-list merge methods.** Added `DocGenerator::generateFromExtensionFiles(array $files)` and `generateFromRouteFiles(array $files)`, which merge a caller-supplied list of fragment files instead of globbing a directory. The existing `generateFromExtensions(?string $path)` / `generateFromRoutes(?string $path)` glob methods are unchanged and remain available for backward compatibility.

### Removed
- **OpenAPI: the legacy `comments` (docblock-parsing) generator has been removed; `reflect` is now the only generator.** The `CommentsDocGenerator` (PHPDoc/`@route`/`@response` docblock and JSON-fragment route parsing) is deleted, along with the `documentation.generator` config switch and the `API_DOCS_GENERATOR` env var — the code-first `reflect` generator (introduced earlier in this same release) is now unconditional — its prior opt-in default of `'comments'` no longer applies. `OpenApiGenerator` derives the spec's `paths` solely from the live route table; its constructor no longer accepts a `CommentsDocGenerator` argument (signature is now `(ApplicationContext $context, ?DocGenerator $docGenerator = null, ?FileFinder $fileFinder = null, bool $runFromConsole = false, ?ResourceRouteExpander $resourceExpander = null)`), and the `getCommentsGenerator()` accessor and `processExtensionAndRouteDocs()` orchestration are gone. **Preserved:** resource-route expansion (`include_resource_routes`); route-origin filtering (`documentation.sources.include_framework_routes` / `documentation.options.include_extensions`, now read by the reflect generator); and merging of hand-authored custom OpenAPI JSON fragments placed at the TOP LEVEL of `docs/json-definitions/` (via `DocGenerator::generateFromDocJson`, still run). The `json-definitions/{routes,extensions}/` subdirectories — which held the *comment generator's per-file output* — are intentionally NOT merged (re-merging that stale machine output would resurrect routes the reflect generator now derives live); the list-merge helpers `DocGenerator::generateFromExtensionFiles`/`generateFromRouteFiles` remain available but are no longer invoked by the pipeline. The `@*` route docblocks in `routes/*.php` are now inert (no longer parsed) but harmless. Operators who set `API_DOCS_GENERATOR` should remove it; the value is ignored.

### Upgrade Notes

- The comment-based OpenAPI generator has been removed.
- `reflect` is now the only OpenAPI generator.
- `documentation.generator` and `API_DOCS_GENERATOR` are no longer supported.
- Route `@route`, `@summary`, `@requestBody`, `@response`, and related docblock annotations are no longer read.
- Use typed DTOs, `#[ApiOperation]`, `#[QueryParam]`, `#[ApiRequestBody]`, and `#[ApiResponse]` for OpenAPI documentation.

## [1.56.0] - 2026-06-13 — Rastaban

> **Theme: Security hardening pass (continued).** The second wave of the June 2026 security review — queue/scheduler payload signing, SSRF-safe HTTP with validated-DNS pinning, unified sensitive-parameter redaction, fail-closed CORS/image defaults, and JWT temporal-claim enforcement. Almost entirely fixes, but several change defaults and add config/env vars — see **Upgrade Notes** — so this ships as a minor. Staying in 1.x per the pre-public policy.

### Added
- **`docs/SECURITY_NOTES.md` — accepted security trade-offs and known limitations.** Records the residual limitations reviewed and accepted during the June 2026 hardening pass (log-redaction scope, SSRF filter-flag fringe ranges, JWT clock strictness, signing/scan boundaries, etc.) with rationale and the work item that would close each, plus the operator checklist of config-dependent protections (`APP_KEY`, `TRUSTED_PROXIES`, CORS origins).

### Fixed
- **Security: shared authentication guards are reset at request end.**
  `AuthenticationGuard` cached the first resolved user for the lifetime of the
  shared container instance, which is unsafe in long-running runtimes. The guard
  now exposes `reset()`, and the request lifecycle clears it alongside the
  token/session request caches so a reused worker resolves the next request's
  identity instead of reusing the previous user.
- **Security: ORM terminal query-builder methods now apply global scopes before proxying.**
  `Database\ORM\Builder::__call()` previously delegated terminal methods such as
  `paginate()` and `max()` straight to the underlying query builder without
  `applyScopes()`, bypassing model global scopes including tenancy's fail-closed tenant
  scope. Scoped terminal methods now apply global scopes before delegation.
- **Security: extension provider register/boot failures fail loud outside production.**
  `ExtensionManager` still logs provider `register()` / `boot()` failures, but now
  rethrows them when the active environment is not `production`; production keeps the
  previous log-and-continue posture. This prevents load-bearing providers from silently
  missing enforcement hooks during development and test runs.
- **SchemaBuilder alter-index operations now work on existing tables.** `alterTable(...)->index()` no longer validates new indexes against only the columns declared inside the alteration callback, so adding an index to an existing column works; `dropIndex()` now flushes the generated drop statement instead of returning success while leaving the index in place, and a tolerated missing-index drop no longer leaves failed SQL queued for the next schema operation.
- **Security: the `rate_limit:attempts,window` middleware string form now enforces its parameters.** `EnhancedRateLimiterMiddleware::handle()` accepted `...$params` but ignored them — limits came only from `Route::getRateLimitConfig()` (the `->rateLimit()` builder / `#[RateLimit]` attribute), so every route registered as `'rate_limit:5,60'` (including the framework's own auth, blobs, and health routes) silently fell back to tier/global defaults instead of the stated per-route limit. The params are now parsed as `attempts,windowSeconds` (window defaults to 60) and applied when the route carries no rate limit config; builder/attribute config still takes precedence, and non-numeric or non-positive params keep the previous default-limits behavior.
- **Security: `ImageSecurityValidator` defaults are fail-closed.** With no `image.security` config present (e.g. the `glueful/media` extension not installed, or its config not yet merged), the validator defaulted to `allowed_domains: ['*']` and `disable_external_urls: false` — an empty config meant "fetch images from anywhere". The defaults are now an empty allow-list with external URLs disabled, matching the media extension's fail-closed posture; remote image fetching is opt-in everywhere.
- **Safe HTTP fetches can opt into private-network targets, and webhook batches are concurrent again.** `Client::safeRequest()`/`safeFetch()` accept an `allow_private_hosts` option that skips the private/reserved-range rejection while keeping the scheme allowlist, DNS resolution, and IP pinning; `HealthCheckService` uses it by default (health endpoints are operator-configured and commonly internal — pass `allow_private_hosts => false` per service to restore the strict posture). New `Client::safeRequestAsync()` validates and IP-pins a URL up front, never follows redirects, and returns the async response; `WebhookDeliveryService::deliverBatchWebhooks()` uses it so batch deliveries run concurrently again (lost when the batch path moved to sequential `safeRequest()` calls) while an unsafe URL still fails only its own entry. Webhook redirect responses now count as failed deliveries instead of being followed.
- **Security: sensitive-parameter redaction is unified in `Glueful\Support\SensitiveParamRedactor`.** Request/response logging, exception reporting (`Http\Exceptions\Handler`), authentication access logs, and the admin security-violation listener (which previously logged raw `request_uri`) now share one redactor, so the pattern lists can no longer drift apart. The unified list is the union of the prior copies plus broader coverage: exact names now include `code`, `auth`, `authorization`, and `authorization_code`, and `signature`/`password` match as substrings (catching `x_signature`, `new_password`, `authorization_code`-style names everywhere). The exception handler thereby gains the `password`/`otp`/`pin`-class coverage it was missing.
- **Security: scheduled-job envelopes now bind the row name and cron schedule.** `QueuePayloadSigner::encodeScheduledParameters()` signs `name` and `schedule` alongside the handler class and parameters, and `JobScheduler` verifies them against the row at decode time — so a tampered `scheduled_jobs` row can no longer clone a signed (handler, parameters) pair into another row or reschedule a job (e.g. to every minute) without breaking the HMAC. Envelopes created before the binding existed decode unchanged (the keys can't be stripped from a bound envelope without invalidating the signature); toggling `is_enabled` directly in the table remains outside the signature's scope.
- **Security: legacy rate-limit cache keys no longer expose raw IP identifiers.** CSRF token-generation rate limiting, the older `SecurityManager` limiter, and `CacheHelper::rateLimitKey()` now hash IP/identifier material before building backend cache keys, matching the main API `RateLimitManager` posture.
- **Security: SSRF-safe HTTP fetches now pin validated DNS results and are used for webhooks and health checks.** `Client::safeRequest()` now passes Symfony's `resolve` option for the host/IP pair it validated, reducing DNS-rebinding exposure between validation and connect. Webhook delivery and external health checks now use the safe request path, and `ImageSecurityValidator` now treats uppercase `HTTP://` / `HTTPS://` schemes as external URLs.
- **Security: image variants now validate source bytes before media decoding and preserve `nosniff` on 304s.** `UploadController` now runs the core `ImageSecurityValidator::validateImageFile()` check on the stored source file before handing it to a media processor for resize/variant rendering, rejecting MIME/dimension mismatches before decode. Variant `304 Not Modified` responses now also send `X-Content-Type-Options: nosniff`.
- **Security: authentication access logs now redact sensitive request URI parameters.** `AuthenticationManager::logAccess()` now sanitizes `request_uri` before logging, redacting query values whose names contain `token`, `key`, or `secret`, plus `signature` and OAuth-style `code` parameters.
- **Redis queue retries preserve signed payload validity.** `RedisQueue` now re-signs job hashes whenever it mutates signed fields such as `attempts`, `reservedAt`, or `availableAt` during pop, release, and expired-reservation recovery. Legitimately retried Redis jobs no longer fail payload verification on their second delivery when queue payload signing is enabled.
- **Security: Symfony requests now honor configured trusted proxies.** `RequestProvider` now applies `security.trusted_proxies` / `TRUSTED_PROXIES` before creating the global Symfony request, so `Request::getClientIp()` can resolve the real client behind trusted load balancers instead of collapsing all traffic into the proxy IP.
- **Security: rate-limit cache keys no longer expose raw request dimensions.** IP, user, endpoint path, and custom-pattern rate-limit keys are now hashed before storage so cache backends do not receive raw client IPs, reset-token paths, invite codes, or user identifiers as key material.
- **Security: `serve --open` now shell-quotes the browser URL.** The development server already starts PHP via Symfony Process argv, but the optional browser opener interpolated a host-derived URL into an OS shell command. The generated `open` / `xdg-open` / `start` command now quotes the URL before execution.
- **Security: migration rollback now rejects non-basename history filenames.** Rollback no longer resolves `migrations.migration` values containing path traversal or null bytes against a source directory, preventing a tampered migration-history row from including a PHP file outside the registered migration path.
- **Security: AuthMiddleware fallback extraction now respects the JWT query-token gate.** The direct fallback path no longer accepts `?token=` unless `security.tokens.allow_query_param` is explicitly enabled, matching `TokenManager` and the JWT provider behavior.
- **Security: JWT decoding now requires bounded temporal claims.** `JWTService::decode()` now rejects tokens without an `exp` claim, tokens with expired/non-numeric `exp`, future `nbf`, and future/non-numeric `iat` values. Missing `exp` no longer creates a signature-valid token that never expires.
- **Security: file encryption now uses chunked authenticated streaming and rejects all-zero keys.** `EncryptionService::encryptFile()` / `decryptFile()` no longer buffer whole files into memory for new payloads; file encryption now writes a sodium secretstream envelope and decryption keeps a legacy single-payload fallback for older encrypted files. Key validation now rejects the all-zero 32-byte key instead of accepting any byte string with the right length.
- **Security: permission and role attributes are enforced consistently for inherited and manual routes.** `#[RequiresPermission]` / `#[RequiresRole]` detection now walks parent controller classes, so inherited class-level gates are not dropped. Manually registered handlers carrying these attributes now receive `gate_permissions` during route finalization, matching attribute-loaded routes and avoiding a fail-open route-registration footgun.
- **Security: HTTP client user-supplied fetches can now opt into SSRF-safe URL validation.** Added `Client::safeFetch()` / `safeRequest()` for untrusted URLs: each hop must use `http`/`https`, resolve successfully, and resolve only to public IP space; redirects are followed manually with Symfony auto-redirects disabled so every `Location` is revalidated. `max_redirects` is now passed through for normal requests and defaults to `http.safe_fetch.max_redirects` (3) for safe fetches.
- **Security: image URL validation, upload scanning, and blob serving are hardened.** `ImageSecurityValidator` now resolves external image URL hosts and rejects private/reserved/unresolvable targets instead of relying on incomplete substring checks; it also exposes `validateImageFile()` so callers can enforce finfo-detected MIME and `getimagesize()` dimensions before image decoding. The live `FileUploader::uploadMedia()` path now runs the same extension/MIME/content hazard scan as the legacy upload path before storage. Blob responses from `UploadController` now always send `X-Content-Type-Options: nosniff`, and MIME types outside the safe inline image allowlist (`jpeg/png/gif/webp`) are served with `Content-Disposition: attachment`.
- **Security: exception reporting now redacts sensitive URL parameters in request context.** `Http\Exceptions\Handler` previously logged raw `request.uri` and verbose `request.query_string` values when reporting exceptions, so tokens, API keys, OAuth `code`, signatures, and signed-URL material in the current URL could be persisted by the exception logger. Report contexts now sanitize URI and query-string fields with the same sensitive-name pattern used by request logging (`*token*`, `*key*`, `*secret*`, `signature`, `code`).
- **Security: request/response logging now redacts sensitive URL and form parameters before writing logs.** `RequestResponseLoggingMiddleware` previously logged `uri`, `query_string`, and `Referer` directly, and `log_bodies=true` only scrubbed JSON bodies, so signed URLs, OAuth `code`, `token`/`api_key` query values, and urlencoded form secrets could be persisted verbatim. The middleware now sanitizes request/response/slow/failure URI fields, redacts query and referer parameters by sensitive name pattern (`*token*`, `*key*`, `*secret*`, `signature`, `code`), and parses `application/x-www-form-urlencoded` bodies through the same sanitizer before logging.
- **Security: persisted queue and scheduler payloads are HMAC-signed when an app key is configured.** Database and Redis queue payloads are signed on enqueue and verified before handler resolution/execution; scheduled-job parameters are stored in a signed envelope that also covers the handler class. Tampered payloads now fail before job code runs, and invalid queue rows are treated as terminal failures instead of being allowed to mutate their own retry budget. New config keys under `queue.security.payload_signing` control this behavior (`QUEUE_PAYLOAD_SIGNING`, default on; `QUEUE_REQUIRE_SIGNED_PAYLOADS`, default on). Signing is inert when no `app.key` / `APP_KEY` is configured; deployments with legacy unsigned rows can temporarily set `QUEUE_REQUIRE_SIGNED_PAYLOADS=false` while draining old payloads.
- **Security: queued and scheduled stored handler classes must now opt into the queue contract before instantiation.** `DatabaseJob`, `RedisJob`, and `JobScheduler` previously read a class name from persisted queue / scheduler payloads and instantiated it with only a `class_exists()` check, letting anyone with write access to those backends trigger arbitrary constructors. Handler resolution now goes through `JobHandlerResolver`: the class must implement `JobInterface`, base `Job` subclasses receive their payload/context directly, and other job implementations are resolved through the container when available. `Job::fromArray()` / `unserialize()` also refuse non-queue classes. Plain `handle()` fixtures were updated to real `Job` subclasses so the tests exercise the new gate.
- **Security: remaining native `unserialize()` call sites on cache blobs now route through `SecureSerializer`.** The 1.55.0 gadget gate only covered data passed through `SecureSerializer`; three components read the same attacker-influenceable cache payloads with native `unserialize()` and no allowed-class list, each an object-injection sink: (1) `MemcachedCacheDriver` stored raw values, letting the Memcached extension's internal (ungated) serializer materialize arbitrary objects on read — it now holds a `SecureSerializer::forCache()` and stores only encoded strings (values, multi-get/set, and the emulated sorted sets), mirroring `RedisCacheDriver`; corrupt or disallowed sorted-set payloads read as empty instead of fataling. (2) `Cache\Nodes\FileNode` round-trips values and tag sets through the serializer; a disallowed-class payload now degrades to `null`/`[]` (logged) instead of instantiating. (3) `CacheMaintenanceTask` inspected `storage/cache` files with native `unserialize()` just to read `expires_at` — it now deserializes through the gate, treating unreadable or disallowed payloads as malformed files (eligible for age-based cleanup) rather than executing them. **Behavioral note:** Memcached entries written by older versions that the extension stored in its native serialized form are passed through unchanged when non-string; raw legacy *string* values that aren't valid serialized data now throw on read instead of being returned verbatim — flush the cache when upgrading a Memcached-backed deployment.
- **Security: `SessionStore::getByAccessToken()` no longer resolves a session from unverified token claims.** Its DB fallback read the `sid`/`ver` claims via `JWTService::getPayloadWithoutValidation()` (a plain base64 decode -- no signature check, despite that method's own "never use for authentication" warning), so a token with a forged signature but a known/guessed session id resolved a real active session. Consumers that treat the resolved session as identity -- `AdminPermissionMiddleware::getUserUuidFromToken()` and `PermissionManager::getUserUuidFromToken()` only fall through to the verifying path when the lookup returns null -- would then trust an attacker-chosen `user_uuid`. The lookup now resolves claims via `JWTService::decode()` (full signature **and** expiry verification) and fails closed on a bad signature, expired token, or unavailable JWT key; `matchesSessionClaims()` now receives the verified claims instead of re-decoding unvalidated ones. Reachability was limited (`AuthMiddleware` verifies the token before these run), but identity resolution must never trust an unverified claim. (`TokenManager`'s remaining `getPayloadWithoutValidation()` uses are deny-only revocation checks, not identity resolution.)
- **Security: the standalone CORS handler (`Glueful\Http\Cors`) no longer defaults open.** Four related fixes: (1) when no origins were configured the constructor forced `['*']`, making the no-config production default allow every cross-origin caller -- it now fails closed to `[]` (deny all; wildcard requires an explicit `'*'` / `allow_all_origins`, and development stays permissive via config/cors.php's env-driven `'*'`). (2) It read `supports_credentials` from the cors config, but config/cors.php defines `allow_credentials` -- so the configured `false` was ignored and the fallback (`security.cors.supports_credentials`, which was `true`) enabled credentials anyway; both keys are now honored (`allow_credentials` first) and the unconfigured default is **disabled**. (3) `Access-Control-Allow-Credentials` is never emitted when the allowed origins contain `'*'` -- the handler reflects the request Origin, so wildcard + credentials would let any website make credentialed requests; enforced at emit time so no config or fluent-mutation order can re-enable the combination. (4) Responses that reflect the Origin now send `Vary: Origin`, so a shared cache cannot serve one origin's CORS response to another. config/security.php's `cors.supports_credentials` default also changed from hardcoded `true` to `(bool) env('CORS_SUPPORTS_CREDENTIALS', false)`, matching config/cors.php. **Behavioral note:** apps using `new Cors()` with no origin config now deny cross-origin requests instead of allowing all -- set `CORS_ALLOWED_ORIGINS` (or use the factories); apps relying on the accidental credentials default must set `CORS_SUPPORTS_CREDENTIALS=true`. (The Router's built-in CORS path already had the guard and `Vary: Origin`; this fixes the standalone handler.)
- **Pooled-connection session reset no longer drops per-connection init (regression in 1.55.0's pool cleanup).** The `DISCARD ALL` (PostgreSQL) / `RESET CONNECTION` (MySQL) issued on `ConnectionPool::release()` also wipes the pool's own per-connection setup -- the PostgreSQL `search_path` and MySQL's `MYSQL_ATTR_INIT_COMMAND` (`sql_mode='STRICT_ALL_TABLES'`) -- which were only applied at PDO creation. A reused connection therefore ran against the default schema (PostgreSQL with a custom `DB_PGSQL_SCHEMA`) or without strict mode (MySQL default sql_mode -> silent data truncation). `resetSession()` now reapplies the session init (re-`SET search_path` / replay of the init command) after a successful reset; if the reapply fails the connection is marked unhealthy and retired instead of being pooled in a wrong-schema/non-strict state. Connection creation routes through the same init helper so the two paths cannot drift.

### Upgrade Notes
- **CORS now fails closed.** The standalone `Glueful\Http\Cors` handler no longer defaults to allowing all origins, and `CORS_SUPPORTS_CREDENTIALS` now defaults to `false` (previously effectively `true`). Apps relying on the old open/credentialed defaults must set `CORS_ALLOWED_ORIGINS` and, if required, `CORS_SUPPORTS_CREDENTIALS=true`. The wildcard-origin + credentials combination is now refused at emit time regardless of config.
- **Remote image fetching is opt-in.** With no `image.security` config present, `ImageSecurityValidator` now defaults to an empty allow-list with external URLs disabled. Configure `image.security.allowed_domains` (or install/configure `glueful/media`) to fetch remote images.
- **Queue & scheduler payloads are HMAC-signed by default.** New keys `QUEUE_PAYLOAD_SIGNING` (default `true`) and `QUEUE_REQUIRE_SIGNED_PAYLOADS` (default `true`) gate signing/verification; signing is inert without an `APP_KEY`. Deployments draining legacy unsigned rows can temporarily set `QUEUE_REQUIRE_SIGNED_PAYLOADS=false`. Stored queue/scheduler handler classes must now implement the queue contract (`JobInterface`) to be instantiated.
- **Memcached cache format changed.** Memcached now stores `SecureSerializer`-encoded strings; raw legacy *string* values that aren't valid serialized data now throw on read — flush the cache when upgrading a Memcached-backed deployment.
- **JWT temporal claims are required.** Tokens without `exp` (or with expired/non-numeric `exp`, future `nbf`, or future/non-numeric `iat`) are now rejected. A token minted without an expiry no longer validates.
- **Trusted proxies are honored.** Set `TRUSTED_PROXIES` (comma-separated) so `Request::getClientIp()` resolves the real client behind load balancers; otherwise client IPs collapse to the proxy address. New optional `http.safe_fetch.max_redirects` (default `3`) bounds SSRF-safe fetch redirects. No migrations this release.

## [1.55.0] - 2026-06-11 — Peacock

> **Theme: Security & correctness hardening.** A focused pass over the framework's security-sensitive surfaces (routing/permissions, auth, storage paths, the query write-path, deserialization, and the container/extension boundary). Most items are bug fixes, but several change behavior or defaults -- see **Upgrade Notes** -- and one (range UPDATE/DELETE predicates) is a new capability, so this ships as a minor. Staying in 1.x per the pre-public policy.

### Added
- **Range predicates on UPDATE/DELETE.** Two predicates on the same column now both apply on writes -- `->where('id','>',1)->where('id','<',3)->update([...])` / `->delete()` updates/deletes only the in-range rows. Previously the write-path condition reparser keyed conditions by column name, so the second predicate silently overwrote the first (the range collapsed to a single bound, affecting more rows than intended). Repeated columns are now folded into a `__multi` list that the update/delete builders emit AND-joined, preserving binding order. (SELECT was always correct; this only affected UPDATE/DELETE.)

### Fixed
- **Security: route permission attributes are now actually enforced (`handler_meta` was never populated; the gate was never auto-attached).** Two defects made `#[RequiresPermission]` / `#[RequiresRole]` fail open: (1) `GateAttributeMiddleware` (the `gate_permissions` alias) reads the matched handler's attributes from the `handler_meta` request attribute, but nothing ever set it -- so even when the middleware ran it passed every request through; and (2) unlike `#[RequireScope]` (which auto-attaches `require_scope`), nothing auto-attached `gate_permissions` for the permission/role attributes, so the middleware never ran at all unless the developer added it by hand. An authenticated user therefore cleared permission-gated routes regardless of grants (`PermissionManager::can()` itself was always fail-closed; it was simply never invoked). The Router now derives `handler_meta` after route match (supports `[Class::class, 'method']`, `Class::method` string, and invokable-class handlers) and sets it before the middleware pipeline runs; `AttributeRouteLoader` now auto-attaches `gate_permissions` whenever `#[RequiresPermission]`/`#[RequiresRole]` is present on the method **or the handler class** (so class-level annotations guard every route in the controller). Regression tests prove deny -> 403 end-to-end and the auto-attach for method- and class-level attributes. **Behavioral note:** routes annotated with permission attributes now genuinely enforce -- apps using such routes (including `glueful/users`' admin surfaces) without a permission provider bound will now receive 403s instead of silent allows. Bind a provider (e.g. `glueful/aegis`) or grant the required permissions.
- **Security: signed URLs fail closed when no signing secret is configured.** `SignedUrl::resolveSecretKey()` fell back to a hardcoded constant (`'glueful-default-signing-key'`) when neither `uploads.signed_urls.secret`/`app.key` (config) nor `SIGNED_URL_SECRET`/`APP_KEY` (env) was set. Since signed URLs gate private blob access, a misconfigured deployment used a publicly known HMAC key -- letting anyone forge `expires`+`signature` for any blob. Construction now throws instead of signing or validating with an insecure default.
- **Security: `FlysystemStorage::storeContent()` now routes writes through PathGuard.** The string-content write path called `disk()->write()` directly, bypassing the traversal / absolute-path / null-byte validation that `store()` (and the rest of `StorageManager`) applies -- so a user-influenced destination could escape the configured prefix. Flysystem's own normalizer rejects `..` for all adapters, but **absolute paths** (e.g. `/etc/evil`) it silently relativizes; on cloud drivers that is a real prefix-escape. Added a PathGuard-validated `StorageManager::put(path, contents, disk)` (the missing string-content primitive, alongside `putStream`/`putJson`) and routed `storeContent()` through it, restoring the "every write routes through PathGuard" invariant regardless of adapter behavior.
- **Security: `#[RequireScope]` no longer passes for non-scope-bearing (e.g. JWT) requests.** The middleware read granted scopes from the `api_key_scopes` request attribute, which only the API-key provider sets. A request without that attribute (e.g. JWT-authenticated) produced an empty scope set, and the "empty scopes = unrestricted key" rule then satisfied any `#[RequireScope]` -- so any authenticated user cleared a scoped route. It now distinguishes the attribute being **absent** (deny -- not scope-bearing auth) from **present-but-empty** (an unrestricted API key, still allowed).
- **Security: removed the unverified-JWT claims fallback.** `AuthToRequestAttributesMiddleware::extractJwtClaims()` had a fallback that base64-decoded the JWT payload with no signature verification; those claims feed the gate's `ScopeVoter`. It was latent (guarded by an always-true `class_exists`) but a forge-the-scope primitive one edit away -- removed entirely; claims now come only from the signature-verifying `JWTService::decode()`.
- **Security: API key via `?api_key=` query string is now off by default.** Query strings leak into access logs, proxies, browser history, and `Referer`. The query-param key source is gated behind `security.api_keys.allow_query_param` (default false), mirroring the JWT `allow_query_param` gate; the `X-API-Key` header is unaffected.
- **Security: operator/identifier allow-listing on raw-interpolated query surfaces.** Operators that are interpolated directly into SQL (not bound) are now validated against a fixed allow-list (`Glueful\Database\Query\SqlOperators`): JOIN operator + join type (`JoinClause`), `HAVING` operator (`QueryModifiers`), and the ORM `has()`/`whereHas()` count comparison (`ORM\Builder`). JSON paths in `whereJsonContains()` are validated against a conservative path grammar before interpolation, and `wrapIdentifier()` now doubles embedded quote characters (MySQL backtick / PostgreSQL double-quote) so an identifier cannot terminate its own wrapping. These are developer-facing methods (safe under documented use); the guards harden against an app forwarding request input into them.
- **Security: `SecureSerializer` namespace auto-allow no longer covers gadget-shaped classes.** The `unserialize` allow-list auto-trusted any class under `Glueful\Models\*` / `\DTOs\*` / `\Entities\*` / `\Extensions\*\Models|DTOs\*`. There is no live gadget today, but any such class that later gained a `__wakeup`/`__destruct`/`__unserialize` would silently become a cache/queue deserialization gadget. The auto-allow now excludes any class declaring one of those magic methods (it must be explicitly allow-listed instead); plain data classes are unaffected.
- **Security: optional fail-closed CSRF token-generation rate limiter.** The limiter fell open (allowed) whenever its cache was absent or errored. That default is preserved (a cache outage should not lock out all token generation), but a stricter posture can now opt into fail-closed (deny) via `security.csrf.rate_limit_fail_closed`.
- **Container hardening: extension load failures no longer fail silently.** A provider whose `services()`/`defs()`/`tags()` threw was caught and `error_log`'d, then the **entire provider** was dropped and boot continued -- so a misconfigured extension vanished with no signal (e.g. an entitlement checker silently replaced by core's allow-all default). Now, outside production a load failure is **rethrown** (wrapped, naming the provider + phase) so it surfaces at boot; in production it is recorded (`ContainerFactory::failedProviders()`, for `extensions:diagnose` / health checks) and logged at WARNING, but boot continues so one broken extension cannot take the app down. Mirrors the existing `ServiceProvider::loadRoutesFrom()` posture.
- **Container hardening: non-instantiable service bindings are rejected at load time.** A DSL `services()` entry whose id is an interface or abstract class with no `class`/`factory`/`autowire` was accepted and only fataled with "Cannot instantiate interface" at first resolution -- possibly in production, on a cold path (this bug class bit several first-party extensions during development). `DefaultServicesLoader` now rejects it at load, naming the id, with guidance to bind a concrete class or factory. (Also surfaces the inverted-`alias` footgun -- `Interface => ['alias' => Concrete]` -- which left the interface bound to `new Interface()`.)
- **Container hardening (minor): clearer container internals.** The `'alias'` DSL direction is now documented inline on `DefaultServicesLoader::collectAliases()` (`Id => ['alias' => X]` makes `X` resolve to `Id`, not the reverse -- the footgun behind the bricked extensions); the framework-reserved service ids are consolidated into a single `ContainerFactory::RESERVED_KEYS` (exposed via `reservedKeys()`) with a `pinReservedDefinitions()` helper instead of three scattered statements; a production container-compilation failure now logs at WARNING before falling back to the runtime container (previously a silent degrade to uncompiled); and the empty-tag behavior (`$c->get('some.tag')` throws `NotFoundException` when no service contributed to a tag) is documented so consumers of optional extension tags `has()`-check.
- **`FlysystemStorage::exists()` / `delete()` route through PathGuard.** Like the `storeContent()` fix, these passed raw paths straight to the disk adapter; they now go through new PathGuard-validated `StorageManager::fileExists()` / `delete()`, so a traversal/absolute path resolves to "does not exist" / "nothing deleted" rather than probing or deleting an unvalidated path.
- **Router reflection cache no longer breaks on object handlers.** `Router::getReflection()` built its cache key by string-concatenating the handler, which threw "Object could not be converted to string" for an `[object, method]` handler. The key now derives the class name from the object (matching the `handler_meta` fix). Edge case (such handlers don't survive route caching), but no longer a latent fatal.

### Security notes
- **Signed URLs are host-agnostic -- use a per-environment signing secret.** `SignedUrl` HMACs the path + query only (not the host), so a signature is valid on any host sharing the secret. Documented (in `SignedUrl` and `config/uploads.php`) that deployments must use a distinct `uploads.signed_urls.secret` / `SIGNED_URL_SECRET` / `APP_KEY` per environment; reusing one `APP_KEY` across staging/prod enables cross-environment replay.
- **Data integrity: wrong-row UPDATE/DELETE from a duplicate-column WHERE.** See the range-predicate item under Added -- the silent predicate collapse could delete/update more rows than the query specified; it now applies both predicates.
- **Data integrity: soft-delete column cache is no longer shared across connections.** The "does this table have a `deleted_at` column?" cache was process-static and keyed by table name alone, so two connections to different databases (e.g. multiple tenants) that share a table name poisoned each other's soft-vs-hard-delete decision -- causing irreversible hard-deletes of would-be-soft rows, soft-deleted rows leaking into reads, or a "no such column" error. The cache key is now namespaced per `Connection` instance (and includes the configured `deleted_at` column), so connections cannot poison each other while a single connection still amortizes the schema lookup across its queries.
- **Data integrity: pooled connections are cleaned before reuse.** `ConnectionPool::release()` now rolls back any transaction left open on the underlying PDO (checking the raw PDO, since direct use bypasses the wrapper's tracked flag) and clears per-session state (`DISCARD ALL` on PostgreSQL, `RESET CONNECTION` on MySQL; no-op on SQLite/unknown, disabled gracefully if unsupported) before returning the connection to the pool. Previously a borrower that left a transaction open could have its uncommitted write committed by the next borrower, or leak uncommitted/cross-tenant rows. A connection that cannot be cleaned is retired rather than reused. (Connection pooling is opt-in via `DB_POOLING_ENABLED`, default off.)

### Upgrade Notes

Most changes are backward-compatible bug fixes. The following can change behavior for an existing app -- review them before upgrading:

- **`#[RequiresPermission]` / `#[RequiresRole]` now actually enforce.** These attributes were silently unenforced; routes annotated with them now require the permission/role. **A route annotated with a permission attribute but running without a permission provider bound will now return 403 instead of allowing the request.** Bind a provider (e.g. `glueful/aegis`), grant the required permissions, or remove the attribute from routes that should be open. This includes `glueful/users`' admin surfaces. (`#[RequireScope]` was already auto-attached and is unaffected by this change, but see the next item.)
- **`#[RequireScope]` now denies requests that carry no API-key scopes.** A scoped route reached by a non-API-key request (e.g. JWT) previously passed (absent scopes were treated as an unrestricted key); it now denies. If you intend JWT users to clear scoped routes, gate those routes differently (scopes are an API-key concept).
- **API key via `?api_key=` query string is now OFF by default.** If your clients authenticate with the key in the query string, either move them to the `X-API-Key` header (recommended) or set `security.api_keys.allow_query_param = true`. The header path is unchanged.
- **Signed URLs fail closed without a secret.** If neither `uploads.signed_urls.secret` / `SIGNED_URL_SECRET` nor `app.key` / `APP_KEY` is configured, generating or validating a signed URL now throws instead of using a hardcoded default key. Configure a signing secret (use a **distinct** value per environment -- signatures are host-agnostic).
- **Extensions fail loud at boot outside production.** A provider whose `services()`/`defs()`/`tags()` throws is now rethrown (naming the provider) outside production, and a DSL service bound to a bare interface/abstract is rejected at load. In production these are logged at WARNING and recorded in `ContainerFactory::failedProviders()` and boot continues. If you have an extension that was silently failing to register, it will now surface -- fix the binding (a non-instantiable id needs `['class' => Concrete::class]` or a factory).
- **New config keys (both optional, secure defaults):** `security.api_keys.allow_query_param` (default `false`) and `security.csrf.rate_limit_fail_closed` (default `false`). No new env vars; no migrations.

## [1.54.0] - 2026-06-10 — Okab

> **Theme: Real extension seams — overridable container defaults, the entitlement contract, and a storage provider registry.** A coordinated release in three movements: (1) a **container-precedence fix** that makes every "core default + extension override" seam actually overridable (extension definitions previously lost silently to core bindings); (2) the **`Glueful\Entitlements` core seam** — a contract-only extension point for commercial capability gates, consumed by the forthcoming `glueful/subscriptions`; and (3) a **storage driver registry** with the `s3`/`gcs`/`azure` factories **extracted to first-party provider packs** (breaking — lean core, same playbook as 1.52). Staying in 1.x per the pre-public breaking-changes policy — see **Upgrade Notes**.

### Breaking Changes
- **Core ships only the `local`/`memory` storage drivers.** The `s3`, `gcs`, and `azure` driver factories (and the embedded S3 presign logic) have been removed from core and extracted to first-party packs. `glueful/storage-s3` ships alongside this release (it also covers **R2 / MinIO / Spaces / Wasabi** via presets); `glueful/storage-gcs` and `glueful/storage-azure` follow shortly. A disk using one of those drivers now fails fast with `UnsupportedStorageDriverException` naming the package to install (e.g. `composer require glueful/storage-s3`). The `s3` stub disk in `config/storage.php` is now commented out (core's default config only declares disks core can create). **Upgrade:** after updating the framework, `composer require glueful/storage-s3` (or the gcs/azure pack once published) for whichever driver your app uses. Apps on `local`/`memory` only are unaffected.

### Added
- **Entitlement seam (`Glueful\Entitlements`).** New core extension point: `EntitlementCheckerInterface` (`allows()` / `limit()`, explicit tenant uuid) with an absent-allow `NullEntitlementChecker` default bound in `CoreProvider`. Lets extensions and app code gate commercial capabilities without depending on any specific subscriptions package. Core ships the contract only -- no consumer, no tenant/plan awareness. `glueful/subscriptions` provides the real checker. (Override of the default relies on the container precedence fix in the same release.)
- **Storage driver registry + provider seam.** New `Glueful\Storage\Contracts\StorageDriverFactoryInterface` (driver identity, construction, `available()`, `features()`), `StorageDriverRegistryInterface` (+ `StorageDriverRegistry::withBuiltIns()`), and optional capability contracts `NativeSignedUrlProviderInterface` / `StorageHealthCheckInterface`. `StorageManager` now resolves every disk through the registry (last-registered-wins per driver), accepts a nullable registry (defaults to built-ins -- `new StorageManager($config, $pathGuard)` is unchanged), drives `putStream()` through `features()['supports_atomic_move']` (default true), and exposes the registry via `drivers()`. Extensions register factories tagged `storage.driver_factory`; `StorageProvider` collects them after the `local`/`memory` built-ins and reverses the tagged iterator so higher tag priority wins same-driver collisions. `FlysystemStorage` delegates writes to `StorageManager::putStream()` and resolves native signed URLs via `NativeSignedUrlProviderInterface` (falling back to the app URL on `null` or provider errors).
- **`storage:test [disk]` command.** Read-only by default (reports driver registration, adapter `available()`, and a non-mutating liveness probe via the health-check capability); `--write` opts into a write/read/delete smoke test. Never prints secrets.
- **Optional `native_url` in the blob API.** Additive, default-off, per-disk, visibility-scoped (`config('uploads.native_urls')`): `public` blobs may serve a direct provider URL; `private` blobs only with a bounded TTL. The app-signed `/blobs/{uuid}` URL stays the always-available, access-controlled path.

### Fixed
- **Container precedence: extension definitions now override core defaults.** `ContainerFactory` merged extension service definitions with `+=`, which kept the core binding on key collision and silently dropped extension overrides -- making core default bindings (`UserProviderInterface -> NullUserProvider`, and every "core default + extension override" seam) un-overridable through the normal provider path. Now merged with `array_replace` (extension-over-core); `ApplicationContext` is re-pinned post-merge so a framework-managed key cannot be clobbered. Within-extension precedence is unchanged.
- **Blob uploads now persist the actual effective storage disk.** `FileUploader` now prefers its explicit `storageDriver` when recording `blobs.storage_type`, so per-request or manually constructed uploaders no longer store the configured `uploads.disk` when the file was written to a different disk.

### Upgrade Notes
- **Cloud storage drivers need their provider pack.** If any disk uses `driver: s3` (including R2/MinIO/Spaces/Wasabi setups), `composer require glueful/storage-s3` after updating — its presets cover the S3-compatible providers. `gcs`/`azure` users should hold this upgrade until `glueful/storage-gcs` / `glueful/storage-azure` publish (following shortly). Apps on `local`/`memory` need nothing.
- **Refresh the command manifest on deploy.** This release adds `storage:test`; a `storage/cache/glueful_commands_manifest.php` generated before the upgrade will not know it. Run `php glueful commands:cache` as part of the deploy (`cache:clear` does **not** refresh the command manifest).
- **Regenerate the precompiled container on deploy.** The extension-over-core precedence fix only takes effect once the compiled container artifact is rebuilt — a container compiled before 1.54.0 still encodes the old (core-wins) merge. Run `php glueful di:container:compile --force` (or delete the cached `glueful_compiled_container.php` artifact) as part of the deploy.
- **Extension authors: your container definitions now actually override core defaults.** Binding the same service id as a core provider previously lost silently; it now wins (last-layer-wins). This is what makes `UserProviderInterface`, `EntitlementCheckerInterface`, the storage factories, and every other "core default + extension override" seam real. Audit any extension that unintentionally reuses a core service id.
- **Optional env:** `UPLOADS_NATIVE_MAX_PRIVATE_TTL` (default `900`) caps the TTL of native provider URLs for `private` blobs. The whole `native_url` feature is **default-off** per disk — no action unless you opt a disk in via `uploads.native_urls.disks`.
- No core migrations; no required env changes.

## [1.53.0] - 2026-06-08 — Nunki

### Added
- **Pre-execution query interceptors (generic DB seam).** `Glueful\Database\Execution\QueryExecutor::addQueryInterceptor()` / `addQueryInterceptorCallback()` / `clearQueryInterceptors()` register **chainable** hooks (implementing `Glueful\Database\Execution\QueryInterceptorInterface`) that run in `executeStatement()` **before** a statement is prepared/executed; throwing from a hook **prevents** the query. All registered interceptors run in registration order (no last-writer-wins). Unlike the existing post-execution query log/event (observation only), this can *veto* a query — a general extension point for query-level enforcement: access/scope guards, read-only modes, SQL allow/deny policies, audit vetoes, and row-level multi-tenancy. No-op when none are registered (zero behavior change on a plain install).
- **`Connection::table()` decorator hooks (generic DB seam).** `Glueful\Database\Connection::addTableHook()` / `clearTableHooks()` register **chainable** decorators applied to the `QueryBuilder` returned by `Connection::table()`, each receiving `(QueryBuilder $qb, string $table, Connection $conn)` and running in registration order. A general seam for auto-applying scopes/conditions/columns to *raw* query-builder access keyed by table (e.g. raw-level soft-deletes, org/tenant scoping, environment filtering). No-op when none are registered. *(Both seams land first as the prerequisite for the forthcoming `glueful/tenancy` extension, but are intentionally generic core extension points.)*

### Fixed
- **`SecureSerializer` namespace-wildcard allowlist is now functional (queue job deserialization).** Wildcard allowlist entries such as `'Glueful\Queue\Jobs\*'` (seeded by `SecureSerializer::forQueue()`) were previously treated as literal class-name strings, never as patterns: the application gate (`validateSerializedClasses()`/`isClassAllowed()`) only did exact matching, so a real `Glueful\Queue\Jobs\Foo` was **wrongly rejected**, and the native gate passed the literal `'…\*'` string straight into `unserialize(..., ['allowed_classes' => …])`, which PHP cannot satisfy (yielding a `ValueError` — or, with the older code path, an `__PHP_Incomplete_Class`). This broke worker-side `Job::unserialize()` for the very job classes `forQueue()` was meant to permit. `isClassAllowed()` now honors prefix-wildcard entries (a trailing `\*`/`*` is a namespace prefix matched via `str_starts_with`) while keeping exact-match and the safe framework/extension prefixes; the native `unserialize` call now receives a **concrete, validated** allow list resolved from the actual class tokens in the blob (wildcards are never passed to `allowed_classes`, and it never falls back to `true`), so native protection is unchanged and disallowed classes still throw `InvalidArgumentException`.
- **`SecureSerializer` now validates `C:` (Serializable) classes.** Serialized-class extraction previously matched only `O:NN:"Class"` tokens; `C:NN:"Class"` (PHP `Serializable`) tokens were neither extracted nor allowlist-checked. Both forms are now extracted and subjected to the same `isClassAllowed()` enforcement (and included when resolving the concrete native allow list).
- **Table-qualified WHERE columns now work on `UPDATE`/`DELETE` (not just `SELECT`).** `WhereClause::getConditionsArray()` parses the built WHERE SQL back into `column => value` pairs that `QueryValidator::validateUpdate()`/`validateDelete()` check and the update/delete builders rebuild from. For a driver-wrapped **qualified** identifier (e.g. `` `t`.`col` `` / `"t"."col"`), a single outer `trim()` left the wrap characters around the table separator intact, so after splitting on `.` the bare column still carried a stray quote (e.g. `"col`). The column validator's SQL-injection check then rejected that quote, throwing `InvalidArgumentException` **before the write ran** — so `->where('t.col', $v)->update([...])` / `->delete()` always failed (an unqualified `->where('col', $v)` worked, since it has no separator). The last dotted part is now re-stripped of wrap characters in all four parse branches (basic / null / raw-null / raw-comparison), yielding a clean unqualified column for both validation and the rebuilt WHERE. SELECT was unaffected (it validates the column when added, before wrapping). *(Surfaced while building `glueful/tenancy`: a global scope that ANDed a qualified `tenant_uuid` predicate made every scoped bulk update/delete — including the owning tenant's own — throw.)*
- **`Connection::class` now resolves from the container (the `db()` helper works out of the box).** `CoreProvider` registered the connection only under the string id `'database'` and aliased `QueryBuilder::class` / `SchemaBuilderInterface::class` to it, but **not** `Glueful\Database\Connection::class` — so the documented accessors `db($ctx)` and `app($ctx, Connection::class)` (both of which resolve the concrete class id) threw `Service 'Glueful\Database\Connection' not found` in a real app. Added the missing alias: `Connection::class` now resolves to the same shared `'database'` instance (mirroring the sibling `QueryBuilder`/`SchemaBuilder` aliases), no re-instantiation. *(Surfaced when a `glueful/tenancy` console command called `db($ctx)` in a real api-skeleton; in-memory test harnesses had bound `Connection::class` themselves, masking the gap.)*

---

## [1.52.0] - 2026-06-07 — Mizar

> **Theme: Lean core — four subsystems extracted to optional extensions.** A coordinated breaking release that moves **Archive**, **CDN / edge-cache**, **queue operations** (supervision / autoscaling / worker-metrics), and **rich media** (image processing / thumbnails / metadata) out of framework core into standalone `glueful/*` extensions, each behind a narrow core seam core consumes only if bound. A plain core install boots, serves uploads, runs a lean single-worker `queue:work`, and caches responses with **zero** of these subsystems' heavy dependencies present (no `intervention/image`, `james-heinrich/getid3`, and no GD/Imagick required). Every subsystem is restored with a single `composer require`. Staying in 1.x per the pre-public breaking-changes policy — see **Upgrade Notes** and `UPGRADE.md` for full per-subsystem migration guidance.

### Breaking Changes
- **CDN / edge-cache subsystem extracted to the `glueful/cdn` extension.** Edge purging and edge cache-control headers now require `composer require glueful/cdn` (auto-discovered via `extra.glueful`). The duplicated edge/CDN code was removed from core: `Glueful\Cache\EdgeCacheService` (→ `Glueful\Extensions\Cdn\EdgeCachePurger`, which now implements the retained core contract `Glueful\Cache\Contracts\EdgeCacheInterface`); `Glueful\Cache\CDN\CDNAdapterInterface` and `Glueful\Cache\CDN\AbstractCDNAdapter` (→ `Glueful\Extensions\Cdn\Adapters\*`); the `cache:purge` console command (`Glueful\Console\Commands\Cache\PurgeCommand`); and the dead `Glueful\Helpers\CDNAdapterManager` trait. The `EdgeCacheService` container binding was removed — core still binds `EdgeCacheInterface` to the no-op `Glueful\Cache\NullEdgeCache`, so response caching keeps working (it still emits surrogate keys) and resolving the interface always succeeds. The `cache.edge` config block was removed; its settings move to the extension's `cdn` config key (the `EDGE_CACHE_*` env vars are now read only by the extension). Without the extension, `php glueful cache:purge` is absent and edge purges/headers are silent no-ops. See `UPGRADE.md`.
- **Archive subsystem extracted to the `glueful/archive` extension.** All archive code and schema were removed from core: `src/Services/Archive` (service, `ArchiveServiceInterface`, `ArchiveHealthChecker`, DTOs, and `ServiceProvider/ArchiveProvider`), the `archive:manage` console command (`src/Console/Commands/Archive`), `migrations/archive`, `config/archive.php`, and the `archive` capability (the `capabilities.archive` / `ARCHIVE_DATABASE_SCHEMA` gate). The `ArchiveProvider` is no longer registered in the container. Apps that use archiving must now `composer require glueful/archive` (auto-discovered via `extra.glueful`) and migrate imports `Glueful\Services\Archive\*` → `Glueful\Extensions\Archive\*`. See `UPGRADE.md`. Intentional fix carried into the extension: a configured `archive.storage.path` now actually takes effect — under core, the dead `archive.config` / `storage_path` config keys plus a missing `ApplicationContext` meant the configured storage path was silently never applied.
- **Queue ops (supervised fleets / autoscaling / worker metrics) command surface extracted to the `glueful/queue-ops` extension** *(part 1 of a staged breaking series — config relocates in a follow-up commit)*. Plain `php glueful queue:work` is now a **single lean worker**: the old `queue:work` sub-actions (`work` (multi/manager mode), `spawn`, `scale`, `status`, `stop`, `restart`, `health`) and the `queue:autoscale` command are **removed/absent** — invoking them is a generic command-not-found / unknown-argument error, with **no stub** printing an actionable message. The deleted core classes moved to the extension: `Glueful\Queue\Monitoring\WorkerMonitor` → `Glueful\Extensions\QueueOps\Monitoring\WorkerMonitor`; `Glueful\Queue\Process\*` (`ProcessManager`, `ProcessFactory`, `WorkerProcess`, `AutoScaler`, `ScheduledScaler`, `ResourceMonitor`, `StreamingMonitor`) → `Glueful\Extensions\QueueOps\Process\*`; `Glueful\Console\Commands\Queue\AutoScaleCommand` → the extension. Core retains the lean worker plus the `Glueful\Queue\Contracts\WorkerMonitorInterface` seam bound by default to the no-op `Glueful\Queue\Monitoring\NullWorkerMonitor`, so `queue:work` and `QueueMaintenance` keep working on a plain checkout. Supervised fleets, autoscaling, and worker/job metrics now require `composer require glueful/queue-ops` (auto-discovered via `extra.glueful`), which restores `queue:supervise` (supervisor + leaf workers) and `queue:autoscale`. Additive (already shipped this cycle, no action needed): new `queue:work --once` / `--connection=` flags, and `WorkerOptions` `max-jobs` / `max-runtime` now treat `0` as unlimited; `ServeCommand` still shells `queue:work --sleep=3` (now one lean worker). **Note:** this is **part 1 of a staged breaking series** — the ops **config keys** (`queue.workers.{process,auto_scaling,resource_limits,resource_thresholds,supervisor}` and per-queue `workers` / `max_workers` / `auto_scale`) relocate to the extension's `queue_ops.*` in a follow-up commit. See `UPGRADE.md`.
- **Queue ops config relocated from core `config/queue.php` to the `glueful/queue-ops` extension (`queue_ops.*`)** *(part 2, final, of the staged breaking series — commands removed in part 1)*. The worker-management blocks `queue.workers.{process,auto_scaling,resource_limits,resource_thresholds,supervisor}` and the per-queue ops keys `queue.workers.queues.<name>.{workers,max_workers,auto_scale}` were **removed from core** and now live under `queue_ops.*` in the extension (provided via the extension's `config/queue_ops.php` + `mergeConfig`). Read remappings: `config('queue.workers.process.*')` → `config('queue_ops.process.*')`, `…auto_scaling` → `queue_ops.auto_scaling`, `…resource_limits` → `queue_ops.resource_limits`, `…resource_thresholds` → `queue_ops.resource_thresholds`, `…supervisor` → `queue_ops.supervisor`, and `config('queue.workers.queues.<name>.workers|max_workers|auto_scale')` → `config('queue_ops.queues.<name>.*')`. **Stays in core:** per-queue `priority` / `memory_limit` / `timeout` / `max_jobs`, `queue.workers.performance.*` (read by the lean `QueueWorker`), and `queue.monitoring.*`. The feeding env vars are **unchanged** (e.g. `QUEUE_PROCESS_ENABLED`, `QUEUE_AUTO_SCALING`, `CRITICAL_QUEUE_WORKERS`, `QUEUE_MEMORY_WARNING`) — they are simply read by `glueful/queue-ops` now, so no `.env` changes are required. See `UPGRADE.md`.
- **Rich media (image processing, thumbnail generation, media metadata) extracted to the `glueful/media` extension.** The two heavy deps `intervention/image` and `james-heinrich/getid3` were **removed from core** and now ship with the extension. The moved classes (namespace map): `Glueful\Services\ImageProcessor` → `Glueful\Extensions\Media\ImageProcessor`; `Glueful\Services\ImageProcessorInterface` → `Glueful\Extensions\Media\Contracts\ImageProcessorInterface`; `Glueful\Uploader\ThumbnailGenerator` → `Glueful\Extensions\Media\ThumbnailGenerator`; `Glueful\Uploader\MediaMetadataExtractor` → `Glueful\Extensions\Media\MediaMetadataExtractor`. **`Glueful\Uploader\MediaMetadata` is unchanged and stays in core.** The global `image()` helper is now **extension-provided** — on a plain core install it is **undefined** (function-not-found, not a stub). `FileUploader::getThumbnailGenerator()` / `getMetadataExtractor()` were removed. `IMAGE_*` env vars and `config/image.php` are now **extension-owned**; the `UPLOADS_THUMBNAILS` / `UPLOADS_IMAGE_PROCESSING` / `THUMBNAIL_*` config keys **stay in core** (`config/uploads.php` / `config/filesystem.php`) but are **inert** (media-gated no-ops) until `glueful/media` is installed. Without the extension: `uploadMedia()` returns `thumb_url: null` plus a type-only `MediaMetadata`, and the blob-resize endpoint serves the **original** image (returning `415` only when an explicit format conversion is requested). Restore full rich-media support with `composer require glueful/media` (auto-discovered via `extra.glueful`). See `UPGRADE.md`.

### Upgrade Notes
- **Restore any extracted subsystem with one `composer require`** (each auto-discovers via `extra.glueful`); enable it in the app's `config/extensions.php` if your app gates extensions there:
  - `composer require glueful/archive` — archiving + the `archive:manage` command + the `ARCHIVE_DATABASE_SCHEMA` gate (run `php glueful migrate:run`).
  - `composer require glueful/cdn` — edge purging + cache-control headers + `cache:purge`; move any `cache.edge` overrides to the extension's `cdn` config.
  - `composer require glueful/queue-ops` — `queue:supervise` (supervisor + leaf workers) + `queue:autoscale` + worker/job metrics; the `queue.workers.*` ops blocks move to `queue_ops.*` (same env vars, no `.env` changes).
  - `composer require glueful/media` — image processing / thumbnails / metadata + the `image()` helper; republishes `config/image.php`.
- **Refresh the production command manifest on deploy.** This release removes the core `archive:manage`, `cache:purge`, and `queue:autoscale` commands; a `storage/cache/glueful_commands_manifest.php` generated before the upgrade still references them and breaks CLI boot. Run `php glueful commands:cache --clear` as part of the deploy — `php glueful cache:clear` does **not** clear the command manifest. (See `UPGRADE.md` → *Command cache*.)
- **No-extension behavior is graceful, not fatal** (the seams are bound to no-op/defaults): response caching still emits surrogate keys (`NullEdgeCache`); `queue:work` runs as one lean worker; `uploadMedia()` returns `thumb_url: null` + type-only `MediaMetadata` and the blob-resize endpoint serves the original (415 only on explicit format conversion); archiving is simply unavailable. The removed `image()` helper and `queue:autoscale`/`queue:work` sub-actions are *absent* (function/command-not-found), not error-printing stubs.
- **Queue ops is a two-stage breaking move** (within this release): the commands/classes and the `queue.workers.*` ops config both relocate to `glueful/queue-ops`. Core keeps per-queue `priority`/`memory_limit`/`timeout`/`max_jobs`, `queue.workers.performance.*`, and `queue.monitoring.*`. The additive `queue:work --once` / `--connection=` flags and `WorkerOptions` `0 = unlimited` ship in core regardless.
- No new framework env vars; no core migrations. The four extensions own their own schema/config. Full namespace maps and per-subsystem steps are in `UPGRADE.md`.

---

## [1.51.0] - 2026-06-06 — Larawag

> **Theme: Notification subsystem refinement.** A five-part overhaul of core notifications — a real in-app `database` channel with dispatch-time channel validation; optional, safe persistence (`NOTIFICATIONS_DATABASE_STORE=false`); an injectable async-queue seam; structured channel results (`NotificationResult`/`RichNotificationChannel`); and extension-driven channel registration. Mostly additive, with two deliberate breaking changes in channel registration/dispatch — see **Upgrade Notes**.

### Added
- **Core `database` notification channel.** `Glueful\Notifications\Channels\DatabaseChannel` is registered by default in `NotificationsProvider`, so the framework's default `['database']` channel resolves end-to-end instead of failing as `channel_not_found`. It is an in-app *acknowledge* channel — it performs no writes of its own (the notification and its delivery records are owned by `NotificationService`); its availability tracks the `notifications` persistence capability, so it reports unavailable (and never success) when persistence is off. Part 1 of the notification-subsystem refinement (see `docs/superpowers/plans/2026-06-06-notification-subsystem-refinement.md`).
- **Extension-driven notification channel registration.** Channels and `NotificationExtension` hooks now register through an extension's `ServiceProvider::boot()` via new `registerNotificationChannel()` / `registerNotificationExtension()` helpers, into the shared container `ChannelManager`/dispatcher — one registration path, no per-job glue. `ChannelManager::registerChannel()` is idempotent for the same class and throws `ChannelAlreadyRegisteredException` when a *different* class claims a registered name; `replaceChannel()` overrides intentionally. Part 5 (final) of the notification-subsystem refinement.
- **Structured notification channel results (`NotificationResult` + `RichNotificationChannel`).** Channels may now opt into a richer `sendNotification(): NotificationResult` (provider message id, error code/message, retryability, latency) via the new `RichNotificationChannel` interface; the dispatcher prefers it and falls back to adapting legacy `send(): bool` results, so `NotificationChannel::send()` is unchanged. Success/failure now surface `provider_message_id` / `reason` + `message` per channel. Also fixes `SendNotification` parsing a failed non-email send against the wrong channel (`parseEmailResult` → channel-correct `parse()`). Additive; no API breaks. Part 4 of the notification-subsystem refinement.
- **Injectable notification queue dispatch.** New `NotificationQueueDispatcherInterface` (default `QueueManagerNotificationDispatcher`) abstracts async dispatch; `NotificationService` accepts an optional dispatcher and delegates to it instead of constructing a `QueueManager` inline (the inline construction is kept as a fallback when none is injected). Keeps queueing optional and unit-testable — `send()` never requires a queue. Additive; no API breaks. Part 3 of the notification-subsystem refinement.
- **Notification persistence is now optional and safe (`NOTIFICATIONS_DATABASE_STORE=false`).** New `NotificationStoreInterface` abstracts the store; `NotificationRepository` implements it (so existing callers are unaffected), and a `NullNotificationStore` is bound instead when the `notifications` capability is off. The null store degrades explicitly: reads return empty/null/zero; transient writes (`save`, delivery records) no-op; durability-implying operations (`savePreference`, `markAllAsRead`, `deleteOldNotifications`, scheduling, `dispatchStoredNotification`, retries) throw `NotificationPersistenceDisabledException` instead of hitting a gated table or silently losing state. `NotificationService` gains `getStore()`; `getRepository()` is retained (throws when persistence is disabled). Part 2 of the notification-subsystem refinement.

### Changed
- **(Breaking) Notification channel registry rename + context-required dispatch.** `ChannelManager::getAvailableChannels()` → `getRegisteredChannelNames()` (and new `getActiveChannelNames()`), with all framework call sites updated and **no aliases**. Notification jobs/commands/tasks (`DispatchNotificationChannels`, `SendNotification`, `ProcessRetriesCommand`, `NotificationRetryTask`) now resolve the shared container dispatcher and **require an `ApplicationContext`** — throwing `NotificationContextRequiredException` instead of building ad-hoc managers or hardcoding the `EmailNotification` provider. The retry config key moved from the `emailnotification` namespace to channel-agnostic `notifications.retry`. (Extension packages register their own channels via `boot()`; async email auto-wires once the extension migrates to that path.) See **Upgrade Notes**.
- **Notification channel validation moved from construction to dispatch.** `NotificationService` no longer rejects `default_channels` against a hardcoded `['email','sms','database','slack','webhook','push']` list at construction; channel names are now only normalized structurally (trimmed, de-duplicated, non-empty — **case preserved**). Unknown channels are surfaced at dispatch via the dispatcher's existing `channel_not_found` / `channel_unavailable`, giving a single source of truth (the `ChannelManager` registry) and letting custom channels work without core changes. No env vars, no migrations, no API breaks.
- **Notification services depend on the store seam, not a concrete repository.** `NotificationService` and `NotificationRetryService` now type-hint `NotificationStoreInterface` (widened from `NotificationRepository` — compat-preserving since the repo implements it). The background dispatch/retry entry points (`NotificationRetryTask`, `NotificationRetryJob`, `DispatchNotificationChannels`, `ProcessRetriesCommand`) resolve the capability-aware store from the container instead of hardcoding `new NotificationRepository()`, so they honor `NOTIFICATIONS_DATABASE_STORE`. The shipped capability default stays `true`; no API breaks.

### Upgrade Notes
- **`ChannelManager` channel-name methods were renamed (no aliases).** Replace `getAvailableChannels()` with `getRegisteredChannelNames()`; for only the currently-available channels' names, use the new `getActiveChannelNames()`. `getActiveChannels()` (returning channel objects) is unchanged.
- **Notification jobs/commands now require an `ApplicationContext`.** `DispatchNotificationChannels`, `SendNotification`, `ProcessRetriesCommand`, and `NotificationRetryTask` resolve the shared container dispatcher and throw `NotificationContextRequiredException` if constructed without a context — they no longer build ad-hoc managers. Ensure these run with a booted application context (the queue worker and console kernel already provide one).
- **The framework no longer hardcodes the `EmailNotification` provider.** Channel packages must register their channel/hooks from their `ServiceProvider::boot()` via the new `registerNotificationChannel()` / `registerNotificationExtension()` helpers. Until a given channel extension adopts this, its channel won't auto-wire into the shared dispatcher used by the async jobs. (Most apps need no change; this only affects custom or not-yet-migrated channel packages.)
- **Retry config key:** if you set notification retry options under the `emailnotification` config namespace, move them to the channel-agnostic `notifications.retry` key (the service falls back to its built-in defaults otherwise).
- No new env vars, no migrations. The `notifications` capability default stays `true`.

---

## [1.50.2] - 2026-06-05 — Kochab

> **Theme: `@queryParam` route-doc tag.** Route docblocks can now document query parameters with an editor-clean `@queryParam name:type="…"` tag that the OpenAPI generator actually parses — avoiding the IDE/Intelephense false positives (P1133) caused by overloading the reserved `@param` tag — and a latent doc-gen bug that dropped path params from any route which *also* declared a parameter is fixed. Framework-only — no env vars, no migrations, no API breaks. The api-skeleton `^1.50.1` constraint already permits 1.50.2.

### Added
- **`@queryParam` route doc tag.** `CommentsDocGenerator` now parses `@queryParam <name>:<type>="description" [{required}]` in route docblocks, emitting an `in: query` OpenAPI parameter. It's an editor-clean alternative to the positional `@param <name> query <type> <bool> "desc"` form — the reserved `@param` tag makes IDEs/Intelephense mis-read the location/type tokens as undefined PHPDoc types (P1133). The legacy `@param` form still parses unchanged.

### Fixed
- **Route path parameters are no longer dropped when a query parameter is also documented.** `CommentsDocGenerator` previously auto-derived `{name}` path params from the URL *only* when no parameters were documented at all, so a route declaring a query param plus a `{id}` in its path silently lost the path param from its OpenAPI spec. Path params are now always derived from the URL and merged with documented params (de-duplicated by name; an explicit path-param docblock still wins). Pinned by `tests/Unit/Support/Documentation/CommentsDocGeneratorParamTest.php`.

### Changed
- **`routes/resource.php` migrated to `@queryParam`.** The `/data/{table}` list endpoint's `page`/`limit`/`sort`/`order` query parameters now use the `@queryParam` tag (so they actually appear in the generated OpenAPI — the previous `@parameter` tag was never parsed), and the redundant `@parameter` path-param docblocks were removed (path params auto-derive from the route URL). No runtime change.

---

## [1.50.1] - 2026-06-05 — Kochab

> **Theme: Two silent no-op extension points, fixed.** `ServiceProvider::mergeConfig()` now actually applies an extension's config defaults (it delegated to a service that was never registered), and `LoginResponseBuildingEvent` listeners can now actually modify the login response (the shaper discarded their changes). Framework-only — no new env vars, no migrations, no API breaks. The existing api-skeleton `^1.50.0` constraint already permits 1.50.1.

### Fixed
- **`ServiceProvider::mergeConfig()` now actually merges extension config defaults.** It delegated to a `config.manager` container service that was never registered, so the call was a **silent no-op** for every extension — an extension's `config/*.php` defaults never reached `config()` unless the *app* shipped its own copy (affected `glueful/aegis`, `conversa`, `email-notification`, `entrada`, `meilisearch`, `notiva`, `payvia`, `runiva`). `mergeConfig()` now delegates to the new `ApplicationContext::mergeConfigDefaults()`, which merges defaults **under** framework/app/env config files (file/app values still win) and persists across `clearConfigCache()`. Extension config defaults now apply as authored. Pinned by `tests/Unit/ConfigDefaultsMergeTest.php`. **Behavior note:** enabled extensions that previously ran on empty/hardcoded fallbacks will now receive their declared config defaults.
- **`LoginResponseBuildingEvent` listeners now actually affect the login response.** `LoginResponseShaper::shape()` dispatched the event (whose documented purpose is to let listeners add fields to the response `user`/body via `setResponse()`/`mergeResponse()`) but then returned the original `$session`, discarding any mutations — the extension point was a silent no-op. The shaper now reads `$event->getResponse()` back before returning, so a registered listener can add fields (e.g. organization/department context) to the login response. Pinned by `tests/Unit/Auth/LoginResponseShaperTest.php`.

### Upgrade Notes
- **`composer update glueful/framework` is sufficient** — no env vars, no migrations, no API changes; the api-skeleton `^1.50.0` constraint already permits 1.50.1.
- **Behavioral note (config defaults).** If your app enables first-party extensions (`glueful/aegis`, `conversa`, `email-notification`, `entrada`, `meilisearch`, `notiva`, `payvia`, `runiva`), their shipped `config/*.php` defaults now **actually apply** — previously `mergeConfig()` was a silent no-op, so those subsystems ran on empty/hardcoded fallbacks. Your own `config/*.php` still overrides them (app values win). Review those extensions' defaults if you relied on the prior behavior.

---

## [1.50.0] - 2026-06-04 — Kochab

> **Theme: Provider-agnostic identity & core-owned schema.** The concrete user store is extracted to the first-party `glueful/users` extension behind `UserProviderInterface`/`UserIdentity`, leaving a lean, swappable core that's safe-by-default. The framework now **owns the schema for its own subsystems** — the auth security spine plus DB-backed platform capabilities (queue, scheduler, notifications, metrics, locks, uploads, archive) — as first-class, config-gated, source-tracked migrations, replacing lazy runtime DDL. Also: a declarative permission catalog with drift/sync tooling, ordered package-scoped migrations, and column-aware soft-delete. **Breaking (pre-release):** apps must enable a user store — see the Removed section and `docs/IDENTITY.md`.

### Added
- **Declarative permission catalog.** Service providers (framework core, app, extensions) declare permissions/roles via `Permission`/`Role` builder DTOs and the optional `ServiceProvider::permissions()`/`roles()` hooks. A fail-fast `ExtensionManager::aggregatePermissionCatalog()` pass aggregates them into a shared `PermissionRegistry` (collision + dangling-grant validation), runnable idempotently via `PermissionRegistry::reset()`.
- `RegistryRoleVoter` so declared roles enforce in the no-provider fallback path; shared `RoleKey` canonicalization used by both enforcement and (future) drift tooling.
- `PermissionCatalogSyncInterface` + `SyncResult` so a provider can persist the catalog; `permissions:sync` CLI command (self-aggregating, deterministic, idempotent).

- **Permission catalog visibility.** `permissions:list` (declared catalog grouped by category) and `permissions:diff` (drift between declared, enforced via route-attribute scanning, and persisted/managed — for permissions *and* roles, with unmanaged/hand-created rows reported informationally and never pruned). `permissions:sync --prune` removes stale managed permissions and roles, capability-guarded and failing loudly if the provider can't prune.
- `PermissionRegistry` introspection (`sourceOf`, `permissionSlugs`, `roleSlugs`, `permissionsByCategory`), `PermissionAttributeScanner`, and two opt-in capability interfaces — `CatalogPruneInterface`, `RoleCatalogSyncInterface` — so prune/role support is additive and never breaks existing providers.
- **Permission ergonomics.** Service providers can declare Gate voters and resource policies via `ServiceProvider::voters()`/`policies()` (registered onto the shared `Gate`/`PolicyRegistry` at boot). Testing helpers `actingWithPermissions()`/`actingWithRoles()` on `Glueful\Testing\TestCase` plus a reusable `Glueful\Testing\InMemoryPermissionProvider` (user-scoped) make authorization trivially testable.

- **Ordered, package-scoped migrations.** `MigrationPriority` tiers (`FOUNDATION`/`IDENTITY`/`DEFAULT`/`DEPENDENT`) and `ServiceProvider::loadMigrationsFrom($dir, $priority, $source)` let a foundational extension's migrations run before app/dependent ones. Pending migrations sort by `(priority, basename)`, and the `migrations` version table gains a `source` column so applied-state is tracked per package — two packages can ship the same filename without conflating, and rollback resolves/deletes by `(source, migration)`.
- **Identity seam (provider-agnostic).** A canonical, `final`, immutable `UserIdentity` (identity facts + open claims bag with typed `roles()`/`scopes()` + immutable `with*()`), a `UserProviderInterface` (lookup + credential verification) and `IdentityClaimsProviderInterface` (post-auth enrichment), a fail-closed `NullUserProvider` default binding, and an `IdentityResolver` that applies the account-status gate and folds registered claims providers (collected via the `identity.claims_provider` container tag) additively while re-pinning identity facts (a claims provider can change what a user can do, never who they are).
- **Core-owned security-spine schema.** The framework now ships its own foundation migrations for `auth_sessions`, `auth_refresh_tokens`, and `api_keys` — the tables its session/token/API-key code (`SessionStore`, `TokenManager`, `RefreshTokenStore`, `ApiKeyService`) reads/writes. They are auto-registered via a shared `MigrationManager` container factory at `FOUNDATION` priority (source `glueful/framework`), applied through the runner (not lazy runtime DDL). Principal references (`*.user_uuid`) are indexed UUIDs with no cross-package FK; the only retained FK is intra-core `auth_refresh_tokens.session_uuid → auth_sessions`.
- **`TwoFactorServiceInterface`** so an extension (e.g. `glueful/users`) can provide 2FA behind a core contract; `AuthController` resolves it optionally and skips 2FA entirely when no implementation is registered.
- **Core-owned platform-capability migrations.** The DB schema for core subsystems whose code lives in the framework — `blobs` (uploads), `queue_*`, `scheduled_jobs`/`job_executions`, the notification tables (incl. the previously runtime-only `notification_retry_queue`), `archive_*`, `locks`, and the API-metrics tables (`api_metrics`, `api_metrics_daily`, `api_rate_limits`) — now ships as first-class **core** migrations under `framework/migrations/<capability>/`, registered **conditionally on config** under per-capability sources (`glueful/framework:uploads|queue|scheduler|notifications|archive|locks|metrics`). Auth stays unconditional under `glueful/framework`. The factory registers explicit leaf subdirs only (the migration finder recurses), and the pending-migration sort gained a `source` tiebreaker (`priority, basename, source`) for deterministic ordering across same-named files. Explicit gates live in a single new `config/capabilities.php` (`scheduler`, `notifications`, `metrics` default on; `archive` opt-in/off); `locks`/`queue`/`uploads` derive from their own existing config (`lock.default`/`queue.default` driver, `uploads.enabled`) to avoid a second source of truth.

### Changed
- Attribute enforcement (`#[RequiresPermission]`/`#[RequiresRole]`) now routes through `PermissionManager::can()` (single enforcement entry point) instead of `Gate::decide()` directly; `GateAttributeMiddleware` is a thin adapter with a `'system'` resource default. `PermissionManager` gains `clearProvider()`.
- **Soft-delete is column-aware on writes.** `QueryBuilder::delete()` now soft-deletes only when soft-delete is enabled *and* the table has a `deleted_at` column (via `SoftDeleteHandler::appliesTo()`), mirroring the existing column-aware read path; tables without `deleted_at` get a real `DELETE` instead of an erroring/no-op `UPDATE`.
- **`AuthenticatedUser` removed; `UserIdentity` is the one runtime identity.** `RequestUserContext` and the controller user accessors now expose `UserIdentity` (method accessors `uuid()`/`email()`/`roles()`…), replacing the retired `AuthenticatedUser` (property accessors).
- **`api_keys.user_id` → `user_uuid`.** The column (and `ApiKey` model field, `ApiKeyService` create/rotate input, provider lookup) is renamed to match the identity-schema convention; it stays an indexed UUID with no FK (external principal id). The generic `user_id` *request attribute* (read by `SessionContext`) is unchanged. `RevokeTokensCommand` was rewritten onto `SessionStore::revoke()` (it referenced session token columns and `TokenManager` methods that no longer exist).

- **No runtime DDL for queue/scheduler/notifications/metrics.** `DatabaseQueue::ensureQueueTables()`, `JobScheduler::ensureTablesExist()`, `NotificationRetryService::ensureRetryQueueTableExists()`, and `ApiMetricsService::ensureTablesExist()` are removed — these subsystems no longer create tables lazily at request time; their schema is owned by the core capability migrations above (run `php glueful migrate:run`). `ApiMetricsService`'s now-unused `SchemaBuilderInterface` constructor dependency was dropped.

### Removed
- **The concrete user store is no longer in framework core.** `Glueful\Models\User`, `Glueful\Repository\UserRepository`, the in-core `UserProvider`, `Security\EmailVerification`, `TwoFactor\TwoFactorService`, `TwoFactorController`, and the account/2FA/password-reset CLI commands were extracted to the first-party **`glueful/users`** extension. Core keeps the security spine (session/token mechanics, providers, `ChallengeTokenIssuer`/`JtiBlocklist`, auth middleware) and depends only on the `UserProviderInterface`/`TwoFactorServiceInterface` contracts. No core file references `UserRepository` or `Glueful\Models\User`.

> **BREAKING (pre-release).** Applications must enable a user store — install + enable **`glueful/users`** (the api-skeleton does so by default). Without one, core binds the fail-closed `NullUserProvider` and authentication is disabled by design. The skeleton no longer ships `users`/`profiles`/`auth_sessions`/`auth_refresh_tokens`/`api_keys` migrations: `users`/`profiles` come from `glueful/users`, the rest are core foundation migrations.

---

## [1.49.1] - 2026-06-01 — Jishui

> **Theme: Reserved-word column names.** A focused bug fix: column names that are SQL reserved words (`from`, `order`, `group`, `key`, `values`, …) are now accepted by `QueryValidator` — they were always quoted by the query builders anyway, so the rejection blocked valid SQL. Framework-only; no API breaks, no env vars, no migrations.

### Fixed
- **`QueryValidator` no longer rejects reserved SQL words used as column names.** In strict mode, `validateColumnName()` previously threw `Column name '<x>' is a reserved SQL keyword` for columns like `from`, `order`, `group`, `key`, or `values` — even though the query builders always emit column identifiers through the driver's `wrapIdentifier()` (`` `from` `` / `"from"`), which is valid SQL. The reserved-word check is removed for *column* names (the SQL-injection character check remains the guard); reserved-word checks for unquoted table/schema/alias names are unchanged. This also resolves a latent inconsistency where `to` was accepted only because `TO` happened to be absent from the keyword list.

---

## [1.49.0] - 2026-06-01 — Jishui

> **Theme: HTTP Auth, WhatsApp Plumbing & Dependency Hardening.** `Http\Client` now forwards per-request `auth_basic`; the notification queue learns the `whatsapp` type; image processing moves to Intervention Image v4; and all known dependency advisories are patched. No framework API breaks, no new env vars, no migrations; PHP 8.3 floor preserved.

### Added
- **`Http\Client` now passes `auth_basic` through to Symfony HttpClient.** Per-request HTTP Basic auth (`$client->post($url, ['auth_basic' => [$user, $pass], 'form_params' => [...]])`) previously had no effect — `Client::transformOptions()` mapped `headers/query/json/form_params/body` but silently dropped `auth_basic`. It is now forwarded natively, so callers no longer need to hand-build an `Authorization: Basic …` header.
- **`whatsapp` is now a supported `SendNotification` queue type.** Added to `SendNotification::SUPPORTED_TYPES` (with a matching timeout arm) so phone-messaging extensions registering a `whatsapp` notification channel can be delivered asynchronously through the framework's notification job. Additive; existing types are unchanged.

### Changed
- **Upgraded to Intervention Image v4** (`intervention/image: ^4.1`, was `^3.11`). `ImageProcessor` was ported to the v4 API — `read()`→`decode()`, `create()`→`createImage()->fill()`, `place()`→`insert()`, `flop()`/`flip()`→`flip(Direction::HORIZONTAL|VERTICAL)`, and `save()` now passes `quality` as a named option. Public `ImageProcessor`/`image()` API is unchanged.
- **Refreshed in-range dependencies** to their latest patch/minor: `league/flysystem` (+ `-local`, dev `-memory`), `james-heinrich/getid3`, `phpdocumentor/reflection-docblock`.
- **Pinned `symfony/event-dispatcher` and `symfony/string` to `^7.4`** so a transitive `composer update` can't pull the Symfony 8.x (PHP 8.4-only) lines and silently raise the PHP floor.

### Security
- **Patched all known dependency advisories** (within the existing `^7.4` / `^10.5` constraints): updated the Symfony components to `7.4.x` patch releases — fixing HIGH-severity email header / SMTP-command injection in `symfony/mailer`/`symfony/mime` (CVE-2026-45067/45070), `symfony/http-foundation` (CVE-2026-48736), and `symfony/polyfill-intl-idn` — and `phpunit/phpunit` to `10.5.63` (unsafe deserialization in code coverage, dev-only). `composer audit` is now clean. Symfony stays on the 7.x line (PHP 8.3 floor preserved).

### Upgrade Notes
- **`composer update` is sufficient** for the framework itself — no API changes, env vars, or migrations.
- **Intervention Image is now `^4`.** If your application code depends on `intervention/image` directly (not just via the framework's `ImageProcessor`/`image()` helper, which is unchanged), move it to the v4 API — see the [v4 upgrade guide](https://image.intervention.io/v4). Apps that only use Glueful's image facade need no changes.

## [1.48.0] - 2026-05-31 — Imai

> **Theme: Router Verb Completeness.** `PATCH` and `OPTIONS` become first-class routing verbs (they were previously unreachable through the public API), explicit `OPTIONS` routes now win over the automatic CORS preflight responder, and the route-precedence model is documented and pinned with tests. Purely additive — no breaking changes, no new env vars, no migrations.

### Added
- **`PATCH` and `OPTIONS` are now first-class HTTP verbs in the router.** New `$router->patch()` / `$router->options()` shortcuts and `#[Patch]` / `#[Options]` attributes, and the `#[Route(methods: [...])]` array form now accepts `PATCH`, `OPTIONS` and `HEAD` (previously it threw `InvalidArgumentException` for anything but GET/POST/PUT/DELETE). `PATCH` and `OPTIONS` were previously unreachable through the public routing API.
- **Explicit `OPTIONS` routes take precedence over automatic CORS preflight.** Dispatch still answers `OPTIONS` automatically (204 + `Allow`) when no `OPTIONS` route is registered for the path, but a route registered via `$router->options(...)` / `#[Options]` now runs its own handler instead of being shadowed.

### Documentation
- Documented the route-cache **closure limitation** (closure handlers are never cached; the router skips/discards the cache for them and resolves them live) and the expanded HTTP-method surface in `docs/content/2.essentials/1.routing.md`.
- Documented the **route-precedence model** (static beats dynamic; literal first segment beats a parameter first segment; within a first-segment group, registration order wins — register the more specific overlapping pattern first) in `docs/content/6.cookbook/1.routing.md`.

### Tests
- Added `tests/Unit/Routing/RoutePrecedenceTest.php` pinning all three precedence tiers, constraint-based fall-through, single-segment parameter matching, trailing-slash normalization, and method isolation (405 vs match). Corrected a misleading in-code comment in `Router::match()` that claimed a specificity sort the router does not perform.

---

## [1.47.0] - 2026-05-30 — Hadar

> **Theme: Extension System Re-Architecture.** Extension loading is rebuilt around a single mental model — **Composer discovers, one `enabled` list activates, a pure resolver orders and validates.** The four overlapping discovery sources, the multi-key config files, and the live-resolve/lazy-cache dev↔prod parity hazard are gone. Breaking change to `config/extensions.php` and `config/serviceproviders.php`; see `docs/EXTENSIONS_UPGRADE.md`.

### Added
- **Pure `ExtensionResolver`** (`src/Extensions/ExtensionResolver.php`): given Composer candidates + the `enabled` allow-list, it selects, validates (missing provider, missing dependency, framework-version mismatch via `composer/semver`, dependency cycle), and topologically orders providers, returning a `ResolverResult { providers, errors }`. It reads no environment and never throws, so dev and prod resolve identically.
- **`ExtensionCandidate`** value object and **`PackageManifest::getCandidates()`** capturing each installed `glueful-extension`'s provider FQCN and `extra.glueful.requires` (`glueful` constraint + `extensions` dependency list).
- **`ProviderClassResolver`** — the single resolution path (`[app providers] ++ [resolved extensions]`) shared by both `ExtensionManager` and `ContainerFactory`, so there is one implementation, not two that drift.
- **`AppProviderLoader`** — loads the application's own providers from the new single-key `serviceproviders.enabled` (always loaded; not gated by `extensions.enabled`).
- **`ExtensionStateWriter`** — the one safe writer for the `enabled` string list (idempotent add/remove, `--dry-run`/`--backup`); refuses to edit a non-trivial array (conditionals/function calls/`::class`/non-string entries) after stripping comments.
- **`EnabledProviders`** — the single place that reads + normalizes a config `enabled` list (filters non-strings, trims a leading backslash), used by the resolver, `AppProviderLoader`, and every extension CLI command so the list is interpreted identically everywhere.
- **`composer/semver`** added as an explicit framework dependency (used by the resolver for `requires.glueful` matching).
- **`docs/EXTENSIONS_UPGRADE.md`** — old→new config key mapping, install/enable/cache workflow, path-repository instructions, and the behavioral changes.

### Changed
- **`config/extensions.php` and `config/serviceproviders.php` are now single-key** (`enabled` = a flat list of plain string FQCNs, no `::class`). The `only` / `dev_only` / `disabled` / `local_path` / `scan_composer` keys are removed.
- **`extensions:enable` / `extensions:disable` validate before writing** — they dry-resolve the *proposed* list and refuse to write if it would introduce an error (e.g. enabling an extension whose dependency is not enabled, or disabling one another enabled extension depends on), so the config is never left in a broken state. Both edit the `enabled` list via `ExtensionStateWriter` and recompile the cache.
- **`extensions:cache` is strict** — it refuses to write the manifest if resolution reports any error.
- **`extensions:list` shows state** (`enabled ✓` / `available ○` / `enabled-but-missing ⚠`) and **folds in the old `why` command** (the state column is the reason). `extensions:info` shows package, provider, requirements, and state; `extensions:diagnose` surfaces resolver errors, the resolved load order, and (in production) whether the compiled cache is present.
- **Production must run `php glueful extensions:cache`** — boot now fails fast if the compiled manifest is missing in production instead of silently resolving live. Development still resolves live.
- **`create:extension` scaffolds a real Composer package** under `extensions/<slug>/` (type `glueful-extension`, `extra.glueful.provider`, PSR-4 autoload) and registers a Composer **path repository** in the app's `composer.json`. It prints the `composer require` + `extensions:enable` commands rather than running Composer itself.

### Fixed
- **Composer discovery reads `installed.json`, not `installed.php`.** Composer's optimized `installed.php` omits the `extra` field, so reading it for extension discovery found zero candidates (every enabled extension showed as "enabled-but-missing"). `PackageManifest` now prefers `installed.json` (which carries `extra.glueful`), falling back to `installed.php` only when the json is absent.

### Removed
- **`ProviderLocator`** (the 4-source discovery unifier), the local-folder extension scan, and the runtime PSR-4 registration path. **`extensions:why`** (folded into `extensions:list`). Installing an extension no longer auto-loads it — it must be enabled.

### Upgrade Notes
- **Breaking config change (called out per the pre-public minor policy).** Convert `config/extensions.php` and `config/serviceproviders.php` to the single `enabled` string-FQCN list; map old keys per `docs/EXTENSIONS_UPGRADE.md` (`only`→`enabled`, `disabled`→omit, `dev_only`→`enabled` + `require-dev`, `local_path`→Composer path repo, `scan_composer`→removed). Enable extensions explicitly with `php glueful extensions:enable <name>`, and add `php glueful extensions:cache` to your production deploy step.
- **New dependency — run `composer update`.** This release adds `composer/semver` to the framework's `require`; consumers must `composer update glueful/framework` so it lands in their `vendor/` (the resolver fatals at boot without it). Entries in `enabled` must be **plain string FQCNs** (no `::class`); a stray `::class` literal shows as `enabled-but-missing` in `extensions:list`.
- **Version constraint.** `glueful/api-skeleton` is bumped to `^1.47.0`. Because this breaking change ships as a minor, apps pinned to `^1.46.0` will resolve 1.47.0 — review `docs/EXTENSIONS_UPGRADE.md` before updating.

```bash
composer update glueful/framework
php glueful extensions:cache   # required in production
```

---

## [1.46.0] - 2026-05-28 — Gienah

> **Theme: Fluent Query Caching.** `QueryBuilder::cache(ttl, tags)` is now wired through to `QueryCacheService` — the method was previously a silent no-op. Also marks the start of the framework-wide PHPStan level-8 hardening initiative, beginning with the query-binding path.

### Added
- **Fluent query result caching — `QueryBuilder::cache(?int $ttl = null, array $tags = [])`**: The fluent cache method is now wired through `QueryExecutor` to `QueryCacheService` for read queries (`get`/`first`/`count`/`max`). Results are tagged automatically by the tables involved plus any caller-supplied `$tags`, so they can be invalidated targetedly (e.g. `$cache->invalidateTags(['users'])`) in addition to the automatic per-table invalidation. Caching activates per-query when `->cache()` is called (no global toggle required); the executor lazily resolves a cache backend and degrades to uncached execution if none is configured.

### Changed
- **Began framework-wide PHPStan level-8 hardening.** Internal typing fixes in the query-binding path (`ParameterBinder`/`QueryExecutor`) — behavior-preserving. The full level-8 gap (~914 errors across `src/`) is catalogued in `docs/LEVEL8_TYPING_DEBT.md`; the CI gate remains level 6. No user-facing change.

### Fixed
- **`QueryBuilder::cache()` was a no-op**: it set builder-local flags that `get()` never propagated to the executor, so per-query caching and the TTL were silently ignored, and there was no `tags` parameter. The method now actually caches and accepts invalidation tags.

### Upgrade Notes
- **No action required.** `selectRaw`/query-builder behavior is unchanged unless you opt into `->cache(...)`. Framework-only release — no migrations, no env vars, no api-skeleton changes (the existing `^1.45` constraint already permits 1.46).

```bash
composer update glueful/framework
```

---

## [1.45.0] - 2026-05-27 — Fomalhaut

> **Theme: The Second Factor.** Baseline email-PIN two-factor authentication ships in framework core — opt-in, off by default, and byte-for-byte identical on the wire to a normal login once completed. Alongside it: parameterized `selectRaw()` bindings close the last unsafe-by-design gap in the query builder, a new `docs/SECURITY.md` documents the SQL-injection and XSS model, and the admin permission middleware drops a dead MFA-token placeholder.

### Added

- **`QueryBuilder::selectRaw()` parameter bindings**: `selectRaw()` now accepts an optional second argument — `selectRaw(string $expression, array $bindings = []): static` — so dynamic values in a raw SELECT expression can be passed as positional `?` placeholders instead of being string-interpolated. This closes the one unsafe-by-design gap in the SELECT clause (previously `selectRaw()` took only a raw string with no way to bind a value). Bindings are stored on `QueryState` alongside the `RawExpression` they pair with, and `getBindings()` now returns them in true SQL clause order — `SELECT → JOIN → WHERE → HAVING` — so positional placeholders line up. The method is also declared on `QueryBuilderInterface`. Fully backward compatible: existing `selectRaw($expr)` calls pass `[]` and behave exactly as before. Bindings protect dynamic *values* only — not identifiers, operators, directions, function names, or SQL fragments.
- **`docs/SECURITY.md` — SQL injection & XSS guide**: New documentation covering the framework's actual defenses: parameterized queries and identifier validation/quoting (with the raw-method breakdown of which `*Raw()` methods accept bindings), `QueryValidator` strict mode, and the XSS model for a JSON API (responses served as `application/json`, `SecurityHeadersMiddleware`/CSP, `CSRFMiddleware`, and the limits of `strip_tags`-based sanitization). Includes a developer checklist.
- **Core email-PIN two-factor authentication (2FA)**: Baseline 2FA ships in framework core (richer TOTP/WebAuthn/recovery codes remain `glueful/mfa` scope). Opt-in and **off by default** (`TWO_FACTOR_ENABLED=false`) — a fresh install behaves exactly like a pre-2FA framework, and the `/2fa/*` routes are not even registered when off. When enabled, `POST /auth/login` for an enrolled user returns a `challenge_token` and emails a 6-digit PIN (bcrypt-hashed via `Glueful\Security\OTP`, cached under `2fa:pin:{jti}` with a strictly-projected user array — no password hash can leak); the client completes login at `POST /2fa/verify`. New `src/Auth/TwoFactor/` services (`TwoFactorService`, `ChallengeTokenIssuer`, `JtiBlocklist`), `TwoFactorController` (`/2fa/enable|verify|disable`, IP-rate-limited), `2fa:enable|disable|status` CLI commands, and a `config/auth.php` `two_factor` block. `/2fa/verify` re-validates the account (existence, status allowlist, 2FA-still-enabled) before minting a session via `TokenManager::createUserSession`, and writes a **session-scoped** freshness marker so `/2fa/disable` can't be ridden by a stolen token from another session. Requires `glueful/email-notification` (email channel) and the `010_AddTwoFactorEnabledToUsers` migration. See the implementation plan in `docs/superpowers/plans/2026-05-22-core-email-2fa.md`.

### Changed

- **`AuthenticationService::authenticate()` username/password branch split into `verifyCredentials()` + `issueSession()`**: To expose a "verified user, no session yet" state for the 2FA gate, the username/password flow is split — `verifyCredentials()` runs the unchanged find-user + status-allowlist + password-verify + formatting chain (no session), and `issueSession()` calls `TokenManager::createUserSession()`. `authenticate()` keeps its provider short-circuit (token / API-key) verbatim and now falls back to the two new methods for username/password, preserving the public contract for all four flows (JWT, LDAP, SAML, API key). `AuthController::login()` uses the split to insert the 2FA branch and now routes all login responses through the new `LoginResponseShaper` (shared CSRF + login-event shaping), so a 2FA-completed login is on-the-wire identical to a direct login.

- **`AdminPermissionMiddleware::checkMfaAuth()` consolidated on the session MFA handshake**: The `require_mfa` check now reads only the session-based handshake (`mfa_verified` + `mfa_verified_at`), valid for a named `MFA_FRESHNESS_SECONDS` (300s) window, and documents that framework core ships no MFA verifier — the TOTP/SMS/WebAuthn challenge flow belongs to an MFA extension (`glueful/mfa`) or app-level code. Stateless (sessionless) requests cannot satisfy `require_mfa`.

### Removed

- **Dead `validateMfaToken()` / `X-MFA-Token` path in `AdminPermissionMiddleware`**: Removed the `validateMfaToken()` placeholder (which always returned `false`) and the `X-MFA-Token` header branch that fed it. The header path advertised a token-validation capability the framework never implemented.

### Fixed

- **`QueryBuilder::clone()` rendered cloned columns from the original state**: `SelectBuilder::buildSelectClause()` built its column list from the builder's internal state reference rather than the passed `$state`, so a cloned `QueryBuilder` (which reuses the original `SelectBuilder` with a cloned `QueryState`) would render the original's SELECT columns while sourcing bindings from the clone — a latent placeholder/binding mismatch surfaced by the new `selectRaw()` bindings. `buildSelectClause()` now derives the column list from the passed `$state`; behavior is unchanged for non-cloned queries (the sole caller passes its own state). `select()` also now clears any prior `selectRaw()` bindings, since it replaces the column list.
- **`selectRaw()` docblock referenced a non-existent `addBinding()` method**: The previous example showed `->addBinding($ageLimit)`, which does not exist anywhere in the codebase and would not compile. The docblock now documents the real `$bindings` parameter and a stale `@throws` line was removed.

### Upgrade Notes

- **Email 2FA is opt-in and off by default.** With `TWO_FACTOR_ENABLED=false` (the default) there is no behavioral change — the `/2fa/*` routes are not registered, the `two_factor_enabled` column is never read, and `POST /auth/login` responds exactly as before. To enable: (1) run the `010_AddTwoFactorEnabledToUsers` migration (ships in api-skeleton `^1.28.0`), (2) install `glueful/email-notification`, (3) set `TWO_FACTOR_ENABLED=true`, (4) enroll users via `POST /2fa/enable` or `php glueful 2fa:enable <uuid>`.
- **New env vars (all optional).** `TWO_FACTOR_ENABLED` (default `false`) plus tunables `TWO_FACTOR_PIN_LENGTH` (6), `TWO_FACTOR_PIN_TTL` (300), `TWO_FACTOR_CHALLENGE_TTL` (300), `TWO_FACTOR_DISABLE_FRESHNESS` (300), `TWO_FACTOR_TEMPLATE` (`two-factor-pin`). Defaults preserve current behavior.
- **`AdminPermissionMiddleware` dropped the `X-MFA-Token` header path.** The `require_mfa` check now reads only the session handshake (`mfa_verified` + `mfa_verified_at`). The removed header path always returned `false`, so no working flow relied on it.
- **`selectRaw()` bindings are backward compatible.** Existing `selectRaw($expr)` calls are unaffected; the second argument is optional.

```bash
composer update glueful/framework
```

---

## [1.44.0] - 2026-05-22 — Errai

> **Theme: Closing the Trust Gaps.** A focused follow-up to Dabih that reconciles four places where the README, CLI, or public API advertised behavior the code didn't deliver. The 1.43.0 "Production Hardening" release raised the framework's credibility surface, which made the remaining gaps more damaging, not less. This release closes them.

### Added

- **Real tag-aware cache invalidation on the Redis driver**: `RedisCacheDriver::addTags()` and `invalidateTags()` are now backed by Redis SETs (`_gf_tag:{tag}` → set of cache keys), with pipelined `SADD` on association and bulk `DEL` (keys + tag sets) on invalidation. The capability flag (`getCapabilities()['features']['tags']`) is now `true`. This unblocks `QueryCacheService`, `DistributedCacheService`, `ResponseCachingTrait`, and `php glueful cache:clear --tags` — all of which previously called `addTags()`/`invalidateTags()` only to receive a silent `false`.
- **`NON_STRICT_WHITELIST` security finding in `fields:whitelist-check`**: API routes with a configured field whitelist that isn't strict now raise a low-severity finding ("disallowed fields are silently dropped"). Strict whitelists reject disallowed fields with a 4xx; non-strict ones drop them silently, which is the more dangerous default for security-sensitive routes.
- **Real `ArchiveService::restoreFromArchive()` implementation**: Replay rows from a previously-created archive into a target table inside a database transaction. Honors `ArchiveRestoreOptions`: `targetTable` (defaults to the archive's source table), `offset`/`limit` for partial restore, and `conflictResolution` (`skip` records collisions in the result; `overwrite` hard-deletes the existing row to bypass soft-delete and re-inserts). Primary key detection prefers `uuid` then falls back to `id`. The existing `loadArchive()` handles checksum verification, decryption, and decompression — only the row replay was missing.

### Changed

- **`fields:whitelist-check` iterates real routes**: `analyzeWhitelistCompliance()` now reads `Router::getStaticRoutes()` and `Router::getDynamicRoutes()` and inspects each `Route`'s `getFieldsConfig()` for the actual `#[Fields]` attribute data (`allowed` list, `strict` flag). The previous placeholder loop iterated a hardcoded three-entry list (`api.users.index`, `api.posts.show`, `api.admin.users`) regardless of the application's actual routes.
- **`security:report` stripped to sections backed by real introspection**: Removed `analyzeAuthenticationSecurity()`, `getAuditSummary()`, `runVulnerabilityAssessment()`, `gatherSecurityMetrics()` (all returned `rand()` values across 12+ fields), the `sendReportByEmail()` stub (only printed a "would be sent" message), and `assessCompliance()` (returned hardcoded `'Partial'`/`'Enabled'` strings unconnected to any real signal). Removed the `--include-vulnerabilities`, `--include-metrics`, `--email`, and `--days` options (the first two only fed the fake methods; `--email` and `--days` were inert against the remaining real sections). The PDF format was also removed — never implemented. The command now exports HTML/JSON/text reports of the production readiness score, environment configuration, system info, and derived recommendations. For dependency CVE scanning, users are directed to `security:vulnerabilities`.
- **Memcached and File cache drivers document tagging as a deliberate gap**: `'tags' => false` in both drivers now carries an explanatory comment ("Memcached lacks set primitives" / "use Redis driver for tag invalidation") instead of the misleading "Not implemented yet" TODO. `addTags()`/`invalidateTags()` docblocks point callers at `getCapabilities()['features']['tags']` for branching.
- **README cache claim narrowed to reality**: The cache line in `README.md` now reads "Multi-driver support (Redis/Memcached/File) with distributed caching; tag-based invalidation on the Redis driver" instead of the previous unqualified "with tagging" — accurate for the driver matrix that actually ships.
- **`ArchiveService::validateTable()` handles SQLite's empty-result behavior**: PRAGMA-style introspection returns an empty column list for missing tables instead of throwing, so the previous `try/catch` was a false positive. The method now treats an empty result as "table not found" — required for `restoreFromArchive()` to return a useful error when the target schema isn't present.

### Removed

- **Fabricated telemetry in `security:report`**: Per the Changed section, the four `rand()`-driven sections (authentication, audit_summary, vulnerabilities, metrics) are gone, as is the hardcoded `compliance` block. The command no longer ships fake numbers under the name "security report."
- **Placeholder route data in `fields:whitelist-check`**: The three-entry stub list and its accompanying `// placeholder` comment are gone, as is the fabricated `pattern_frequency` block (`['simple' => 65, 'moderate' => 25, 'complex' => 10]`) from `analyzeCommonPatterns()`. The helper was renamed to `getReferenceFieldPatterns()` and now documents itself as static defaults seeding `--suggest-whitelist`, not telemetry.

### Fixed

- **Loop variable shadowing in `Model.php`**: `class_uses_recursive($class)` was using `$class` both as the function parameter and the `foreach` loop variable, tripping intelephense's P1124 warning. Renamed the loop variable to `$ancestor`.

### Upgrade Notes

- **`security:report` output shape changed.** Consumers parsing the JSON output should expect `authentication`, `audit_summary`, `vulnerabilities`, `metrics`, and `compliance` keys to be absent. Scripts depending on the removed `--include-vulnerabilities`, `--include-metrics`, `--email`, or `--days` options must be updated — those flags now produce `InvalidOptionException`.
- **PDF format removed from `security:report`.** Only `html`, `json`, and `text` are accepted. PDF was never actually generated.
- **Cache tagging is Redis-only.** If your application calls `$cache->addTags($key, $tags)` or `$cache->invalidateTags($tags)` while running on the Memcached or File driver, those calls continue to return `false` (unchanged), but the capability is now documented as deliberate. Branch on `$cache->getCapabilities()['features']['tags']` if you need driver-agnostic behavior, or switch to Redis for real tag invalidation.
- **`fields:whitelist-check` will now report your real routes.** Previously it analyzed the same three placeholder entries every run; the output is now meaningful but will be different. Routes without `#[Fields]` or with non-strict whitelists may surface as findings.
- **`ArchiveService::restoreFromArchive()` no longer always fails.** Code that called this method and treated the failure as expected (e.g., catch-and-log scaffolding) should be reviewed — it will actually restore rows now. Use `ArchiveRestoreOptions::testRestore()` (limit: 10, skip on conflict) for a safe dry-run shape.

```bash
composer update glueful/framework
```

---

## [1.43.0] - 2026-05-21 — Dabih

### Added

- **ORM-aware N+1 query detection**: New `PreventsLazyLoading` trait on `Model` detects lazy-loaded relations on members of a hydrated collection and produces actionable warnings that name the model and relation (`User::posts lazy-loaded from a collection of 50, add ->with('posts')`). Four modes: `off`, `warn` (logs `[GLUEFUL-N+1] ...` via `error_log()` with per-request dedupe), `strict` (throws `LazyLoadingViolationException`, which extends `\LogicException`), and `auto` (resolves to `warn` in development, `off` otherwise). Configure via `DB_LAZY_LOADING_MODE` or `config/database.php` → `orm.lazy_loading_mode`.
- **Per-model lazy-loading opt-out**: Set `protected ?string $instanceLazyLoadingMode = 'off';` on a model to skip detection for that class regardless of the global setting. Useful for legacy models that intentionally lazy-load.
- **Custom violation handler hook**: `Model::handleLazyLoadingViolationUsing(?\Closure $callback)` registers a callback that replaces the default warn/throw behavior — e.g. to route through a PSR logger, dispatch an event, or capture to Sentry. Pass `null` to clear.
- **`Model::clearLazyLoadingWarnings()`**: Explicit per-request clearing of the warn-mode dedupe set. PHP-FPM and CLI clear automatically via PHP's request shutdown; long-running runtimes (`glueful/runiva`: Swoole, RoadRunner, FrankenPHP) need to call this at request boundaries.
- **`Framework::initializeOrmFeatures()` boot hook**: Reads the lazy-loading mode from config and wires it into `Model::preventLazyLoading()`. Runs unconditionally on every boot — not gated on the development environment — so strict mode works in CI (`APP_ENV=testing`) and any explicit non-dev configuration.
- **`Relations\Relation::noConstraints(callable)`**: Standard Eloquent-style pattern for suppressing the single-parent `WHERE` constraint during eager-load construction. The `static $constraints` flag is reset in a `finally` block so subsequent eager loads still get the correct `WHERE ... IN (...)` clause from `addEagerConstraints()`.
- **`docs/ORM/N_PLUS_ONE_DETECTION.md`**: Public documentation covering modes, configuration, per-model opt-out, custom handlers, CI enforcement patterns, coexistence with the existing SQL-pattern detectors (`DevelopmentQueryMonitor`, `QueryLogger::detectN1Patterns()`), performance characteristics, and long-running-runtime considerations.
- **`docs/FRAMEWORK_IMPROVEMENTS.md` roadmap restructure**: Replaces the old "Phase 4+" placeholder with a three-tier plan grouped by leverage (near-term core work, demand-driven extensions, deferred/dropped items) and concrete rationale for each item. Marks `glueful/meilisearch` as published; drops `glueful/elasticsearch` and `glueful/prometheus` from planned with documented overlap reasoning.
- **Driver-aware `$query->explain()` and `Builder::explain()`**: The existing `QueryBuilder::explain()` is now driver-aware — SQLite uses `EXPLAIN QUERY PLAN` (the useful form) instead of plain `EXPLAIN` (which on SQLite returns a raw opcode dump). MySQL and PostgreSQL continue to use `EXPLAIN`. A new `Builder::explain()` on the ORM applies global scopes and delegates to the underlying query builder, returning the driver's native EXPLAIN row shape as `array<int, array<string, mixed>>`. Pairs naturally with N+1 detection for debugging the queries it flags.
- **`QueryExecutorInterface::getDriverName()`**: New interface method returning the underlying PDO driver name (`mysql`, `pgsql`, `sqlite`). Used by `QueryBuilder::explain()` to vary SQL by driver; available to other call-sites that need the same kind of branching.
- **Kubernetes-conventional health probe endpoints**: Three new routes at the canonical paths orchestrators expect — `GET /health/live`, `GET /health/ready`, `GET /health/startup`. `live` is a dependency-free liveness check (200 when the process can respond); `ready` reports database, cache, and config status and returns 503 when any dependency is unhealthy; `startup` reports initialization complete. The existing `/healthz` and `/ready` endpoints continue to work — the new paths are additive, so Pod specs that reference either form keep working. New `HealthController::startup()` handler; `liveness()` and `readiness()` are reused.
- **Hardened API keys via dedicated `api_keys` table**: New `ApiKeyService` provides creation, verification, rotation with grace period, and revocation. Keys carry scopes (`['read:*', 'write:posts']`), CIDR/IP allowlists (`['192.168.1.0/24']`), expiration, and environment-prefixed plaintext format (`gf_live_...` in production, `gf_test_...` elsewhere). Plaintext keys are SHA-256 hashed before storage; the first 16 chars are stored as an indexed prefix for O(1) lookup. The `key_hash` column is `UNIQUE` and lookup is collision-tolerant — if two prefixes ever collided (statistically impossible at ~190 bits of entropy but defensively handled), the code iterates all candidates and `hash_equals` each. Rotation creates a new key and sets the old key's `expires_at` to `now + graceHours` so both work during the grace window. Schema migration ships in api-skeleton (`009_CreateApiKeysTable.php`).
- **`#[RequireScope]` route attribute**: Declares required scopes on controller methods. Repeatable — multiple scopes within one attribute are OR, multiple attributes are AND. `AttributeRouteLoader` auto-attaches the `require_scope` middleware so the declaration is self-contained.
- **`apikey:*` CLI commands**: `apikey:create`, `apikey:list`, `apikey:rotate`, `apikey:revoke`.
- **Router exposes the matched route on the request**: `Router::dispatch()` now sets `_route` and `_route_params` on `$request->attributes` before middleware runs, so middleware (ours + future) can read route-level metadata.

### Fixed

- **ORM property access now routes to relations**: `HasAttributes::getAttribute()` previously returned `null` for relation-method names (`$user->posts` came back empty). It now forwards to `getRelationValue()` when the relation is already loaded or the method declares a `Relation` return type. Detected via reflection without actually invoking the method, so non-relation methods with the same name as a key are left alone.
- **`__isset()` is now relation-aware**: PHP's null-coalescing operator (`??`) calls `__isset()` before `__get()`. The previous `__isset()` ignored relations entirely, so `$user->posts[0] ?? null` silently returned `null` even when posts existed. Now it returns true for loaded relations and for relation methods, so `??` correctly triggers lazy-load (or returns eager-loaded data) instead of swallowing the result.
- **Related-model context propagation**: `HasRelationships::newRelatedInstance()` now passes the parent model's `ApplicationContext` to the child model's constructor. Without this, child instances could not resolve their database connection via the container, causing relation queries to fail with a `RuntimeException`.
- **Eager loading no longer emits `WHERE x = NULL`**: `Builder::getRelation()` used to instantiate the relation against a template model with a `NULL` primary key, so `addConstraints()` generated `WHERE user_id = NULL` and eager-loaded collections came back empty. Builder now wraps the relation construction in `Relation::noConstraints(...)` so `addEagerConstraints()` applies the correct `WHERE user_id IN (...)` clause across all parent keys.

### Changed

- **`ApiKeyAuthenticationProvider` is now single-track**: Verifies via the new `api_keys` table only. The previous code path that queried `UserRepository::findByApiKey()` referenced a `users.api_key` column that doesn't exist in the canonical api-skeleton schema (`001_CreateInitialSchema.php`) — there was no legacy data to preserve. All four `AuthenticationProviderInterface` methods (`authenticate`, `validateToken`, `refreshTokens`, `generateTokens`) updated. Provider returns null on any failure (revoked, expired, invalid, IP-blocked, unknown). Populates `api_key_scopes` on the request for `RequireScopeMiddleware` to enforce.

### Removed

- **`UserRepository::findByApiKey()`** — zero callers after the provider switches to `ApiKeyService::verify()`. The method queried a `users.api_key` column that doesn't exist in the canonical schema, so it was dead code for any standard install. Verified no external callers (extensions, api-skeleton app code, other repos).

### Upgrade Notes

- **Run the new migration.** `glueful/api-skeleton ^1.26.0` ships `009_CreateApiKeysTable.php`. Run `php glueful migrate:run` after upgrading. The `apikey:*` CLI commands and the new auth provider both require the table.
- **`ApiKeyAuthenticationProvider` is single-track.** If you previously relied on a custom `users.api_key` column being read by `UserRepository::findByApiKey()`, that code path is gone. Migrate existing keys into the new `api_keys` table (use `ApiKeyService::create()` programmatically, or `php glueful apikey:create` per user). No data is migrated automatically — the canonical schema never had the column, so we don't ship an opt-in helper.
- **`UserRepository::findByApiKey()` removed.** Zero callers verified across the framework, all official extensions, api-skeleton, and other org repos. External consumers that subclass `UserRepository` or call the method directly must remove the reference.
- **New env var (optional): `DB_LAZY_LOADING_MODE`.** Defaults to `auto` → `warn` in development, `off` elsewhere. Set explicitly to `strict` in CI to fail tests on accidental N+1 patterns, or `off` to disable detection entirely.
- **`ApiKey` model uses `$timestamps = false`.** The migration's `created_at` / `updated_at` columns have `DEFAULT CURRENT_TIMESTAMP`, so the database fills them. The trait-driven timestamp path was unsuitable because it returns `DateTimeImmutable` instances that don't bind cleanly through the QueryBuilder. Subclasses of `ApiKey` should keep this disabled.

```bash
composer update glueful/framework
php glueful migrate:run
```

---

## [1.42.0] - 2026-05-20 — Caph

### Added

- **OpenAPI spec quality overhaul**: The generated OpenAPI spec now declares all configured security schemes (BearerAuth, ApiKeyAuth, ...) via a new `SecuritySchemeRegistry`, driven by `documentation.security_schemes` and `documentation.middleware_map` config. Per-operation `security` requirements are derived from route middleware instead of being hardcoded to BearerAuth.
- **`ErrorResponse` schema component**: New OpenAPI component describing the unified error envelope (`{success, message, error: {code, error_code, timestamp, request_id}}`) with an enum of stable `error_code` values (`BAD_REQUEST`, `NOT_FOUND`, `FORBIDDEN`, etc.). All CRUD endpoint 4xx responses now `$ref` this schema so generated SDKs can typecheck error responses.
- **Deterministic `operationId` values**: New `OperationIdGenerator` produces camelCase IDs (`getV1UsersByUuid`) with collision-numbering. Closes a hidden gap where comment-driven generation emitted operations without any `operationId` at all, forcing SDK generators into auto-derived garbage method names.
- **`PaginationSchemaBuilder`**: New `PaginationMeta`, `PaginationLinks`, and per-resource envelope schemas matching `PaginatedResourceResponse` exactly. List endpoints now reference these components so generated SDKs can type paginated responses uniformly.
- **`addRouteWithFieldsAttribute()` helper**: Surfaces `?fields=` and `?expand=` query parameters with an enum of allowed paths derived from `#[Fields(allowed: [...], strict: true)]`. Public API ready for controller-reflection wiring (auto-discovery deferred).
- **`ExampleDeriver`**: Auto-derives representative request body examples from Validator rules and from parsed schema properties (`email`, `uuid`, `url`, `date`, `datetime` formats; field-name heuristics for `name`, `slug`, `title`, etc.). `@example` annotation in docblocks overrides the derived value.
- **OpenAPI 3.1 webhooks block**: New `WebhookDocsBuilder` emits the top-level `webhooks` object from `documentation.webhooks` config. Each entry documents `X-Glueful-Signature` (Stripe-style `t=...,v1=...`) and `X-Glueful-Timestamp` headers actually sent by `WebhookDeliveryService`. New `WebhookEnvelope` schema describes the standard payload shape.
- **`generate:client` CLI wrapper**: Shells out to `openapi-typescript` for TS/JS targets and `openapi-generator-cli` for everything else. Glueful does not own codegen logic — the command builds the right shell invocation with safe-by-construction language sanitization and `escapeshellarg` for paths. Prints the command by default; `--execute` runs it.
- **`docs/WEBHOOKS.md`**: Guide explaining how to declare events under `documentation.webhooks` so they appear in the spec for SDK consumers.

### Changed

- **Error response references unified**: `DocGenerator::getErrorResponses()` and `getCommonResponses()` now reference `#/components/schemas/ErrorResponse` instead of the legacy flat `Error` schema. The `Error` schema is preserved in the components for backward compatibility but is no longer referenced by generated endpoints.
- **`SecuritySchemeRegistry` wired into `OpenApiGenerator`**: Config keys `documentation.security_schemes` and `documentation.middleware_map` now actually take effect in the production pipeline (previously they were inert despite the registry API existing).
- **Duplicate `PaginationMeta` removed**: An inline legacy definition in `getDefaultSchemas()` that silently overwrote the new builder-provided shape (with mismatched `last_page`/`has_more` fields) has been removed. The authoritative shape now matches `PaginatedResourceResponse`.

### Breaking

- **`PermissionUnauthorizedException` envelope shape changed**: Previously returned `{success, message, code, error_code}` with `code` and `error_code` at the top level. Now returns the unified `{success, message, error: {code, error_code, timestamp, request_id}}` shape, identical to all other HTTP exceptions. API consumers that read `code` or `error_code` at the top level must read `error.code` and `error.error_code` instead.
- **Error envelope now includes `error_code`**: The `error` object now always contains an `error_code` field (`NOT_FOUND`, `FORBIDDEN`, etc., or the stringified status code for non-enumerated statuses like `"418"`). Existing consumers that did strict-shape matching on `error` may need to ignore unknown keys.

### Upgrade Notes

- **Permission exception consumers** — If any API client reads `code` or `error_code` at the top level of a 403 response from a `PermissionUnauthorizedException`, update it to read `error.code` and `error.error_code`. All other 4xx/5xx responses already used the nested shape, so most consumers are unaffected.
- **Generated SDK consumers** — Regenerate clients after upgrading. The `ErrorResponse`, `PaginationMeta`, `PaginationLinks`, and `WebhookEnvelope` components are new; operation IDs may have changed to the deterministic camelCase form (e.g., `getUsers` → `getV1UsersByUuid`).
- **No new env vars** — Configuration extensions live entirely in `config/documentation.php` (`security_schemes`, `middleware_map`, `webhooks`). Existing deployments need no `.env` changes.
- **Discriminator support deferred** — The plan included optional `discriminator` emission for polymorphic resources, gated on actual polymorphism in the codebase. The gate found none, so this is deferred to a future release.

---

## [1.41.0] - 2026-03-03 — Beid

### Changed

- **Logging bootstrap is now profile-driven**: `config/logging.php` now resolves deterministic defaults from `LOG_PROFILE` (or `APP_ENV`) before applying explicit env overrides. Added built-in `development`, `staging`, `production`, and `testing` logging profiles, normalized log directory handling, and aligned profile defaults for safer production startup.
- **Production system checks now validate logging safety**: `system:check --production` now flags unsafe logging configurations including no durable sink (`LOG_TO_FILE=false` and `LOG_TO_DB=false`), disabled event audit toggles (`EVENTS_ENABLED`/`EVENTS_AUDIT_LOGGING`), debug-level production logging, and invalid retention values.
- **Canonical logging guide added**: Added `docs/LOGGING_BOOTSTRAP.md` and linked it from `README.md`. `.env.example` now documents `LOG_PROFILE`, retention envs, and a production baseline block.

### Fixed

- **QueryBuilder upsert passed record values as identifiers**: `InsertBuilder::buildUpsertQuery()` sent the full associative data array to driver `upsert()` SQL builders, which expect column-name lists. On PostgreSQL this could pass `null` values into `wrapIdentifier()` and crash with `Argument #1 ($identifier) must be of type string, null given`. The framework now passes insert column names (`array_keys($data)`) and aligns `DatabaseDriver::upsert()` type docs/contracts to use `list<string>` column-name arrays.
- **Audit logging toggles now match runtime behavior**: Core activity audit subscriber registration now respects `events.enabled` and `events.listeners.audit_logging` (`EVENTS_ENABLED`, `EVENTS_AUDIT_LOGGING`) during framework boot. `LogManager` now honors `LOG_TO_FILE=false` and skips file handler/directory setup when disabled. Removed debug `error_log()` noise from `RequestUserContext::getAuditContext()`, and documented event audit toggles in `.env.example`.

### Upgrade Notes

- **`LOG_TO_DB` default changed**: Previously defaulted to `true` when the env var was absent. Now defaults to `false` in all profiles. If your application relies on database logging, add `LOG_TO_DB=true` to your `.env` file.
- **Profile-driven defaults**: Logging levels and sink settings are now determined by the active profile (`LOG_PROFILE` or `APP_ENV`). Explicit env vars still override profile defaults. Review `docs/LOGGING_BOOTSTRAP.md` for the full profile matrix.
- **New env vars**: `LOG_PROFILE`, `LOG_RETENTION_*_DAYS` keys are now recognized. No action needed if unset — profiles provide safe defaults.

---

## [1.40.4] - 2026-02-21 — Alnair (Patch)

### Fixed

- **PHPCS line length in `WhereClause`**: Extracted long error message string in `getConditionsArray()` to stay within the 120-character line limit.

### Notes

- Patch release. No breaking changes. Drop-in replacement for 1.40.3.
- Code style fix only — no runtime behavior changes.

---

## [1.40.3] - 2026-02-21 — Alnair (Patch)

### Fixed

- **Mutation WHERE clauses crash on non-equality operators**: `WhereClause::getConditionsArray()` only treated `=` as a valid operator for UPDATE/DELETE conditions. Queue and notification cleanup jobs using `<=`, `<`, `IS NULL`, etc. threw "Complex WHERE conditions not yet supported" errors. Now supports `<`, `<=`, `>`, `>=`, `!=`, `<>`, `LIKE`, `NOT LIKE`, `IN`, `NOT IN`, `IS NULL`, `IS NOT NULL` with proper SQL generation and binding extraction in both `UpdateBuilder` and `DeleteBuilder`.
- **Queue Redis config validation rejects string values from `.env`**: `DriverRegistry::validateType()` required strict PHP `int`/`bool` types for fields like `port` and `database`, but `getenv()` always returns strings. Now accepts numeric strings for `int`/`port` types (with range validation for ports) and boolean-like strings (`true`/`false`/`1`/`0`/`yes`/`no`/`on`/`off`).
- **Async notification dispatch crashes API requests**: Uncaught exceptions from `queueAsyncDispatch()` in `NotificationService` bubbled up and converted successful DB writes into 500 responses. Now wrapped in try/catch — logs the error and returns gracefully without failing the primary operation.

### Notes

- Patch release. No breaking changes. Drop-in replacement for 1.40.2.
- The mutation WHERE fix affects any code path that uses non-equality conditions in `update()` or `delete()` queries built through the query builder.

---

## [1.40.2] - 2026-02-21 — Alnair (Patch)

### Fixed

- **Config merge crashes on lists containing nested arrays**: The 1.40.1 fix gated `array_unique()` to true lists vs associative arrays, but did not handle lists *containing* nested array/object items (e.g., `queue.monitoring.alert_rules`). `array_unique()` internally stringifies values with `SORT_STRING`, triggering "Array to string conversion" warnings on non-scalar list items. Replaced with a hash-based dedup that uses `json_encode()` (fallback `serialize()`) for complex items and `var_export()` for scalars, eliminating the conversion entirely.

### Notes

- Patch release. No breaking changes. Drop-in replacement for 1.40.1.
- This was the root cause of 500 errors on endpoints that dispatch events loading merged config with nested list items (e.g., comment creation triggering queue/webhook listeners).

---

## [1.40.1] - 2026-02-21 — Alnair (Patch)

### Fixed

- **Config merge `array_unique()` on nested arrays**: `mergeConfig()` in `helpers.php` was applying `array_unique()` to merged arrays containing nested associative arrays (e.g., `session.providers` config blocks), causing "Array to string conversion" warnings. The merge now distinguishes true lists from associative arrays — `array_unique()` only applies when both sides are sequential lists; associative arrays are deep-merged recursively instead.
- **Dead list-key logic removed**: Cleaned up now-unused list-key handling in the same merge function.

### Notes

- Patch release. No breaking changes. Fixes a regression in config merging for any config key containing nested associative arrays.

---

## [1.40.0] - 2026-02-21 — Alnair

Notification delivery orchestration and provisioning error semantics improvements.

### Added

- **`NotificationService::sendSplit()`**: First-class split-delivery API for `persist now + dispatch async channels`.
- **Async dispatch job**: Added `src/Queue/Jobs/DispatchNotificationChannels.php` to dispatch persisted notifications by UUID on queued channels.
- **Idempotency in notifications**: Added idempotent notification send support via a dedicated `notifications.idempotency_key` schema contract and indexed lookup in `NotificationRepository::findRecentByIdempotencyKey()`.
- **Per-channel delivery state tracking**: Added `notification_deliveries` persistence model and repository APIs (`ensureDeliveryRecords`, `recordDeliveryAttempt`, `getChannelsNeedingDispatch`, `getFailedDeliveryChannels`) to track delivery lifecycle per channel.
- **Channel-level idempotency marker**: Added `_meta.delivery_idempotency_key` (`{notification_uuid}:{channel}`) on dispatch payloads for safer provider-side deduplication.
- **Provisioning exception type**: Added `ProvisioningException` (`src/Http/Exceptions/Domain/ProvisioningException.php`) for account setup/provisioning failures that are not authentication failures.

### Changed

- **`NotificationService::send()` refactor**:
  - Supports sync/async split with `sync_channels` and `async_channels`.
  - Supports channel policy evaluation with `channel_failure_policy` (`any_success`, `require_critical`, `all`) and `critical_channels`.
  - Queues async channel dispatch on the configured queue (`async_queue`, default `notifications`).
  - Persists notification metadata in `_meta` including idempotency metadata when present.
- **Top-level idempotency lookup path**: `NotificationRepository::findRecentByIdempotencyKey()` now uses `notifications.idempotency_key` directly (no `_meta` scan fallback).
- **`NotificationService::dispatchStoredNotification()`** now dispatches only channels that still need work (`pending`/`failed`), records per-channel outcomes, and returns `failed_channels` for targeted retry handling.
- **`DispatchNotificationChannels` retry behavior** now fails only when unresolved failed channels remain, so queue retries naturally target failed channels instead of re-sending already delivered ones.
- **`NotificationService::sendWithTemplate()`** now routes through `send()` so idempotency, split delivery, and policy semantics are applied consistently.
- **`NotificationsProvider`** now registers `NotificationService` in DI as a shared service.
- **`Http\Exceptions\Handler`** maps `ProvisioningException` to HTTP `500` and routes it to the `api` log channel.

### Notes

- This release introduces non-backward-compatible response and flow behavior for notification sending to standardize split delivery, failure policy handling, and channel-scoped retry semantics.

## [1.39.0] - 2026-02-20 — Menkent

Token and session management reimplementation. Replaces the legacy token/session model with a security-first architecture: hash-only refresh tokens with one-time-use rotation, session versioning for instant access-token invalidation, replay detection with session-scope revocation, and a clean service decomposition.

### Added

- **`RefreshService`**: Orchestrates refresh token rotation, session revalidation, replay detection, and provider dispatch in a single transactional flow.
- **`AccessTokenIssuer`**: Lightweight wrapper for issuing access token pairs via `TokenManager` with `sid`/`ver`/`jti` JWT claims.
- **`ProviderTokenIssuer`**: Handles non-JWT provider token refresh (LDAP, SAML adapters) during the rotation flow.
- **`SessionRepository`**: Session state read/write/revoke/version-bump operations against `auth_sessions`.
- **`RefreshTokenRepository`**: Repository facade over `RefreshTokenStore` for hash lookup, one-time rotation, and family revocation.
- **`RefreshTokenStore`**: Hash-only refresh token persistence with `SELECT ... FOR UPDATE` transactional rotation, replay detection, and configurable idempotency window support.
- **`SessionStateCache`**: Cache adapter with invalidation hooks for session state — `persistRotatedSession()` and `invalidateSession()` on revoke/version-bump.
- **`AuthenticatedUser`**: Minimal runtime identity value object (`uuid`, `sessionUuid`, `provider`, `username`, `email`, `roles`, `permissions`) used across auth/permission checks.
- **`tests/Integration/Auth/RefreshTokenStoreIntegrationTest.php`**: Integration tests for hash-only token persistence, one-time rotation, and replay detection using in-memory SQLite.
- **`tests/Integration/Auth/TokenManagerSessionVersionTest.php`**: Integration tests for `sid`/`ver` claim validation and token invalidation on session version bump.
- **`docs/TOKEN_SESSION_REIMPLEMENTATION_PLAN.md`**: Comprehensive design document covering schema contracts, runtime flows, security requirements, cache invalidation contract, cleanup policy, and blast radius estimate.

### Changed

- **`TokenManager`**: Issues JWT access tokens with `sid` (session UUID), `ver` (session version), and `jti` (unique token ID) claims. Validates access tokens against server-side session state and version instead of relying on fat JWT payload assumptions.
- **`SessionStore`**: Initializes `session_version` to 1 on session creation. Adds session version validation logic for JWT claim verification.
- **`JwtAuthenticationProvider`**: Extracts `sid`, `ver`, `jti` claims from JWT payload for session-state-based validation.
- **`AuthProvider`**: Registers new services (`RefreshService`, `AccessTokenIssuer`, `ProviderTokenIssuer`) in the DI container.
- **`AuthMiddleware`**: Enforces access-token validation against session state and version.
- **`BaseController`**: `$currentUser` property typed as `AuthenticatedUser|null`.
- **`CachedUserContextTrait`**: Imports and uses `AuthenticatedUser` with request-level caching.
- **`RequestUserContext`**: Simplified to session-first identity hydration — extracts `sessionUuid` from JWT `sid` claim.
- **`SessionCleanupTask`**: Expanded to clean both `auth_sessions` (expired/revoked retention) and `auth_refresh_tokens` (consumed/expired/revoked rows older than retention window).
- **`AuthorizationTrait`**, **`FieldLevelPermissionsTrait`**, **`QueryRestrictionsTrait`**: Updated to work with new session-based auth model.
- **`config/session.php`**: Added `cleanup_batch_size`, `revoked_retention_days`, `refresh_token_retention_days` settings.
- **`.env.example`**: Added `JWT_KEY`, `ACCESS_TOKEN_LIFETIME`, `REFRESH_TOKEN_LIFETIME`, `TOKEN_SALT`, `JWT_ALGORITHM` entries.
- **`JWTService`**: Generates `jti` claim for audit/tracing correlation.

### Notes

- **Breaking change**: Existing sessions and tokens become invalid at cutover. All users must re-authenticate after deployment.
- The `auth_refresh_tokens` table must be created via migration. Schema contracts are documented in `docs/TOKEN_SESSION_REIMPLEMENTATION_PLAN.md`.
- Legacy token columns (`access_token`, `refresh_token`, `access_expires_at`, `refresh_expires_at`, `last_token_refresh`, `token_fingerprint`) should be dropped from `auth_sessions` via migration.
- Refresh tokens are stored as SHA-256 hashes only — no raw tokens at rest.
- Replay detection revokes the entire session scope (all active refresh tokens for that `session_uuid`).
- `jti` is used for audit/tracing only; no blocklist is required in this release.

---

## [1.38.0] - 2026-02-17 — Lesath

Auth token-refresh performance optimization. Eliminates redundant `auth_sessions` database lookups during token refresh by reusing session metadata from the initial query, removes direct `new Connection()` instantiation in favour of DI-resolved services, and adds request-level caching for refresh-token session lookups.

### Changed

- **`TokenManager::getSessionFromRefreshToken()` fetches `provider` and `remember_me`**: The initial session lookup now selects `provider` and `remember_me` alongside `user_uuid`, `created_at`, and `refresh_expires_at`. Two subsequent `auth_sessions` queries that re-fetched these fields are removed.
- **`AuthenticationService::refreshTokens()` resolves session up front**: Calls `SessionStore::getByRefreshToken()` at the top of the method and early-returns on `null`. Downstream `getUserDataByUuid()` receives the `user_uuid` directly from the cached session instead of querying `auth_sessions` again.
- **`AuthenticationService::getUserDataFromRefreshToken()` renamed to `getUserDataByUuid()`**: Accepts a `user_uuid` string instead of a refresh token. Eliminates the third redundant `auth_sessions` lookup and removes direct `new Connection()` instantiation in favour of the injected `UserRepository`.

### Added

- **Request-level caching for `SessionStore::getByRefreshToken()`**: Mirrors the existing `getByAccessToken()` pattern — results are stored in `$requestCache` keyed by `refresh:{hash}` so repeated calls within the same request hit memory instead of the database.

### Notes

- No breaking changes. All modified methods are `private` or internal to the auth subsystem.
- The composite index `idx_auth_sessions_refresh_status` on `(refresh_token, status)` should be added to production databases to complement these lookup optimizations.

---

## [1.37.0] - 2026-02-15 — Kaus

Deferred extension commands, ORM Builder fixes, webhook DI wiring, and documentation generation improvements. Resolves extension CLI commands silently failing when registered before the console application exists, fixes OFFSET-without-LIMIT query errors in the ORM Builder, and hardens the OpenAPI documentation pipeline for CLI usage.

### Fixed

- **ORM `Builder::forPage()` OFFSET-without-LIMIT error**: Changed `offset()->limit()` to `limit()->offset()` so `QueryValidator` no longer throws "OFFSET requires LIMIT" when paginating ORM queries.
- **Extension CLI commands silently dropped**: `ServiceProvider::commands()` and `discoverCommands()` previously returned silently when `console.application` wasn't in the container. Extension commands registered during `boot()` before the console app was created were lost. Now deferred into a static `$deferredCommands` array and picked up by `ConsoleApplication`.
- **WebhookDispatcher missing `ApplicationContext`**: The `CoreProvider` factory for `WebhookDispatcher` was missing `$this->context` as the 3rd constructor argument, causing "ApplicationContext is required for webhook dispatch" errors.
- **OpenAPI generator failing in CLI**: `OpenApiGenerator` passed no context when constructing `DocGenerator`, causing `api_url()` to fail. Now passes `context: $context`.
- **`DocGenerator` server URL blank in CLI**: Added a fallback chain for the server URL: `api_url()` → `app.urls.base` config → discovered URL from merged definition files → `"/"`.
- **Empty properties rendered as `[]` instead of `{}` in OpenAPI JSON**: `CommentsDocGenerator` now outputs `new \stdClass()` for empty `$properties` arrays in two locations (`extractSimplifiedRequestBody` and `parseSimplifiedSchema`), producing valid `{}` in JSON output.

### Added

- **`ExtendsBuilder` interface** (`src/Database/ORM/Contracts/ExtendsBuilder.php`): Contract for scopes that add macros or behaviors to the ORM Builder. Replaces `method_exists($scope, 'extend')` checks with a proper interface.
- **`ServiceProvider::flushDeferredCommands()`**: Static method for the console application to retrieve and clear extension command classes that were registered before the console app existed.
- **`DocGenerator::$discoveredServerUrl`**: Captures the first server URL from merged definition files as a fallback when `api_url()` and config are unavailable.

### Changed

- **`SoftDeletingScope` implements `ExtendsBuilder`**: Now declares the `ExtendsBuilder` interface instead of relying on duck-typing for the `extend()` method.
- **`Builder::setModel()` uses `ExtendsBuilder` interface**: Checks `$scope instanceof ExtendsBuilder` instead of `method_exists($scope, 'extend')` for registering scope macros.
- **`ConsoleApplication` registers deferred commands**: Constructor now calls `registerDeferredExtensionCommands()` which flushes deferred commands from `ServiceProvider` and registers them with the console.

### Notes

- No breaking changes. Extension commands that were silently dropped now register correctly.
- The `ExtendsBuilder` interface is opt-in — scopes without it continue to work as global scopes, they just won't extend the builder with macros.

---

## [1.36.0] - 2026-02-14 — Jabbah

Model event isolation and base64 upload file extension fix. Resolves a critical bug where ORM model event callbacks leaked across unrelated model classes, and removes an unnecessary model instantiation during event registration that caused "No database connection" errors at boot time.

### Fixed

- **Model event callbacks leaking across classes**: `HasEvents::$modelEventCallbacks` was a flat `[$event => [callbacks]]` array shared by all Model subclasses. A `creating` callback registered in `EntityType::boot()` (type-hinted for `EntityType`) would also fire when `Entity` was created, causing a `TypeError`. Callbacks are now keyed by `[className][event]` so each model only fires its own listeners.
- **`registerModelEvent` instantiating model without DB context**: The method called `new static()` to validate the event name via `getEventClass()`, which triggered the model constructor and could fail with "No database connection available" when no `ApplicationContext` was set. Replaced with a simple `in_array` check against known event names — no model instantiation needed.
- **Base64 uploads producing `.bin` file extensions**: `UploadController` hardcoded the default filename as `upload.bin` for base64 uploads without an explicit `filename`. The `generateSecureFilename()` method extracted `bin` as a valid extension and never fell back to the MIME type lookup. Now the MIME type is resolved first and used to derive the correct extension (e.g., `image/png` → `.png`).

### Added

- **`UploadController::extensionFromMime()` helper**: Maps common MIME types (`image/png`, `image/jpeg`, `video/mp4`, `audio/mpeg`, `application/pdf`, etc.) to their proper file extensions for base64 uploads.

### Notes

- No breaking changes. The event scoping fix is backwards-compatible — models that only register their own events see no behavior change.
- The base64 extension fix applies to all new uploads; existing blobs with `.bin` extensions are unaffected.

---

## [1.35.0] - 2026-02-14 — Izar

Cloud storage compatibility and blob retrieval fixes. Resolves S3/R2 upload failures caused by the atomic temp-file-then-move write pattern, fixes blob lookup returning false 404s due to incorrect query builder operator handling, and surfaces storage error details in API responses.

### Fixed

- **S3/R2 upload failures (`io_move_failed`)**: `FlysystemStorage::store()` now writes directly via `writeStream()` for cloud disks (S3, GCS, Azure) instead of using the atomic temp+move pattern (`putStream`). The move step performs a CopyObject operation that fails on Cloudflare R2 and some S3-compatible stores. Local disks continue to use the atomic pattern for crash safety.
- **`BlobRepository::findByUuidWithDeleteFilter` returning null for existing blobs**: The method passed `['status' => ['!=', 'deleted']]` to `findWhere()`, but the query builder's array-format `where()` always uses the `=` operator — the `['!=', 'deleted']` array value was compared with `=` instead of `!=`, producing no results. Rewritten to use explicit three-parameter format: `->where('status', '!=', 'deleted')`.
- **Storage error messages hidden in API responses**: `FlysystemStorage::store()` now always includes the underlying exception message in the `UploadException` (`Storage write failed: <details>`). Previously, non-`FilesystemException` errors returned a generic "Storage write failed" with no diagnostic information.
- **Base64 uploads producing `.bin` file extensions**: `UploadController` hardcoded the default filename as `upload.bin` for base64 uploads without an explicit `filename`. The `generateSecureFilename()` method extracted `bin` as a valid extension and never fell back to the MIME type lookup. Now the MIME type is resolved first and used to derive the correct extension (e.g., `image/png` → `.png`).

### Added

- **`FlysystemStorage::isCloudDisk()` helper**: Checks the disk driver config to determine whether to use direct writes (cloud) or atomic temp+move (local). Supports `s3`, `gcs`, and `azure` drivers.
- **`UploadController::extensionFromMime()` helper**: Maps common MIME types (`image/png`, `image/jpeg`, `video/mp4`, `audio/mpeg`, `application/pdf`, etc.) to their proper file extensions for base64 uploads.

### Notes

- No breaking changes. Cloud uploads that previously failed with `io_move_failed` now succeed.
- The `BlobRepository` fix affects any code using `findByUuidWithDeleteFilter()` — blobs that were incorrectly returning 404 will now resolve correctly.

---

## [1.34.0] - 2026-02-14 — Hamal

Hardened the authentication pipeline and DI wiring for blob uploads, queue serialization, and user resolution. Fixes a critical bug where the auth middleware swallowed downstream controller exceptions as 401 "Authentication error occurred", and resolves multiple DI registration gaps that prevented `UploadController` from being constructed.

### Fixed

- **Auth middleware no longer swallows controller exceptions**: `$next($request)` moved outside the `try/catch(\Exception)` block in `AuthMiddleware::handle()`. Previously, any exception thrown by downstream middleware or the controller (e.g., missing DI binding, storage error) was caught by the generic handler and returned as `"Authentication error occurred"` with a misleading 401 status. Controller exceptions now propagate correctly to the framework's exception handler.
- **`Utils::getUser()` no longer requires legacy `role`/`info` JWT claims**: The method previously returned `null` when the JWT payload lacked `role` and `info` fields (check: `isset($payload['uuid'], $payload['role'], $payload['info'])`). Now only `uuid` is required; `role` defaults to `null` and `info` defaults to `[]`. This fixes `UploadController` and other controllers returning false "Authentication required" after successful middleware auth.
- **`Utils::getUser()` checks request attributes first**: Before decoding the JWT, the method now checks if the auth middleware already set the authenticated user on the Symfony Request's attributes (`$request->attributes->get('user')`). This avoids redundant token extraction via `RequestContext` which could fail on certain server configurations.
- **Auth token extraction falls back to Symfony Request**: Both `AuthMiddleware::extractAuthenticationCredentials()` and `JwtAuthenticationProvider::authenticate()` now fall back to extracting the Bearer token from the Symfony `Request` object when `TokenManager`/`RequestContext`-based extraction returns null. Fixes authentication failures on server configurations where the PSR-7 `RequestContext` doesn't capture the `Authorization` header (e.g., certain Apache CGI/FastCGI + multipart combinations).
- **Queue `DriverRegistry` serialization crash**: `DriverRegistry::getDriver()` used `serialize($config)` to build a cache key, which threw `"Serialization of 'Closure' is not allowed"` when queue config contained connection factories. Replaced with `json_encode()` filtered to scalar/array values.
- **`AuthMiddleware::logAccess` error handling**: Changed `catch (\Error)` to `catch (\Throwable)` around the `$this->authManager->logAccess()` call, preventing `\Exception` subclasses from bubbling up as auth errors.

### Changed

- **`AuthenticationService` removed user tracking columns**: Removed `ip_address`, `user_agent`, `x_forwarded_for_ip_address`, and `last_login_date` UPDATE on the `users` table during login. This tracking data is already stored in `auth_sessions` via `createUserSession()`. Eliminates `SQLSTATE[42703]: Undefined column` errors on databases without these legacy columns.

### Added

- **`UploadController` DI registration**: `StorageProvider` now registers `FileUploader` and `UploadController` as factory definitions in the container, with config-driven constructor parameters (`uploads.path_prefix`, `uploads.cdn_base_url`, `uploads.disk`). Fixes `"Service 'Glueful\Controllers\UploadController' not found"` when the autowirer couldn't resolve `FileUploader`'s string constructor parameters.

### Notes

- No breaking changes. All fixes are backward-compatible.
- The `Utils::getUser()` change means code relying on `$user['role']` or `$user['info']` being non-null should use null-safe access (`$user['role'] ?? 'default'`).

---

## [1.33.0] - 2026-02-14 — Gacrux

Eliminated all `fromGlobals()` / `createFromGlobals()` fallbacks from service code, enforcing container-based request resolution throughout the framework. This fixes unbounded memory growth on high-header requests (PSR-7 `MessageTrait` crash at 512MB) and makes the framework compatible with long-running servers where `$_SERVER` superglobals become stale.

### Changed

- **Auth services resolve `RequestContext` from DI container**: `TokenManager`, `JwtAuthenticationProvider`, `SessionStore`, and `EmailVerification` no longer fall back to `RequestContext::fromGlobals()`. All four resolve `RequestContext` from `ApplicationContext`'s container when not explicitly provided. Throws `\RuntimeException` if neither a direct parameter nor a container is available.
- **`AuthenticationService` uses container-resolved request**: Five locations that called `Request::createFromGlobals()` for IP/User-Agent tracking, `checkAuth()`, `checkAdminAuth()`, and `getCurrentUser()` now resolve from the container. The fallback `new JwtAuthenticationProvider()` (without context) on line 96 now passes `$this->context`.
- **`AuthController` passes context to dependencies**: `new EmailVerification()` and `new AuthenticationService()` fallback constructors now receive `$this->context` for proper container resolution.
- **`SessionStoreResolver::resolve()` fails fast**: Removed silent `new SessionStore()` catch fallback. Container resolution failure is now a `\RuntimeException` instead of a silently degraded store with stale globals.
- **`TokenManager::getSessionStore()` propagates errors**: The catch block no longer swallows exceptions with `new SessionStore()`. Container resolution failures surface immediately.
- **`EmailVerification::sendPasswordResetEmail()` signature**: Now accepts an optional `?ApplicationContext $context` parameter to resolve `RequestContext` from the container instead of calling `fromGlobals()`.
- **Static helpers use container**: `RequestHelper` (3 methods), `Utils::getSession()`, and `Utils::getUser()` resolve `Request`/`RequestContext` from the static `$context` container instead of `createFromGlobals()` / `getallheaders()` / `$_SERVER` superglobals.
- **`Cors::handle()` resolves from container**: Falls back to container-resolved `Request` instead of `createFromGlobals()` when no request parameter is provided.
- **`ConditionallyLoadsAttributes::getRequest()` returns `null` instead of creating from globals**: The trait now checks for an explicit `$request` property (set by middleware) and returns `null` when unavailable. `whenRequested()` already handles null gracefully by including all fields.
- **`SpaManager` resolves from container**: Three `createFromGlobals()` calls in `checkAccess()` and `validateCsrfToken()` replaced with container resolution via `$this->container`.
- **`UserRepository::getCurrentUser()` uses `RequestContext`**: Extracts bearer token via `RequestContext::getBearerToken()` from the container instead of creating a Symfony request from globals.
- **`SecurityManager` accepts `ApplicationContext`**: New `?ApplicationContext $context` constructor parameter. `validateRequest()` resolves `Request` from container when none is provided.
- **`CoreProvider` request alias deduplicated**: The `'request'` service definition now delegates to `RequestProvider`'s shared `Request::class` factory instead of independently calling `createFromGlobals()`, eliminating a duplicate request construction.

### Added

- **`SessionStoreInterface::resetRequestCache()`**: Method added to the interface (previously only on `SessionStore` implementation). `TokenManager::resetRequestCache()` no longer needs a `method_exists()` guard.
- **`JsonResource::$request` property**: Nullable `Request` property that middleware can set on resources, enabling `ConditionallyLoadsAttributes::getRequest()` to access the current request without globals.

### Notes

- **No breaking changes** for callers that instantiate services via the container (the standard path). Callers that construct services directly with `new` and pass `null` for both `RequestContext` and `ApplicationContext` will now receive a `\RuntimeException` with a clear message instead of silently using stale globals.
- `RequestContext::fromGlobals()` and `ServerRequestFactory::fromGlobals()` remain available as public methods for CLI commands and bootstrap code that legitimately cannot use the container.
- `RequestProvider.php` remains the single source of truth for request creation during HTTP handling.
- `getallheaders()` / `apache_request_headers()` remain as secondary fallbacks in `TokenManager::extractTokenFromRequest()` and `JwtAuthenticationProvider::extractTokenFromRequest()` for Apache compatibility, but only after `RequestContext` is already resolved from the container.

---

## [1.32.0] - 2026-02-11 — Fomalhaut

Schema builder `alterTable` now supports the same callback-style API as `createTable`, enabling concise inline table alterations with automatic execution.

### Changed

- **`SchemaBuilderInterface::alterTable()` signature**: Now accepts an optional `?callable $callback` parameter and returns `TableBuilderInterface|self`. Without a callback, returns a fluent `TableBuilder` (existing behavior unchanged). With a callback, passes the builder to the callback, executes, and returns `$this` for chaining — mirroring the `createTable` dual-mode API.
- **`SchemaBuilder::alterTable()` implementation**: Callback path calls `gc_collect_cycles()` before `$tableBuilder->execute()` to force `ColumnBuilder` destructors to run, ensuring `finalizeColumn()` registers columns before the ALTER SQL is generated. Then calls `$this->execute()` to flush pending operations to the database, matching `createTable` behavior.

### Notes

- No breaking changes. All existing callers (including the convenience methods `addColumn`, `dropColumn`, `addIndex`, `dropIndex`, `addForeignKey`, `dropForeignKey`) use the no-callback path and continue to work unchanged.
- The `gc_collect_cycles()` call is necessary because `ColumnBuilder` uses `__destruct()` to finalize columns, and PHP may defer destruction of temporaries created inside the callback until after `execute()` reads them.

---

## [1.31.0] - 2026-02-09 — Enif

Centralized context propagation: core services and ORM receive application context during framework boot, eliminating manual `setContext()` calls scattered across the codebase.

### Added

- **`Model::setDefaultContext()`**: Static method that sets a default `ApplicationContext` for ORM static calls. When set, `Model::__callStatic()` uses this context as a fallback if no explicit context is passed as the first argument. Enables `User::find($id)` without requiring `User::find($context, $id)` after boot.
- **Framework context propagation**: `Framework::initializeCoreServices()` now sets application context on `Model`, `Utils`, `CacheHelper`, `SecureErrorResponse`, `RoutesManager`, and `ImageProcessor`. `initializeHttpLayer()` sets context on `Webhook`. `loadConfiguration()` sets context on `ConfigManager`.

### Changed

- **`AuthBootstrap::initialize()`**: Now also calls `RequestUserContext::setContext()` alongside `JWTService::setContext()` before creating authentication providers, ensuring request user resolution has access to the application context.
- **`Model::__callStatic()`**: Updated to check for an explicit `ApplicationContext` first argument, then fall back to `self::$defaultContext`, then throw. Previously always required the context as the first argument.

### Notes

- No breaking changes. Existing code passing `ApplicationContext` explicitly continues to work unchanged.
- The default context fallback is only available after `Framework::boot()` completes. Code running before boot (e.g. in service provider constructors) must still pass context explicitly.

---

## [1.30.1] - 2026-02-09 — Diphda

### Fixed

- **JWTService context initialization**: `AuthBootstrap::initialize()` now calls `JWTService::setContext()` before creating authentication providers, ensuring the JWT service has access to the application context during token operations.

### Notes

- Patch release. No breaking changes.

---

## [1.30.0] - 2026-02-09 — Diphda

Unified exception handling: consolidated two overlapping exception handlers into a single source of truth.

### Changed

- **Exception handler consolidation**: The modern `Handler` (`src/Http/Exceptions/Handler.php`) is now the single source of truth for exception rendering, reporting, and event dispatch. The legacy `ExceptionHandler` (`src/Exceptions/ExceptionHandler.php`) has been reduced from 1041 lines to a ~250-line thin bootstrap shim that registers PHP's global handlers and delegates to the DI-managed `Handler`.

- **Channel-based log routing**: `Handler::report()` now routes exceptions to named log channels (`auth`, `database`, `security`, `http`, `ratelimit`, `extensions`, `api`, `http_client`, `permissions`, `framework`) via `resolveLogChannel()`. Previously this logic was duplicated in both handlers.

- **Optimized report context**: `Handler::buildReportContext()` produces lightweight context (URI, method, IP only) for high-frequency exceptions (validation, 404) and full context (headers, memory, timing) for others. Replaces the legacy handler's three separate context-building methods.

- **Framework boot wiring**: `ExceptionHandler::register()` is now called at the top of `Framework::boot()` (before Phase 1) so PHP errors during early bootstrap are caught. After the container is built, `ExceptionHandler::setHandler()` wires the DI instance into the global handlers. The previous `setContext()` call is removed.

### Added

- **`Handler::logError()`**: Convenience method for callers outside the middleware pipeline (used by `SecureErrorResponse`). Logs with channel routing and framework/application classification.
- **`Handler::handleForTest()`**: Renders an exception and captures the response array for test assertions without producing output.
- **`Handler::mapChannel()`**: Public API for registering custom exception-to-channel mappings.
- **`Handler::setVerboseContext()`**: Toggle between full and lightweight context building.
- **`Handler::setTestMode()` / `getTestResponse()`**: Test infrastructure moved from the legacy handler to the modern Handler.
- **`ExceptionHandler::setHandler()`**: Static method to inject the DI-managed Handler into the global bootstrap shim.
- **`ExceptionHandler::minimalResponse()`**: Fallback JSON response for errors that occur before the Handler is available.

### Removed

- **Legacy rendering chain**: The `ExceptionHandler::handleException()` method no longer contains its own if/elseif chain for 10+ exception types — all rendering delegates to `Handler`.
- **Duplicate context building**: `buildContextFromRequest()`, `getOptimizedContext()`, `getLightweightContext()`, `buildBasicContext()`, `getFilteredHeaders()`, `getRateLimitInfo()`, `getRequestBodyInfo()` removed from legacy handler (absorbed into `Handler::buildReportContext()`).
- **Duplicate classification**: `isFrameworkException()` and `$channelMap` removed from legacy handler (moved to `Handler`).
- **`ExceptionHandler::setContext()`**: Now a no-op — Handler receives dependencies via DI.
- **`ExceptionHandler::setEventDispatcher()`**: Removed — Handler gets events via DI constructor.
- **`sanitizeErrorMessage()`**: Removed from legacy handler — modern Handler's render paths handle message safety.
- **`outputJsonResponse()`**: Removed — Handler returns `Response` objects.
- **`getCurrentUserFromRequest()`**: Removed — audit logging belongs in a reporter callback.

### Notes

- No breaking changes to the public API. `ExceptionHandler::logError()`, `setTestMode()`, `getTestResponse()`, `setLogger()` remain as static methods and delegate internally.
- `ExceptionHandler::setContext()` is now a no-op. Code calling it will continue to work but can be removed.
- Extension imports updated: payvia, email-notification, entrada, and aegis extensions migrated from deleted `Glueful\Exceptions\*` bridge classes to modern `Glueful\Http\Exceptions\*` namespaces.

---

## [1.29.0] - 2026-02-07 — Capella

Queue system overhaul: leaf worker mode, config normalization, distributed lock fix, and env-driven queue presets.

### Added

- **Leaf worker mode** (`queue:work process`): Spawned workers now execute jobs directly in-process via a dedicated `process` action instead of recursively invoking the manager. Supports `--sleep`, `--max-jobs`, `--max-runtime`, `--max-attempts`, `--stop-when-empty`, `--with-monitoring`, and `--emit-heartbeat` options.
- **ProcessManager `stop()` API**: New `stop(string $workerId, int $timeout = 30): bool` method for stopping and removing a worker from manager state in a single call.
- **Queue presets**: Seven env-driven queue configurations in `config/queue.php` — `critical`, `maintenance`, `default`, `high`, `emails`, `reports`, `notifications` — each with tunable workers, memory, timeout, max jobs, priority, and per-queue autoscale toggle.
- **Schedule queue env vars**: `schedule.php` now uses `SCHEDULE_QUEUE_CRITICAL`, `SCHEDULE_QUEUE_MAINTENANCE`, `SCHEDULE_QUEUE_NOTIFICATIONS`, `SCHEDULE_QUEUE_SYSTEM` instead of hardcoded queue names.
- **Top-level queue env toggles**: `QUEUE_PROCESS_ENABLED` and `QUEUE_AUTO_SCALING` added to `.env.example` for operator control.

### Changed

- **ProcessFactory leaf command**: `buildWorkerCommand()` now spawns `php glueful queue:work process --queue=...` instead of recursively calling the manager action.
- **ProcessManager config normalization**: Constructor resolves `max_workers` from `max_workers` or `max_workers_global` with fallback to `10`, then forces the canonical key.
- **AutoScaleCommand config wiring**: `initializeServices()` builds normalized config objects for both `ProcessManager` and `AutoScaler` — top-level `enabled` from `auto_scaling.enabled`, structured `auto_scale.*` thresholds, and `limits.max_workers_per_queue` from process config.
- **WorkCommand stop path**: `executeStop()` now calls `ProcessManager::stop()` instead of reaching into `WorkerProcess` directly, keeping the manager's internal state consistent.

### Fixed

- **Status payload missing runtime**: `ProcessManager::getStatus()` now includes `'runtime' => $worker->getRuntime()`, fixing the `formatDuration()` display in worker status output.
- **Distributed lock scoped per-host**: Lock key changed from `queue:manager:{queue}:{hostname}` to `queue:manager:{queue}` so the lock is truly shared across hosts in distributed deployments.
- **Queue naming inconsistency**: Hardcoded queue names in `schedule.php` replaced with env-backed variables matching `queue.php` presets. `emails` and `reports` queue `auto_scale` changed from hardcoded `false` to `env()` wrappers for consistency.

### Notes

- No breaking changes. Existing `queue:work` (manager mode) behavior is unchanged — it now spawns leaf workers internally.
- Auto-scaling is default-off for all queue presets. Enable per-queue via `*_QUEUE_AUTO_SCALE=true` env vars.

---

## [1.28.3] - 2026-02-07 — Bellatrix (Patch)

Fix CLI option shortcut collision with Symfony Console's reserved `-q` (`--quiet`).

### Fixed

- **Queue WorkCommand `-q` shortcut collision**: `--queue` option used `-q` as shortcut, which conflicts with Symfony Console's built-in `--quiet` global option. Changed shortcut to `null`. This caused `LogicException: An option with shortcut "q" already exists` when running `php glueful queue:work`.

- **Dev ServerCommand `-q` shortcut collision**: Same `-q` conflict on the `--queue` option. Changed shortcut to `null`.

- **Cache MaintenanceCommand `-q` shortcut collision**: Same `-q` conflict on the `--queue` option. Changed shortcut to `null`.

### Notes

- No breaking changes. Users who were passing `--queue` by full name are unaffected. The `-q` shortcut was never usable because it always collided with Symfony's `--quiet`.

---

## [1.28.2] - 2026-02-07 — Bellatrix (Patch)

CLI migration commands now properly discover extension migrations. PostgreSQL schema introspection is now schema-safe.

### Fixed

- **Container self-registration**: `ContainerFactory::create()` now registers the built container under `ContainerInterface` so that autowiring can inject it into CLI commands. Previously, CLI commands that received the container via constructor DI could not resolve `ContainerInterface` from the container itself.

- **Migration command DI wiring**: `RunCommand`, `StatusCommand`, and `RollbackCommand` constructors now accept optional `ContainerInterface` and `ApplicationContext` parameters and forward them to `BaseCommand`. When the framework boots these commands via the DI container, they receive the fully-configured container (with extension-registered migration paths) instead of creating a fresh one.

- **PostgreSQL schema-safe introspection**: `PostgreSQLSqlGenerator` no longer hardcodes `public` schema. All introspection queries now follow the active schema via `current_schema()`:
  - `tableExistsQuery()`, `columnExistsQuery()`, `getTableSchemaQuery()`, `getTablesQuery()` filter by `current_schema()`
  - `getTableColumns()` information_schema query scoped with `table_schema = current_schema()`
  - Primary key and unique constraint queries (`pg_constraint`/`pg_class`) join `pg_namespace` and filter `nspname = current_schema()`
  - Index query (`pg_index`) joins `pg_namespace` and filters `current_schema()`
  - Foreign key query scoped with schema-aware joins (`kcu.constraint_schema`, `rc.constraint_schema`, `ccu.constraint_schema`) and `table_schema = current_schema()`

### Notes

- No breaking changes. Fixes `php glueful migrate:run`, `migrate:status`, and `migrate:rollback` not seeing migrations registered by extensions via `loadMigrationsFrom()`.
- Root cause: CLI commands were constructing a new container in `BaseCommand::__construct()` when no container was injected, losing the migration paths that extensions had registered during boot.
- PostgreSQL fix enables correct behavior in multi-tenant setups and any deployment using non-`public` schemas.

---

## [1.28.1] - 2026-02-06 — Bellatrix (Patch)

Route stability fixes: Resolved route prefix leakage across extensions and cache-aware route registration.

### Fixed

- **Router group stack cleanup**: `Router::group()` now uses `try/finally` to ensure `groupStack` and `middlewareStack` are always cleaned up, even when exceptions occur inside group callbacks. Previously, an exception inside a nested route group would leave stale prefixes on the stack, causing all subsequent route registrations to inherit incorrect path prefixes.

- **Cache-aware static route registration**: Router now tracks when routes were pre-loaded from cache and allows extensions to overwrite cached route entries instead of throwing `LogicException("Route already defined")`. The `RouteCache` signature does not include extension route files, so extensions must re-register their routes on every request — this fix prevents the duplicate detection from blocking that re-registration.

- **Dynamic route cache deduplication**: When routes are loaded from cache, dynamic route re-registration now replaces the cached entry in both `dynamicRoutes` and `routeBuckets` instead of appending a duplicate, preventing stale handlers from taking priority and eliminating performance overhead from doubled route entries.

### Notes

- No breaking changes. Stability patch for applications using route caching with extensions.
- Root cause was a combination of: (1) missing `try/finally` in `Router::group()`, and (2) `RouteCache` not tracking extension route files in its signature, causing extensions to conflict with cached routes on subsequent requests.

---

## [1.28.0] - 2026-02-05 — Bellatrix

Route caching support: Refactored controllers to use cacheable route syntax.

### Changed

#### ResourceController Refactoring

- **Removed wrapper methods**: Eliminated redundant wrapper pattern for cleaner code
  - Removed: `listResources`, `showResource`, `createResource`, `updateResource`, `deleteResource`, `bulkDeleteResources`, `bulkUpdateResources`

- **Renamed methods to RESTful conventions**:
  - `get()` → `index()` - List resources with pagination
  - `getSingle()` → `show()` - Get single resource by UUID
  - `post()` → `store()` - Create new resource
  - `put()` → `update()` - Update existing resource
  - `delete()` → `destroy()` - Delete resource
  - New: `destroyBulk()` - Bulk delete resources
  - New: `updateBulk()` - Bulk update resources

- **Methods now accept Request directly**: All public methods accept `Symfony\Component\HttpFoundation\Request` and extract parameters from `$request->attributes`

- **Added imports**: `Glueful\Helpers\RequestHelper` and `Symfony\Component\HttpFoundation\Request`

#### Route Definitions (resource.php)

- Updated all routes to use controller syntax `[Controller::class, 'method']` instead of closures
- Routes are now fully cacheable for improved performance

### Breaking Changes

- **Method signature changes**: If you extended `ResourceController` and overrode methods, update to new signatures:

  ```php
  // Before
  public function get(array $params, array $queryParams)

  // After
  public function index(Request $request): Response
  ```

- **Route handler references**: Any code referencing old method names must be updated

#### Route Caching Infrastructure

- **RouteCompiler validation methods**: Added handler validation to detect non-cacheable routes
  - `validateHandlers()`: Validates all routes for caching compatibility
  - `hasClosures()`: Checks if validation issues contain closure handlers
  - `getClosureRoutes()`: Returns list of routes using closure handlers
  - Warns developers about closure handlers that prevent caching

- **RouteCache closure detection**: Enhanced cache management with closure awareness
  - `cacheContainsClosures()`: Detects closures in cached routes
  - Automatically invalidates cache when closures are detected
  - Logs warnings to help identify routes needing conversion

### Notes

- Controller methods now follow Laravel-style naming conventions (index, show, store, update, destroy)
- The `BulkOperationsTrait` methods (`bulkDelete`, `bulkUpdate`) remain unchanged as internal helpers
- Route caching can significantly improve application performance by avoiding route file parsing on each request
- Use `./glueful route:debug` to identify routes still using closure syntax

---

## [1.27.0] - 2026-02-04 — Avior

Developer experience improvements: new CLI commands, route cache signatures, transaction callbacks, and extension management.

### Added

#### New CLI Commands

- **`doctor`** (`System/DoctorCommand.php`): Quick health checks for local development
  - Checks environment, app key, cache, database, route cache, and storage permissions
  - Provides pass/fail status with detailed messages

- **`env:sync`** (`System/EnvSyncCommand.php`): Sync `.env.example` from config
  - Scans `config/*.php` for `env()` usage
  - Updates `.env.example` with discovered variables
  - `--apply` option creates/updates `.env` with missing keys

- **`route:debug`** (`Route/DebugCommand.php`): Dump resolved routes
  - Lists all routes with middleware and handlers
  - Filter by `--method`, `--path`, or `--name`

- **`route:cache:clear`** (`Route/CacheClearCommand.php`): Clear route cache
- **`route:cache:status`** (`Route/CacheStatusCommand.php`): Show route cache status and signature

- **`cache:inspect`** (`Cache/InspectCommand.php`): Inspect cache driver and extension status
  - Shows driver configuration, PHP extension availability, and runtime stats

- **`test:watch`** (`Test/WatchCommand.php`): Run tests on file changes
  - File watcher with configurable polling interval
  - `--command` to specify test command (default: `composer test`)

- **`dev:server`** (`Dev/ServerCommand.php`): Development server alias

#### Database Transaction Callbacks

- **`Connection::afterCommit(callable)`**: Register callback to execute after transaction commits
  - Use cases: search index updates, cache invalidation, event dispatching
  - Callbacks promoted to parent level for nested transactions (savepoints)
  - Executes immediately if not in transaction

- **`Connection::afterRollback(callable)`**: Register callback to execute after rollback
  - Callbacks discarded if nested transaction rolls back

- **Shared TransactionManager**: `Connection::getTransactionManager()` returns shared instance
  - Ensures transaction state and callbacks tracked across all QueryBuilders

### Changed

#### Extensions Enable/Disable Commands

- **EnableCommand**: Now edits `config/extensions.php` instead of only printing instructions
  - Resolves extension by slug or FQCN using ExtensionManager metadata
  - Inserts provider class into the `'enabled'` array using regex-based editing
  - Idempotent: no-op with message if already enabled
  - Warns if `'only'` mode is configured (enabled list ignored)
  - Development-only: blocks execution in production environment

- **DisableCommand**: Comments out provider line instead of removing it
  - Safer approach preserves trailing commas and prevents empty array issues
  - Detects already-commented entries to avoid double-commenting

- **New options**: `--dry-run` (preview), `--backup` (create .bak file)

#### Route Cache Improvements

- **Signature-based invalidation**: Replaced TTL-based caching with content-hash signatures
  - SHA-256 hash of route file paths, mtimes, and sizes
  - Cache invalidates when any source file changes
  - Works consistently across all environments

- **RouteCache API additions**:
  - `getSignature()`: Get current computed signature
  - `getCachedSignature()`: Get signature from cache file
  - `getSourceFiles()`: List all route source files
  - `getCacheFilePath()`: Get cache file path

- **RouteCompiler**: Now includes signature in compiled cache output

#### Application Lifecycle

- **RequestLifecycle integration**: `Application` now calls `beginRequest()` and `endRequest()`
  - Enables proper cleanup for long-running servers (RoadRunner, Swoole)

- **Framework improvements**:
  - Dotenv loading uses `DOTENV_LOADED` flag to prevent double-loading
  - Route caching controlled by `ROUTE_CACHE` env var (default: true)
  - No longer production-only

### Notes

- All new commands use `#[AsCommand]` attribute for auto-discovery
- Transaction callbacks are compatible with the Meilisearch extension's `afterCommit()` pattern
- Route cache signature ensures deploy-time invalidation without manual cache clearing

---

## [1.26.0] - 2026-01-31 — Atria

Fixed extension discovery reliability and improved ExtensionManager efficiency.

### Fixed

#### Extension Discovery Fallback

- **PackageManifest**: Now falls back to `installed.json` when `installed.php` doesn't yield providers
  - Composer's `installed.php` is optimized for speed but may omit the `extra` field in some configurations
  - `installed.json` contains complete package metadata including the `glueful.provider` specification
  - Discovery now tries `installed.php` first, falls back to `installed.json` if no providers found

#### ExtensionManager Lazy Discovery

- **getProviders()**: Added lazy auto-discovery for CLI commands that create their own container
  - Commands calling `getProviders()` without explicit `discover()` now auto-discover extensions
  - Prevents empty provider lists in documentation generation and other CLI tools

### Changed

- **ExtensionManager**: Added `$discovered` flag to prevent redundant discovery
  - `discover()` now sets flag immediately to ensure it runs exactly once
  - `getProviders()` checks `!$this->discovered` instead of checking empty providers array
  - Prevents unnecessary re-discovery when zero extensions are legitimately installed

---

## [1.25.0] - 2026-01-31 — Ankaa

Enhanced RouteManifest with automatic discovery of multiple application route files, enabling domain-driven route organization.

### Added

#### Multi-File Route Discovery

- **Auto-discovery**: All `*.php` files in the application's `routes/` directory are automatically discovered and loaded
- **Alphabetical loading**: Route files are sorted and loaded in alphabetical order for deterministic behavior
- **Exclusion patterns**: Files starting with underscore (`_helpers.php`, `_shared.php`) are excluded as partials/includes
- **Double-load prevention**: Tracks loaded files to prevent duplicate route registration

#### Route Loading Priority

- **Application routes first**: App routes load before framework routes for highest priority matching
- **Framework fallback**: Generic framework routes (e.g., `/{resource}/{uuid}`) act as fallbacks
- **Flexible prefixing**: Application controls its own route prefixes (no auto-wrapping)

#### Domain-Driven Route Organization

Applications can now split large route files into domain-specific files:

```
routes/
├── api.php           # Main/shared routes
├── identity.php      # Auth, profile, preferences
├── parps.php         # Domain-specific routes
├── social.php        # Follow, block
├── engagement.php    # Reactions, comments
└── _helpers.php      # Shared helpers (excluded)
```

### Changed

- **RouteManifest::generate()**: Now returns `app_routes_dir` and `app_routes_exclude` instead of `core_routes`
- **RouteManifest::load()**: Calls new `loadAppRoutes()` method for auto-discovery
- **RouteManifest::reset()**: Now clears loaded files tracking for test isolation

---

## [1.24.0] - 2026-01-31 — Alpheratz

Comprehensive encryption service providing secure, easy-to-use AES-256-GCM encryption for strings, files, and database fields with key rotation support.

### Added

#### Encryption Service Core

- **EncryptionService** (`src/Encryption/EncryptionService.php`):
  - AES-256-GCM authenticated encryption (industry standard)
  - Random 12-byte nonce per encryption (prevents ciphertext repetition)
  - 16-byte authentication tag (tamper detection)
  - Key ID in output format for O(1) key lookup during rotation
  - Self-identifying output format: `$glueful$v1$<key_id>$<nonce>$<ciphertext>$<tag>`

- **String encryption methods**:
  - `encrypt($value, $aad)` - Encrypt UTF-8 strings with optional AAD
  - `decrypt($encrypted, $aad)` - Decrypt with AAD validation
  - `encryptBinary($bytes, $aad)` - Encrypt arbitrary binary data
  - `decryptBinary($encrypted, $aad)` - Decrypt binary data
  - `isEncrypted($value)` - Detect encrypted strings by format

- **File encryption methods**:
  - `encryptFile($source, $dest)` - Encrypt entire files
  - `decryptFile($source, $dest)` - Decrypt encrypted files
  - `encryptStream($inputStream)` - Stream-based encryption

- **Key management**:
  - `rotateKey($newKey)` - Rotate to a new encryption key
  - `encryptWithKey($value, $key, $aad)` - Encrypt with specific key
  - `decryptWithKey($encrypted, $key, $aad)` - Decrypt with specific key

#### AAD (Additional Authenticated Data) Support

- Context binding prevents cross-field attacks
- Encrypting with `aad: 'user.ssn'` requires same AAD for decryption
- Prevents copying encrypted SSN to API key field (AAD mismatch = decryption failure)

#### Key Rotation Support

- **Previous keys configuration**: `encryption.previous_keys` array in config
- **O(1) key lookup**: Key ID in ciphertext enables direct lookup (no trial decryption)
- **Seamless migration**: Old data decrypts with previous keys, new data uses current key

#### Exception Classes

- **EncryptionException** (`src/Encryption/Exceptions/EncryptionException.php`): Base exception class
- **DecryptionException**: Decryption failures (wrong key, tampered data, invalid format)
- **InvalidKeyException**: Key validation errors (wrong length, invalid base64)
- **KeyNotFoundException**: Missing or unconfigured encryption key

#### Base64 Key Support

- Keys can use `base64:` prefix for safe storage in environment files
- Example: `APP_KEY=base64:AbCdEfGhIjKlMnOpQrStUvWxYz012345678901234=`
- Automatically decoded during service initialization

#### CLI Commands

- **`encryption:test`** (`src/Console/Commands/Encryption/TestCommand.php`):
  - Verifies encryption service is working correctly
  - Runs 6 self-tests: basic encryption, binary, AAD binding, tamper detection, random nonce, isEncrypted detection
  - Clear pass/fail output with error details

- **`encryption:file`** (`src/Console/Commands/Encryption/FileCommand.php`):
  - Encrypt or decrypt files from command line
  - Usage: `php glueful encryption:file encrypt /path/to/file`
  - Options: `--force` (overwrite), `--delete-source` (remove original)
  - Auto-generates destination with `.enc` extension

- **`encryption:rotate`** (`src/Console/Commands/Encryption/RotateCommand.php`):
  - Re-encrypt database columns with current key
  - Usage: `php glueful encryption:rotate --table=users --columns=ssn,api_secret`
  - Options: `--batch-size` (default 100), `--dry-run` (preview changes), `--primary-key`
  - Progress reporting with summary statistics

#### Configuration

- **`config/encryption.php`**:
  - `key` - Primary encryption key (from `APP_KEY` env)
  - `cipher` - Algorithm (AES-256-GCM only)
  - `previous_keys` - Array of old keys for rotation (from `APP_PREVIOUS_KEYS` env)
  - `files.chunk_size` - Streaming chunk size (default 64KB)
  - `files.extension` - Encrypted file extension (default `.enc`)

#### Test Coverage

- **EncryptionServiceTest** (`tests/Unit/Encryption/EncryptionServiceTest.php`): 32 tests covering:
  - Core encryption format and round-trip validation
  - Random nonce generation (different output each time)
  - Wrong key and tampered data detection
  - Invalid format handling
  - AAD binding (same AAD, wrong AAD, missing AAD, context swapping prevention)
  - Key validation (missing, too short, too long, base64 prefixed, invalid base64)
  - Binary data handling (non-UTF8 bytes, UTF8 rejection)
  - Key rotation (previous key via key ID, key not found, rotate method)
  - File encryption (create output, restore original, large files, missing source)
  - Custom key encryption methods
  - Error handling for corrupted ciphertext

### Documentation

- **Implementation plan**: `docs/implementation-plans/encryption-service.md` marked as Implemented
- Comprehensive API documentation with usage examples
- Key rotation workflow documentation
- Database column sizing guide for encrypted fields

## [1.23.0] - 2026-01-31 — Aldebaran

Enhanced blob storage system with visibility controls, signed URLs for secure temporary access, and comprehensive test coverage.

### Added

#### Blob Visibility Support

- **Per-blob visibility**: Blobs can now be marked as `public` or `private` individually
  - Upload requests accept `visibility` parameter (`public` or `private`)
  - Defaults to configured `uploads.default_visibility` (private by default)
  - Public blobs accessible without auth (unless global access is `private`)
  - Private blobs require authentication or valid signed URL
- **Database schema**: Added `visibility` column to `blobs` table with index
- **BlobRepository**: Updated default fields to include `visibility` and `storage_type`

#### Signed URL Support

- **SignedUrl helper class** (`src/Support/SignedUrl.php`):
  - HMAC-based URL signing with configurable secret and algorithm
  - Time-limited access with customizable TTL (default 1 hour, max 7 days)
  - Supports additional query parameters in signed URLs
  - Validates signatures and expiration timestamps
  - Falls back to `APP_KEY` if no dedicated secret configured
- **New endpoint**: `POST /blobs/{uuid}/signed-url` generates temporary access URLs
  - Requires authentication
  - Optional `ttl` query parameter to customize expiration
  - Returns signed URL, expiration time, and expiration timestamp
- **Automatic validation**: Private blob retrieval accepts signed URLs as alternative to auth

#### Configuration Options

- **uploads.default_visibility**: Set default visibility for new uploads (`public` or `private`)
- **uploads.signed_urls.enabled**: Enable/disable signed URL generation (default: true)
- **uploads.signed_urls.secret**: Dedicated secret for URL signing (falls back to APP_KEY)
- **uploads.signed_urls.ttl**: Default TTL in seconds (default: 3600)

#### Test Coverage

- **SignedUrlTest** (`tests/Unit/Support/SignedUrlTest.php`): 17 tests covering:
  - URL generation and validation
  - Expiration handling
  - Signature tampering detection
  - Parameter inclusion and validation
  - Different secrets producing different signatures
  - Port and existing query param handling
- **UploadControllerTest** (`tests/Unit/Controllers/UploadControllerTest.php`): 38 tests covering:
  - Resize parameter parsing (width, height, quality, format, fit)
  - Cache key generation and consistency
  - MIME type detection and format conversion
  - Access control logic for private/public/upload_only modes
  - Path prefix building and sanitization
  - Disk resolution from blob metadata
  - Cache-Control header generation
  - Visibility resolution logic

### Changed

- **UploadController**: Enhanced with visibility-aware access control
  - `checkBlobAccess()` method validates visibility, auth, and signed URLs
  - `hasValidSignature()` method verifies signed URL parameters
  - Upload response now includes `visibility` field
- **routes/blobs.php**: Added signed URL generation endpoint with auth middleware
- **config/uploads.php**: Added `default_visibility` and `signed_urls` configuration sections

### Fixed

- **Blob access control**: Now properly respects per-blob visibility settings combined with global access mode

## [1.22.0] - 2026-01-30 — Achernar

Major refactoring release replacing global state with explicit dependency injection via `ApplicationContext`. This release improves testability, enables multi-app support, and prepares the framework for long-running server environments (Swoole, RoadRunner).

### Added

#### Console Command Auto-Discovery

- **Automatic command registration**: Commands are now auto-discovered from `src/Console/Commands/` directory
  - Scans for classes with `#[AsCommand]` attribute
  - Skips abstract classes automatically
  - No manual registration required - just create a command file
- **Production caching**: Cached manifest for fast startup in production
  - Auto-generated on first production run
  - Zero overhead after initial cache
- **New CLI command**: `commands:cache` for cache management
  - `php glueful commands:cache` - Generate cache
  - `php glueful commands:cache --clear` - Clear cache
  - `php glueful commands:cache --status` - Show cache info
- **Removed duplication**: Eliminated duplicate command lists from `Application.php` and `ConsoleProvider.php`

#### ApplicationContext Dependency Injection

- **Explicit context parameter**: All helper functions now require `ApplicationContext` as first parameter:
  - `config($context, $key, $default)` - Get configuration values
  - `app($context, $id)` - Resolve services from container
  - `base_path($context, $path)` - Get base path
  - `storage_path($context, $path)` - Get storage path
  - `container($context)` - Get DI container
  - `auth($context)` - Get authentication guard
  - `image($context, $source)` - Get image processor

- **QueueContextHolder** (`src/Events/QueueContextHolder.php`): New class to hold queue context, replacing deprecated static trait properties (PHP 8.3 compatibility)

- **PHPStan banned_code rule**: Added rule in `phpstan.neon` to prevent `$GLOBALS` usage in new code

#### Service Provider Updates

- **ServiceProvider interface**: `register()` and `boot()` methods now receive `ApplicationContext` parameter
- **BaseExtension**: Extension `boot()` method receives `ApplicationContext` for proper DI access

### Changed

#### Authentication Services

- **AuthenticationService**: Refactored to use `ApplicationContext` for all container and config access
- **SessionStore**: Updated to resolve dependencies via context injection
- **TokenManager**: Converted static caches to instance-based with context support
- **JwtAuthenticationProvider**: Added context-aware configuration loading
- **SessionCacheManager**: Updated for explicit context dependency

#### Core Services

- **ResolvesSessionStore trait**: Simplified to provide default `getContext()` method, removing redundant `method_exists()` checks
- **CacheFactory**: Updated Redis/Memcached configuration to use context
- **CoreProvider**: Refactored logging and service registration for context injection
- **ImageProvider**: Simplified config loading with helper closure pattern

#### Console Commands

- All scaffold and system commands updated to use `$this->getContext()` for configuration access
- Improved output formatting in Database/StatusCommand, Extensions/ListCommand, and others

#### Routes

- Route files (`auth.php`, `docs.php`, `health.php`, `resource.php`) updated to receive and use `ApplicationContext`

### Fixed

#### PHP 8.3 Compatibility

- **InteractsWithQueue trait**: Fixed deprecated static trait method/property access by moving context storage to `QueueContextHolder` class

#### PHPStan Errors

- **ErrorResponseDTO**: Fixed duplicate `$context` property declaration, renamed array context to `$errorContext`
- **SendNotification job**: Fixed visibility mismatch (`private` → `protected`) for `$context` property
- **AuthFailureTracker**: Added missing return statement in `createCacheInstance()` method

#### PHPCS Line Length Violations

- Fixed 25+ files with lines exceeding 120 characters:
  - `CacheFactory.php`, `CoreProvider.php`, `ImageProvider.php`
  - `JwtAuthenticationProvider.php`, `RouteManifest.php`
  - `helpers.php`, `Database/StatusCommand.php`
  - `Extensions/ListCommand.php`, `Extensions/ClearCommand.php`
  - `OpenApiDocsCommand.php`, `ModelCommand.php`, `CreateListenerCommand.php`

#### Test Suite

- **ServiceProviderTest**: Updated `TestServiceProvider` method signatures to match parent class
- **RouterTest**: Added `ApplicationContext` initialization for `RouteCache`
- **AttributeRouteLoaderTest**: Fixed test container to provide `ApplicationContext`
- **RouterIntegrationTest**: Proper context setup for route cache testing
- **CliIntegrationTest**: Skip tests gracefully when database not configured

### Removed

- **ConfigurationCache static class**: Functionality moved to `ApplicationContext::getConfig()`
- **Legacy phpstan.neon excludes**: Removed references to non-existent files (`bootstrap.php`, `index.php`, `apiDefinitionLoader.php`, etc.)

### Migration Guide

#### Updating Helper Function Calls

```php
// Before (1.21.x)
$value = config('app.name');
$service = app(MyService::class);
$path = base_path('storage');

// After (1.22.0)
$value = config($context, 'app.name');
$service = app($context, MyService::class);
$path = base_path($context, 'storage');
```

#### Updating Service Providers

```php
// Before (1.21.x)
class MyProvider extends ServiceProvider
{
    public function register(): void { }
    public function boot(): void { }
}

// After (1.22.0)
class MyProvider extends ServiceProvider
{
    public function register(ApplicationContext $context): void { }
    public function boot(ApplicationContext $context): void { }
}
```

#### Updating Extensions

```php
// Before (1.21.x)
class MyExtension extends BaseExtension
{
    public function boot(): void
    {
        $setting = config('my.setting');
    }
}

// After (1.22.0)
class MyExtension extends BaseExtension
{
    public function boot(ApplicationContext $context): void
    {
        $setting = config($context, 'my.setting');
    }
}
```

---

## [1.21.0] - 2026-01-24 — Mira

Feature release refactoring the file upload system with improved architecture, pure PHP media metadata extraction, and enhanced configurability.

### Added

#### File Uploader Refactoring (`src/Uploader/`)

- **ThumbnailGenerator**: New dedicated class for thumbnail creation:
  - Uses ImageProcessor (Intervention Image) for high-quality thumbnail generation
  - Configurable width, height, and quality settings via config or method parameters
  - Configurable supported formats (JPEG, PNG, GIF, WebP by default)
  - Configurable thumbnail subdirectory for organized storage
  - `generate()` - Create thumbnails with automatic storage
  - `supports()` - Check if MIME type supports thumbnail generation
  - `getSupportedFormats()` - Get list of supported formats

- **MediaMetadataExtractor**: New class for extracting media metadata using getID3:
  - Pure PHP implementation - no external binaries required (removed ffprobe dependency)
  - Supports images, audio, and video files
  - `extract()` - Extract metadata from any media file
  - Falls back gracefully when getID3 is not installed or file type unsupported

- **MediaMetadata**: New readonly value object for type-safe metadata:
  - Properties: `type`, `width`, `height`, `durationSeconds`
  - Helper methods: `isImage()`, `isVideo()`, `isAudio()`, `hasDimensions()`
  - `getAspectRatio()` - Calculate aspect ratio from dimensions
  - `getFormattedDuration()` - Format duration as HH:MM:SS
  - `toArray()` - Convert to array representation

- **FileUploader Enhancements**:
  - New `uploadMedia()` method for media files with automatic thumbnail generation
  - `maybeGenerateThumbnail()` checks global config toggle before generating
  - Simplified internal code by delegating to new specialized classes

#### Configuration

- **filesystem.uploader**: New uploader configuration section in `config/filesystem.php`:
  - `thumbnail_enabled` - Global toggle for thumbnail generation (env: `THUMBNAIL_ENABLED`)
  - `thumbnail_width` - Default thumbnail width (env: `THUMBNAIL_WIDTH`, default: 400)
  - `thumbnail_height` - Default thumbnail height (env: `THUMBNAIL_HEIGHT`, default: 400)
  - `thumbnail_quality` - JPEG quality 1-100 (env: `THUMBNAIL_QUALITY`, default: 80)
  - `thumbnail_formats` - Array of MIME types supporting thumbnails (null = defaults)
  - `thumbnail_subdirectory` - Subdirectory for thumbnails (env: `THUMBNAIL_SUBDIRECTORY`, default: 'thumbs')
  - `allowed_mime_types` - Allowed upload MIME types (null = defaults)

#### Documentation

- **config/storage.php**: Added installation instructions for optional Flysystem adapters:
  - S3/MinIO/DigitalOcean Spaces/Wasabi: `league/flysystem-aws-s3-v3`
  - Google Cloud Storage: `league/flysystem-google-cloud-storage`
  - Azure Blob Storage: `league/flysystem-azure-blob-storage`
  - SFTP: `league/flysystem-sftp-v3`
  - FTP: `league/flysystem-ftp`

- **docs/content/3.features/file-uploads.md**: Updated documentation:
  - Added storage backend installation instructions
  - Added "Media Uploads" section with `uploadMedia()` examples
  - Added thumbnail configuration documentation
  - Added metadata extraction with getID3 documentation
  - Updated Image Gallery example to use new API

### Changed

- **FileUploader**: Refactored to use new ThumbnailGenerator and MediaMetadataExtractor classes
- **Dependencies**: Added `james-heinrich/getid3: ^1.9` for pure PHP media metadata extraction

### Removed

- **ffprobe dependency**: Removed shell_exec calls to ffprobe for video duration extraction
- **Legacy thumbnail code**: ~200 lines of thumbnail generation code moved to ThumbnailGenerator

### Fixed

- **FileUploader PHPStan/Intelephense errors**:
  - Fixed undefined constant `ALLOWED_MIME_TYPES` → `DEFAULT_ALLOWED_MIME_TYPES`
  - Added `(bool)` casts for mixed types in boolean context
  - Split long lines (740-742, 856) for readability
  - Changed `finfo_close()` to OOP style `new \finfo()` (deprecated in PHP 8.1)
  - Removed deprecated `imagedestroy()` calls (GdImage auto-freed in PHP 8.0+)

### Configuration Examples

```php
// Disable thumbnail generation globally
// .env
THUMBNAIL_ENABLED=false

// Custom thumbnail dimensions
THUMBNAIL_WIDTH=300
THUMBNAIL_HEIGHT=300
THUMBNAIL_QUALITY=90
THUMBNAIL_SUBDIRECTORY=thumbnails

// Custom thumbnail formats in config/filesystem.php
'uploader' => [
    'thumbnail_formats' => [
        'image/jpeg',
        'image/png',
        'image/webp',
    ],
],
```

### Usage Examples

```php
use Glueful\Uploader\FileUploader;

// Upload media with automatic thumbnail generation
$uploader = new FileUploader($storage);
$result = $uploader->uploadMedia($file, 'media/images');

// Result includes:
// - file: uploaded file info
// - thumbnail: thumbnail URL (if generated)
// - metadata: MediaMetadata object with dimensions/duration

// Access metadata
$metadata = $result['metadata'];
if ($metadata->isImage()) {
    echo "Image: {$metadata->width}x{$metadata->height}";
} elseif ($metadata->isVideo()) {
    echo "Video duration: " . $metadata->getFormattedDuration();
}
```

---

## [1.20.0] - 2026-01-24 — Regulus

Minor release focusing on framework simplification by removing unused subsystems and improving API URL structure.

### Changed

#### Resource Routes URL Structure

- **Added `/data` prefix** to generic CRUD routes to avoid conflicts with custom application routes:
  - `GET /api/v1/{resource}` → `GET /api/v1/data/{table}`
  - `GET /api/v1/{resource}/{uuid}` → `GET /api/v1/data/{table}/{uuid}`
  - `POST /api/v1/{resource}` → `POST /api/v1/data/{table}`
  - `PUT /api/v1/{resource}/{uuid}` → `PUT /api/v1/data/{table}/{uuid}`
  - `DELETE /api/v1/{resource}/{uuid}` → `DELETE /api/v1/data/{table}/{uuid}`
  - Bulk operations follow same pattern: `/api/v1/data/{table}/bulk`
- **Renamed route parameter** from `{resource}` to `{table}` for clarity
- **Simplified path extraction** using `$request->attributes->get()` instead of manual parsing
- **Updated OpenAPI annotations** with new paths and "Data" tag

#### Rate Limiting Consolidation

- **Consolidated to single rate limiting system**: Removed basic rate limiting in favor of enhanced system
- **Enhanced system features**: Tier-based limits, multiple algorithms (sliding/fixed/token bucket), IETF-compliant headers
- **Updated `rate_limit` middleware alias** to point to `EnhancedRateLimiterMiddleware`

### Removed

#### Async/Fiber System

- **Removed entire `src/Async/` directory** (~30 files):
  - `FiberScheduler` - Cooperative task scheduler
  - `Promise` - Promise-style async wrapper
  - `CurlMultiHttpClient` - Parallel HTTP client
  - `AsyncStream`, `BufferedAsyncStream` - Non-blocking I/O
  - Task types: `FiberTask`, `TimeoutTask`, `DelayedTask`, `RepeatingTask`
  - Exceptions, contracts, and instrumentation
- **Removed `AsyncProvider`** service provider
- **Removed `config/async.php`** configuration file
- **Removed async helper functions** from `helpers.php`:
  - `scheduler()`, `async()`, `await()`, `await_all()`, `await_race()`
  - `async_sleep()`, `async_sleep_default()`, `async_stream()`, `cancellation_token()`
- **Removed async tests** from `tests/Unit/Async/` and `tests/Integration/Async/`
- **Removed async documentation** from docs site

#### Basic Rate Limiting System

- **Removed `src/Security/RateLimiter.php`** and related classes:
  - `AdaptiveRateLimiter`, `RateLimiterRule`, `RateLimiterDistributor`
- **Removed `RateLimiterMiddleware`** (basic version)
- **Removed `RateLimitingTrait`** from controllers
- **Removed `rate_limiter` section** from `config/security.php`
- **Removed rate limiting method calls** from controllers:
  - `ConfigController`, `MetricsController`, `HealthController`, `ExtensionsController`
  - `ResourceController`, `BulkOperationsTrait`

#### Unused Configuration

- **Removed `ENABLE_AUDIT`** from `.env.example` (audit logging uses activity_logs table directly)
- **Removed pagination config** from `.env.example` and `config/app.php` (unused, PaginationBuilder uses hardcoded defaults)

### Migration

#### Resource Routes

Update any client code or documentation referencing the old resource URLs:

```diff
- GET /api/v1/users
+ GET /api/v1/data/users

- POST /api/v1/orders
+ POST /api/v1/data/orders

- PUT /api/v1/products/abc-123
+ PUT /api/v1/data/products/abc-123
```

#### Rate Limiting

If you were using the basic rate limiting trait methods in custom controllers, remove the calls:

```diff
  public function index()
  {
-     $this->rateLimit('my_endpoint');
-     $this->requireLowRiskBehavior();
      // ... controller logic
  }
```

Rate limiting is now handled via middleware. Apply rate limits using the `rate_limit` middleware:

```php
$router->get('/endpoint', $handler)->middleware(['rate_limit:100,60']);
```

#### Async System

If you were using the async helpers (unlikely as they weren't integrated into core), migrate to:

- **Guzzle Promises** for async HTTP requests
- **Queue system** for background job processing

---

## [1.19.2] - 2026-01-24 — Canopus

Patch release consolidating ValidationException classes, improving SQL query building, and enhancing cross-database compatibility.

### Changed

#### ValidationException Consolidation

- **Removed Legacy ValidationException**: Consolidated from 3 classes to 1:
  - Removed `Glueful\Exceptions\ValidationException` (legacy)
  - Removed `Glueful\Uploader\ValidationException` (empty class)
  - All code now uses `Glueful\Validation\ValidationException`
- **Updated Files**: AuthController, ValidationHelper, ConfigController, BaseController, ControllerCommand, Handler, ExceptionHandler, FileUploader, UserRepository
- **Static Factory Pattern**: All validation throws now use `ValidationException::forField()`, `forFields()`, or `withErrors()`

#### Database Query Building Improvements

- **PaginationBuilder**: Improved regex patterns for ORDER BY and LIMIT removal:
  - Handles `LIMIT ?`, `LIMIT 10, 20` (MySQL offset syntax), `LIMIT ? OFFSET ?`
  - ORDER BY regex now safely stops at LIMIT, OFFSET, FOR UPDATE, or end of query
  - Added detection for UNION, INTERSECT, EXCEPT, CTEs (`WITH ... AS`), and window functions (`OVER`)
- **QueryValidator**: Added `schema.table` format support in table name validation
- **WhereClause**:
  - Expanded valid operators: added `IS`, `IS NOT`, `BETWEEN`, `NOT BETWEEN`, `REGEXP`, `RLIKE`, `ILIKE`
  - Added operator injection protection
  - Invalid NULL comparisons (`column > NULL`) now throw clear exceptions

#### Documentation Improvements

- **ParameterBinder**: Updated comment to reflect cross-database compatibility (not just PostgreSQL)
- **QueryBuilder**: Updated GROUP BY comment to reflect SQL standard compliance (not just PostgreSQL-specific)
- **WhereClause**: Cleaned up duplicate PHPDoc blocks

### Fixed

- **Handler.php**: Fixed PHPStan `empty()` warning using strict comparison `$errors !== []`
- **Handler.php**: Fixed Intelephense warning for dynamic `getStatusCode()` call using callable pattern
- **ValidationHelper.php**: Fixed variable shadowing in foreach loop (`$field` → `$errorField`)
- **BaseController**: Updated `validationError()` type hint to accept new error format

### Removed

- **ValidationProvider**: Removed unnecessary backwards compatibility binding for `Validator::class`
- **UserRepository**: Simplified `createValidatorInstance()` to use direct instantiation instead of DI lookup

### Migration

If you were using the legacy ValidationException directly:

```diff
- use Glueful\Exceptions\ValidationException;
+ use Glueful\Validation\ValidationException;

- throw new ValidationException('Error message');
+ throw ValidationException::forField('field', 'Error message');

- throw new ValidationException(['field' => 'error']);
+ throw ValidationException::withErrors(['field' => 'error']);
```

---

## [1.19.1] - 2026-01-22 — Canopus

Patch release simplifying API configuration by consolidating URL and version environment variables.

### Changed

- **Simplified URL Configuration**: All URLs now derive from single `BASE_URL` variable
  - Removed `API_BASE_URL` — no longer needed, use `BASE_URL` instead
  - Example: `BASE_URL=https://api.example.com` → API at `/api/v1/`, docs at `/docs/`

- **Simplified Version Configuration**: Consolidated to single `API_VERSION` variable
  - Removed `API_VERSION_FULL` — docs version now derived as `{API_VERSION}.0.0`
  - Removed `API_DEFAULT_VERSION` — use `API_VERSION` instead
  - Changed format from `API_VERSION=v1` to `API_VERSION=1` (integer)
  - The "v" prefix is added automatically in URL paths

- **Updated Files**:
  - `.env.example` — Simplified to just `BASE_URL` and `API_VERSION`
  - `config/app.php` — URLs derive from `BASE_URL`, removed `version_full`
  - `config/api.php` — Uses `API_VERSION` for versioning default
  - `config/documentation.php` — Derives version from `API_VERSION`
  - `CSRFMiddleware` — Uses `BASE_URL` for path extraction

### Migration

Update your `.env` file:

```diff
- BASE_URL=http://localhost:8000
- API_BASE_URL=http://localhost:8000
- API_VERSION=v1
- API_VERSION_FULL=1.0.0
- API_DEFAULT_VERSION=1
+ BASE_URL=http://localhost:8000
+ API_VERSION=1
```

For production with API on subdomain:

```env
BASE_URL=https://api.example.com
API_VERSION=1
```

---

## [1.19.0] - 2026-01-22 — Canopus

Feature release introducing a comprehensive Search & Filtering DSL with standardized URL query parameter syntax for filtering, sorting, and full-text search, including pluggable search engine adapters for Elasticsearch and Meilisearch integration.

### Added

#### Search & Filtering DSL (`src/Api/Filtering/`)

- **Filter Parser**: Standardized URL query parameter syntax:
  - Equality filters: `filter[status]=active`
  - Comparison operators: `filter[age][gte]=18`, `filter[price][lt]=100`
  - Array operators: `filter[status][in]=active,pending`
  - Text operators: `filter[name][contains]=john`, `filter[email][starts]=admin`
  - Null checks: `filter[deleted_at][null]`, `filter[verified_at][not_null]`
  - Range queries: `filter[price][between]=10,100`

- **14 Filter Operators** with aliases:
  - `eq` (=, equal, equals) - Equality
  - `ne` (!=, neq, not_equal) - Not equal
  - `gt` (>, greater_than) - Greater than
  - `gte` (>=, greater_than_or_equal) - Greater than or equal
  - `lt` (<, less_than) - Less than
  - `lte` (<=, less_than_or_equal) - Less than or equal
  - `contains` (like, includes) - Contains substring
  - `starts` (prefix, starts_with) - Starts with
  - `ends` (suffix, ends_with) - Ends with
  - `in` - In array
  - `nin` (not_in) - Not in array
  - `between` (range) - Between two values
  - `null` (is_null) - Is null
  - `not_null` (notnull, is_not_null) - Is not null

- **Sorting**: Multi-column sorting with direction indicators:
  - Ascending: `sort=name`
  - Descending: `sort=-created_at`
  - Multiple: `sort=-created_at,name`

- **Full-Text Search**: Database LIKE queries and search engine integration:
  - Search all fields: `search=john doe`
  - Search specific fields: `search=tutorial&search_fields=title,body`

- **QueryFilter Base Class**: Model-specific filter classes with:
  - Field whitelisting (`$filterable`, `$sortable`, `$searchable`)
  - Custom filter methods (`filterFieldName()` pattern)
  - Default sort configuration
  - Security limits (max filters, max depth)

- **PHP 8 Attributes** for controller configuration:
  - `#[Filterable]` - Define allowed filter fields
  - `#[Searchable]` - Define searchable fields
  - `#[Sortable]` - Define sortable fields

- **FilterMiddleware**: Automatic query parameter parsing into request attributes

- **OperatorRegistry**: Extensible operator registration with aliases

#### Search Engine Adapters (`src/Api/Filtering/Adapters/`)

- **SearchAdapterInterface**: Contract for search engine adapters
- **SearchResult**: Value object with pagination, total count, and timing
- **DatabaseAdapter**: SQL LIKE queries (default, no setup required)
- **ElasticsearchAdapter**: Full Elasticsearch integration (optional)
  - Multi-match queries with fuzziness
  - Boolean filters
  - Bulk indexing
  - Installation: `composer require elasticsearch/elasticsearch:^8.0`
- **MeilisearchAdapter**: Full Meilisearch integration (optional)
  - Typo-tolerant search
  - Faceted filtering
  - Installation: `composer require meilisearch/meilisearch-php:^1.0`

- **Auto-Migration**: `search_index_log` table created automatically when using search engines (follows `DatabaseLogHandler` pattern)

- **Searchable Trait** (`src/Api/Filtering/Concerns/Searchable.php`):
  - `makeSearchable()` - Index a model
  - `removeFromSearch()` - Remove from index
  - `Model::search($query)` - Static search method
  - Auto-indexing on model save (configurable)
  - Bulk indexing support

#### CLI Commands

- **scaffold:filter**: Generate QueryFilter classes
  - `php glueful scaffold:filter UserFilter`
  - `--filterable=status,role` - Define filterable fields
  - `--sortable=name,created_at` - Define sortable fields
  - `--searchable=name,email` - Define searchable fields
  - `--model=User` - Associate with model

### Changed

- **config/api.php**: Added `filtering` configuration section with search driver settings
- **composer.json**: Added `suggest` section for optional search dependencies
- **CoreProvider**: Registered `FilterParser` and `FilterMiddleware` services
- **ConsoleProvider**: Registered `FilterCommand`

### Configuration

```php
// config/api.php
'filtering' => [
    'enabled' => true,
    'filter_param' => 'filter',
    'sort_param' => 'sort',
    'search_param' => 'search',
    'max_filters' => 20,
    'max_depth' => 3,
    'allowed_operators' => ['eq', 'ne', 'gt', 'gte', 'lt', 'lte', ...],
    'search' => [
        'driver' => 'database', // database, elasticsearch, meilisearch
        'index_prefix' => '',
        'auto_index' => false,
        'elasticsearch' => ['hosts' => ['localhost:9200']],
        'meilisearch' => ['host' => 'http://localhost:7700', 'key' => null],
    ],
],
```

### Usage Examples

```php
// Controller with QueryFilter
class UserController extends Controller
{
    public function index(UserFilter $filter): Response
    {
        $users = User::query()
            ->tap(fn($q) => $filter->apply($q))
            ->paginate();

        return UserResource::collection($users);
    }
}

// Custom QueryFilter
class UserFilter extends QueryFilter
{
    protected ?array $filterable = ['status', 'role', 'created_at'];
    protected ?array $sortable = ['name', 'email', 'created_at'];
    protected array $searchable = ['name', 'email', 'bio'];
    protected ?string $defaultSort = '-created_at';

    public function filterStatus(string $value, string $operator): void
    {
        if ($value === 'any') return;
        $this->query->where('status', $value);
    }
}

// Model with Searchable trait
class Post extends Model
{
    use Searchable;
    protected array $searchable = ['title', 'body'];
}

// Search
$results = Post::search('php tutorial');
```

---

## [1.18.0] - 2026-01-22 — Hadar

Feature release introducing a comprehensive Webhooks System with event-driven integrations, subscription management, HMAC signature verification, reliable delivery with exponential backoff retry, and auto-migration for database tables, completing the first feature of Phase 3: Data Access in Priority 3 API-specific features.

### Added

#### Webhooks System (`src/Api/Webhooks/`)

- **Event-Based Subscriptions**: Subscribe to specific events or wildcard patterns:
  - Exact matching: `user.created`, `order.completed`
  - Wildcard matching: `user.*` matches `user.created`, `user.updated`, `user.deleted`
  - Global wildcard: `*` matches all events
  - Multiple event patterns per subscription

- **HMAC-SHA256 Signatures**: Stripe-style signature format for payload verification:
  - Format: `t=timestamp,v1=signature`
  - Timing-safe comparison to prevent timing attacks
  - Timestamp validation to prevent replay attacks (configurable tolerance)
  - Public `parse()` method for signature header parsing

- **Reliable Delivery System**:
  - Queue-based delivery via `DeliverWebhookJob`
  - Exponential backoff retry: 1m, 5m, 30m, 2h, 12h (configurable)
  - Maximum 5 retry attempts (configurable)
  - Uses Glueful HTTP Client (Symfony HttpClient)
  - 30-second timeout per request

- **Auto-Migration for Database Tables** (follows `DatabaseLogHandler` pattern):
  - `webhook_subscriptions` - Stores subscription configuration
  - `webhook_deliveries` - Tracks delivery attempts and responses
  - Tables created automatically on first use via `WebhookDispatcher::ensureTables()`
  - Zero configuration required

- **ORM Models**:
  - `WebhookSubscription` - Subscription management with `listensTo()` wildcard matching
  - `WebhookDelivery` - Delivery tracking with status methods (`isPending()`, `isDelivered()`, `isFailed()`, `isRetrying()`)
  - HasMany/BelongsTo relationships between models

- **Event Integration**:
  - `DispatchesWebhooks` trait for webhookable events
  - `#[Webhookable]` PHP 8 attribute for marking events
  - `WebhookEventListener` bridges application events to webhooks
  - `WebhookDispatchedEvent` fired when webhooks are queued

- **Static Facade** (`Webhook`):
  - `Webhook::dispatch('event.name', $data)` - Dispatch webhooks
  - `Webhook::subscribe(['event.*'], 'https://...')` - Create subscriptions
  - `Webhook::subscriptionsFor('event.name')` - Get matching subscriptions

- **REST API** (`WebhookController`):
  - `POST /api/webhooks/subscriptions` - Create subscription
  - `GET /api/webhooks/subscriptions` - List subscriptions (with pagination)
  - `GET /api/webhooks/subscriptions/{id}` - Get subscription details
  - `PATCH /api/webhooks/subscriptions/{id}` - Update subscription
  - `DELETE /api/webhooks/subscriptions/{id}` - Delete subscription
  - `POST /api/webhooks/subscriptions/{id}/test` - Send test webhook
  - `GET /api/webhooks/deliveries` - List deliveries (filterable by status)
  - `POST /api/webhooks/deliveries/{id}/retry` - Retry failed delivery

- **CLI Commands** (`src/Console/Commands/Webhook/`):
  - `php glueful webhook:list` - List all webhook subscriptions
  - `php glueful webhook:test <url>` - Test a webhook endpoint
  - `php glueful webhook:retry` - Retry failed webhook deliveries

- **Contracts**:
  - `WebhookDispatcherInterface` - Dispatcher contract
  - `WebhookPayloadInterface` - Payload builder contract

### Changed

- **config/api.php**: Added comprehensive `webhooks` configuration section
- **CoreProvider.php**: Registered `WebhookPayload`, `WebhookDispatcher`, `WebhookEventListener`, `WebhookController`
- **ConsoleProvider.php**: Registered webhook CLI commands
- **Application.php**: Registered webhook CLI commands

### Configuration

```php
// config/api.php
'webhooks' => [
    'enabled' => true,
    'queue' => 'webhooks',
    'connection' => null, // Use default queue connection
    'signature_header' => 'X-Webhook-Signature',
    'signature_algorithm' => 'sha256',
    'timeout' => 30,
    'user_agent' => 'Glueful-Webhooks/1.0',
    'retry' => [
        'max_attempts' => 5,
        'backoff' => [60, 300, 1800, 7200, 43200], // seconds
    ],
    'require_https' => true,
    'cleanup' => [
        'keep_successful_days' => 7,
        'keep_failed_days' => 30,
    ],
]
```

### Usage Examples

```php
// Dispatch a webhook
Webhook::dispatch('user.created', ['user' => $userData]);

// Create a subscription
$subscription = Webhook::subscribe(
    ['user.*', 'order.completed'],
    'https://example.com/webhooks'
);

// Make an event webhookable
class UserCreated extends BaseEvent
{
    use DispatchesWebhooks;

    public function webhookEventName(): string
    {
        return 'user.created';
    }

    public function webhookPayload(): array
    {
        return ['user' => $this->user];
    }
}

// Verify webhook signature (for receiving webhooks)
$isValid = WebhookSignature::verify(
    $payload,
    $request->headers->get('X-Webhook-Signature'),
    $secret,
    300 // tolerance in seconds, null to skip timestamp check
);
```

### Webhook Payload Structure

```json
{
  "id": "wh_evt_01HXYZ123456789ABCDEF",
  "event": "user.created",
  "created_at": "2026-01-22T12:00:00+00:00",
  "data": {
    "user": {
      "id": "usr_01HXYZ987654321FEDCBA",
      "email": "john@example.com",
      "name": "John Doe"
    }
  }
}
```

### Webhook Headers

| Header                | Description        | Example                  |
| --------------------- | ------------------ | ------------------------ |
| `X-Webhook-ID`        | Unique delivery ID | `wh_del_01HXYZ...`       |
| `X-Webhook-Event`     | Event name         | `user.created`           |
| `X-Webhook-Timestamp` | Unix timestamp     | `1706011200`             |
| `X-Webhook-Signature` | HMAC signature     | `t=1706011200,v1=abc...` |
| `Content-Type`        | Always JSON        | `application/json`       |
| `User-Agent`          | Glueful identifier | `Glueful-Webhooks/1.0`   |

### Documentation

- Updated `docs/implementation-plans/priority-3/README.md` marking Webhooks System as complete
- Updated `docs/implementation-plans/priority-3/02-webhooks-system.md` with implementation status

### Tests

- **46 unit tests** with 93 assertions covering:
  - `WebhookSignatureTest` - Signature generation, verification, parsing (16 tests)
  - `WebhookPayloadTest` - Payload building, metadata handling (8 tests)
  - `WebhookSubscriptionTest` - Event matching, wildcards, secret generation (11 tests)
  - `WebhookDeliveryTest` - Status tracking, retry scheduling (11 tests)

### Notes

- **Auto-Migration**: Database tables are created automatically on first use - no manual migration required
- **Queue Integration**: Webhooks are delivered asynchronously via the queue system
- **Existing Events**: Integrates with existing `WebhookDeliveredEvent` and `WebhookFailedEvent` in `src/Events/Webhook/`

---

## [1.17.0] - 2026-01-22 — Alnitak

Feature release introducing Enhanced Rate Limiting with per-route limits, tiered user access, cost-based limiting, and IETF-compliant headers, completing Phase 2 of Priority 3 API-specific features.

### Added

#### Enhanced Rate Limiting System (`src/Api/RateLimiting/`)

- **Per-Route Rate Limits**: New `#[RateLimit]` PHP 8 attribute for defining limits on individual endpoints:
  - `#[RateLimit(attempts: 60, perMinutes: 1)]` - Basic per-minute limiting
  - `#[RateLimit(attempts: 1000, perHours: 1)]` - Hourly limits
  - `#[RateLimit(attempts: 10000, perDays: 1)]` - Daily limits
  - `IS_REPEATABLE` attribute allows stacking multiple limits for multi-window protection
  - Tier-specific limits: `#[RateLimit(tier: 'pro', attempts: 300)]`
  - Custom key patterns: `#[RateLimit(key: 'custom:{ip}:{path}')]`

- **Cost-Based Limiting**: New `#[RateLimitCost]` attribute for expensive operations:
  - `#[RateLimitCost(cost: 10, reason: 'Complex query')]` - Consumes 10 quota units
  - `#[RateLimitCost(cost: 100, reason: 'Full data export')]` - Heavy operations
  - Protects against resource-intensive endpoints while maintaining simple counting

- **Three Limiter Algorithms**:
  - `FixedWindowLimiter` - Simple fixed time window counting
  - `SlidingWindowLimiter` - Smooth distribution, prevents boundary spikes (default)
  - `TokenBucketLimiter` - Allows bursts while maintaining average rate

- **Tiered User Access**: Configurable rate limits per user tier:
  - `anonymous` - 30/min, 500/hour, 5000/day (unauthenticated)
  - `free` - 60/min, 1000/hour, 10000/day (basic authenticated)
  - `pro` - 300/min, 10000/hour, 100000/day (premium users)
  - `enterprise` - Unlimited (null values)
  - Automatic tier resolution from user attributes (`tier`, `plan`, `subscription`, roles)

- **IETF-Compliant Headers**: Following draft-ietf-httpapi-ratelimit-headers specification:
  - Legacy: `X-RateLimit-Limit`, `X-RateLimit-Remaining`, `X-RateLimit-Reset`
  - IETF Draft: `RateLimit-Limit`, `RateLimit-Remaining`, `RateLimit-Reset`, `RateLimit-Policy`
  - `Retry-After` header on 429 responses (RFC 7231)

- **Core Components**:
  - `RateLimitManager` - Central orchestrator for rate limiting operations
  - `RateLimitResult` - Immutable value object with limit status
  - `RateLimitHeaders` - IETF-compliant header generation
  - `TierManager` - Tier configuration management
  - `TierResolver` - Request tier resolution from user data

- **Storage Adapters**:
  - `CacheStorage` - Production adapter using existing CacheStore
  - `MemoryStorage` - In-memory storage for testing

- **Middleware**:
  - `EnhancedRateLimiterMiddleware` - New middleware implementing `RouteMiddleware`
  - Registered as `enhanced_rate_limit` alias in container
  - Backward compatible with existing `RateLimiterMiddleware`

- **Route Integration**:
  - `Route::rateLimit(attempts, perMinutes, tier, algorithm, by)` - Fluent method
  - `Route::setRateLimitConfig(array)` / `getRateLimitConfig()` - Configuration accessors
  - `Route::setRateLimitCost(int)` / `getRateLimitCost()` - Cost accessors

- **Contracts**:
  - `RateLimiterInterface` - Common limiter contract with `attempt()`, `check()`, `reset()`, `remaining()`
  - `TierResolverInterface` - Contract for resolving user tier from request
  - `StorageInterface` - Storage backend abstraction

### Changed

- **Route.php**: Added `rateLimitConfig` and `rateLimitCost` properties with fluent methods
- **AttributeRouteLoader.php**: Added `processRateLimitAttributes()` method for attribute processing
- **config/api.php**: Added comprehensive `rate_limiting` configuration section
- **CoreProvider.php**: Registered all rate limiting services and middleware alias

### Configuration

```php
// config/api.php
'rate_limiting' => [
    'enabled' => true,
    'algorithm' => 'sliding', // fixed, sliding, bucket
    'default_tier' => 'anonymous',
    'tiers' => [
        'anonymous' => ['requests_per_minute' => 30, ...],
        'free' => ['requests_per_minute' => 60, ...],
        'pro' => ['requests_per_minute' => 300, ...],
        'enterprise' => ['requests_per_minute' => null, ...], // unlimited
    ],
    'headers' => ['enabled' => true, 'include_legacy' => true, 'include_ietf' => true],
    'bypass_ips' => '127.0.0.1,::1',
]
```

### Usage Examples

```php
// Multi-window limiting
#[RateLimit(attempts: 60, perMinutes: 1)]
#[RateLimit(attempts: 1000, perHours: 1)]
public function index(): Response { }

// Tier-specific limits
#[RateLimit(tier: 'free', attempts: 100, perDays: 1)]
#[RateLimit(tier: 'pro', attempts: 10000, perDays: 1)]
#[RateLimit(tier: 'enterprise', attempts: 0)] // 0 = unlimited
public function query(): Response { }

// Cost-based limiting
#[RateLimit(attempts: 1000, perDays: 1)]
#[RateLimitCost(cost: 100, reason: 'Full data export')]
public function export(): Response { }
```

### Documentation

- Updated `docs/implementation-plans/priority-3/README.md` marking Rate Limiting Enhancements as complete
- Updated `docs/implementation-plans/priority-3/03-rate-limiting-enhancements.md` with implementation status

### Notes

- **Backward Compatible**: Existing `RateLimiterMiddleware` continues to work unchanged
- **Opt-In**: Use `enhanced_rate_limit` middleware to enable new features
- **Unit Tests**: 44 tests with 88 assertions covering all components

---

## [1.16.0] - 2026-01-22 — Meissa

Feature release introducing flexible API Versioning Strategy with multiple resolution methods, deprecation system, and version negotiation, completing Phase 1 of Priority 3 API-specific features.

### Added

#### API Versioning System (`src/Api/Versioning/`)

- **Multiple Version Resolution Strategies**:
  - `UrlPrefixResolver` - Extract version from URL path (e.g., `/api/v1/users`)
  - `HeaderResolver` - Extract from `X-Api-Version` header
  - `QueryParameterResolver` - Extract from `?api-version=1` query parameter
  - `AcceptHeaderResolver` - Extract from Accept header (e.g., `application/vnd.glueful.v1+json`)

- **Version Negotiation**: `VersionNegotiator` class for multi-strategy resolution:
  - Configurable resolver priority
  - Fallback to default version
  - Strict mode for rejecting unsupported versions

- **PHP 8 Attributes**:
  - `#[Version('1', '2')]` - Specify supported versions for routes/controllers
  - `#[Deprecated(since: '1', removeIn: '3', message: '...')]` - Mark deprecations
  - `#[Sunset(date: '2025-06-01')]` - Specify sunset dates (RFC 8594)

- **Version Manager**: Central management for version configuration:
  - `getDefault()` / `setDefault()` - Default version management
  - `getSupported()` / `isSupported()` - Supported version queries
  - `getDeprecated()` / `isDeprecated()` - Deprecation tracking
  - `getSunsetDate()` - Sunset date retrieval

- **Middleware**: `VersionNegotiationMiddleware` implementing `RouteMiddleware`:
  - Automatic version resolution from request
  - Deprecation warning headers
  - Sunset headers (RFC 8594)
  - Version attribute on request for downstream use

- **Value Object**: `ApiVersion` immutable value object:
  - Version parsing and comparison
  - Major/minor version extraction
  - Equality and comparison operators

- **Contracts**:
  - `VersionResolverInterface` - Contract for version resolvers
  - `VersionNegotiatorInterface` - Contract for version negotiation
  - `DeprecatableInterface` - Contract for deprecatable resources

### Changed

- **config/api.php**: Added comprehensive `versioning` configuration section:
  - `default` - Default API version
  - `supported` - List of supported versions
  - `deprecated` - Deprecated versions with sunset dates
  - `strategy` - Primary resolution strategy
  - `resolvers` - Ordered list of resolvers
  - `resolver_options` - Per-resolver configuration
  - `headers` - Response header configuration

- **Route.php**: Added `version()` fluent method and `versionConfig` property
- **CoreProvider.php**: Registered versioning services

### Response Headers

- `X-Api-Version` - Current API version in use
- `Deprecation` - Deprecation notice (RFC 8594)
- `Sunset` - Sunset date header (RFC 8594)
- `Warning` - Deprecation warning message

### Configuration

```php
// config/api.php
'versioning' => [
    'default' => '1',
    'supported' => ['1', '2'],
    'deprecated' => [
        '1' => ['sunset' => '2025-06-01', 'message' => 'Please migrate to v2'],
    ],
    'strategy' => 'url_prefix',
    'resolvers' => ['url_prefix', 'header', 'query', 'accept'],
    'headers' => [
        'include_version' => true,
        'include_deprecation' => true,
        'include_sunset' => true,
    ],
]
```

### Usage Examples

```php
// Route-level version constraint
$router->get('/users', [UserController::class, 'index'])
    ->version(['1', '2']);

// Attribute-based versioning
#[Version('2')]
#[Deprecated(since: '2', removeIn: '3', message: 'Use /v3/users instead')]
public function legacyUsers(): Response { }

// Version-specific route groups
$router->group(['prefix' => '/api/v1', 'middleware' => ['api_version']], function ($router) {
    $router->get('/users', [UserController::class, 'indexV1']);
});
```

### Documentation

- Updated `docs/implementation-plans/priority-3/README.md` marking API Versioning as complete
- Updated `docs/implementation-plans/priority-3/01-api-versioning.md` with implementation status

### Notes

- **Standards Compliant**: Follows RFC 8594 for Sunset headers
- **Flexible**: Supports multiple resolution strategies simultaneously
- **Graceful Deprecation**: Warns clients via headers before removal

---

## [1.15.0] - 2026-01-22 — Rigel

Feature release introducing Real-Time Development Server with file watching, colorized logging, and integrated services, completing Priority 2 developer experience features.

### Added

#### Real-Time Development Server

- **FileWatcher Class**: New `Glueful\Development\Watcher\FileWatcher` for automatic file change detection:
  - Polling-based watching for cross-platform compatibility
  - Configurable directories, extensions, and ignore patterns
  - Change detection for created, modified, and deleted files
  - `watch(callable $onChange)` - Watch with callback on changes
  - `checkOnce()` - Single check for changes (non-blocking)
  - `setInterval(int $ms)` - Configure polling interval
  - `setExtensions(array)` / `addExtensions(array)` - Configure watched file types
  - `setIgnore(array)` / `addIgnore(array)` - Configure ignore patterns

- **RequestLogger Class**: New `Glueful\Development\Logger\RequestLogger` for colorized HTTP logging:
  - Color-coded HTTP methods (GET=green, POST/PUT=yellow, DELETE=red)
  - Color-coded status codes (2xx=green, 3xx=yellow, 4xx/5xx=red)
  - Duration formatting with slow request highlighting (>200ms yellow, >1s red)
  - Memory usage display
  - `log(LogEntry $entry)` - Log a request entry
  - `logStartup(string $host, int $port, array $options)` - Log server startup
  - `logRestart(string $reason)` - Log server restart
  - `logQueue(string $message)` - Log queue worker activity
  - `logFileChange(string $file, string $type)` - Log file changes

- **LogEntry Class**: New `Glueful\Development\Logger\LogEntry` structured data class:
  - Immutable request log entry with method, path, status, duration, memory
  - `fromAccessLog(string $line)` - Parse PHP built-in server log format
  - `create(...)` - Factory method with defaults
  - Status helpers: `isSuccessful()`, `isRedirect()`, `isClientError()`, `isServerError()`
  - `isSlow(float $thresholdMs)` - Check if request was slow

#### Enhanced ServeCommand

- **File Watching**: New `--watch` / `-w` option for auto-restart on code changes:
  - Watches `api/`, `src/`, `config/`, `routes/` directories
  - Monitors `.php`, `.env`, `.json`, `.yaml`, `.yml` files
  - Automatic server restart when changes detected
  - Configurable poll interval with `--poll-interval`

- **Queue Worker Integration**: New `--queue` / `-q` option:
  - Starts queue worker alongside development server
  - Queue output prefixed with `[Queue]` for clarity
  - Graceful shutdown of both processes

- **Port Auto-Selection**: Improved port handling:
  - Automatically finds next available port if preferred port is in use
  - Tries up to 10 consecutive ports before failing

- **Colorized Output**: Enhanced request logging:
  - Color-coded HTTP methods and status codes
  - Request duration with slow request highlighting
  - Clean, formatted output for development

### Changed

- **ServeCommand**: Completely rewritten with new features:
  - Added `--watch` / `-w` for file watching
  - Added `--queue` / `-q` for queue worker integration
  - Added `--poll-interval` for watcher configuration
  - Changed `--host` shortcut from `null` to `-H`
  - Enhanced output formatting with RequestLogger
  - Improved signal handling for graceful shutdown

### Documentation

- Updated `docs/implementation-plans/priority-2/README.md` marking Real-Time Dev Server as complete.
- Updated `docs/implementation-plans/priority-2/04-realtime-dev-server.md` with implementation status.

### Notes

- **Cross-Platform**: File watcher uses polling strategy for compatibility with all operating systems.
- **Performance**: Default poll interval is 500ms, configurable via `--poll-interval`.
- **Directories**: Default watched directories are `api/`, `src/`, `config/`, `routes/`.

## [1.14.0] - 2026-01-22 — Bellatrix

Feature release introducing Interactive CLI Wizards for enhanced developer experience, continuing Priority 2 developer experience features.

### Added

#### Interactive CLI System

- **Prompter Class**: New `Glueful\Console\Interactive\Prompter` class providing fluent API for CLI prompts:
  - `ask(string $question, ?string $default, ?callable $validator)` - Text input with validation
  - `askRequired(string $question, ?string $default)` - Required text input
  - `secret(string $question, ?callable $validator)` - Hidden input for passwords
  - `confirm(string $question, bool $default)` - Yes/no confirmation
  - `choice(string $question, array $choices, $default)` - Single selection from options
  - `multiChoice(string $question, array $choices, ?array $defaults)` - Multiple selection
  - `suggest(string $question, array $suggestions, ?string $default)` - Auto-completion input
  - Auto-fallback to defaults in non-interactive mode (`--no-interaction`)

- **ProgressBar Wrapper**: New `Glueful\Console\Interactive\Progress\ProgressBar` enhanced wrapper:
  - Predefined format constants (NORMAL, VERBOSE, DEBUG, WITH_MESSAGE)
  - `iterate(iterable $items)` - Generator for automatic progress tracking
  - `map(iterable $items, callable $callback)` - Process items with progress
  - `times(int $count, callable $callback)` - Run callback N times with progress
  - Fluent interface for configuration

- **Spinner Animations**: New `Glueful\Console\Interactive\Progress\Spinner` class:
  - Multiple animation styles: dots, line, arrows, bouncing, growing, circle, square, toggle, simple
  - `run(callable $callback)` - Wrap task with spinner animation
  - `runWithSuccess(callable $callback, string $successMessage)` - With completion message
  - `setStyle(string $style)` / `setFrames(array $frames)` - Customize animation
  - Success, error, warning, and info completion states

#### BaseCommand Enhancements

- **Interactive Helpers**: Added to `Glueful\Console\BaseCommand`:
  - `getPrompter()` - Get Prompter instance
  - `isInteractive()` - Check if running in interactive mode
  - `prompt()`, `promptRequired()` - Quick text input methods
  - `multiChoice()` - Multi-select from options
  - `suggest()` - Input with auto-completion
  - `createEnhancedProgressBar()` - Get enhanced progress bar
  - `createSpinner()` - Create spinner instance
  - `withProgress(iterable, callable)` - Process items with progress
  - `withSpinner(callable, string)` - Run task with spinner
  - `withSpinnerSuccess(callable, string, string)` - Spinner with success message
  - `confirmDestructive(string)` - Confirmation for destructive operations

#### Scaffold Command Improvements

- **scaffold:model**: Now supports interactive mode:
  - Prompts for model name when not provided as argument
  - Interactive option selection for migration, soft-deletes, fillable fields
  - Detailed help text with usage examples
  - Maintains full CLI compatibility with `--no-interaction`

### Changed

- **BaseCommand**: Added `$prompter` property and interactive helper methods.
- **ModelCommand**: Changed 'name' argument from REQUIRED to OPTIONAL for interactive support.

### Documentation

- Updated `docs/implementation-plans/priority-2/README.md` marking Interactive CLI Wizards as complete.

### Notes

- **Non-Interactive Mode**: All interactive prompts gracefully fallback to defaults when `--no-interaction` flag is used (CI/CD friendly).
- **Existing Commands**: Destructive commands (db:reset, migrate:rollback, cache:clear, etc.) already have proper confirmation dialogs.

## [1.13.0] - 2026-01-22 — Saiph

Feature release introducing Enhanced Scaffold Commands and Database Factories & Seeders, completing Priority 2 developer experience features for v1.13.0.

### Added

#### Enhanced Scaffold Commands

- **scaffold:middleware**: New command to generate route middleware classes implementing `RouteMiddleware` interface with options:
  - `--force` / `-f` - Overwrite existing files
  - `--path` / `-p` - Custom output path
  - Supports nested namespaces (e.g., `Admin/AuthMiddleware`)
- **scaffold:job**: New command to generate queue job classes extending `Glueful\Queue\Job` with options:
  - `--queue` - Specify target queue name
  - `--tries` - Number of retry attempts
  - `--backoff` - Backoff delay in seconds
  - `--timeout` - Job timeout in seconds
  - `--unique` - Generate unique job (prevents duplicates)
- **scaffold:rule**: New command to generate validation rule classes implementing `Rule` interface with options:
  - `--params` - Constructor parameters (comma-separated)
  - `--implicit` - Generate implicit rule (validates empty values)
- **scaffold:test**: New command to generate PHPUnit test classes with options:
  - `--unit` - Generate unit test (default)
  - `--feature` - Generate feature test with HTTP testing traits
  - `--class` - Target class to test
  - `--methods` - Methods to generate test stubs for (comma-separated)

#### Database Factories & Seeders

- **Factory**: New `Glueful\Database\Factory\Factory` base class for test data generation:
  - `definition()` - Define default model attributes
  - `count(int $n)` - Set number of models to create
  - `state(array|string|callable)` - Apply state transformations
  - `sequence(array...)` - Rotate attribute values across created models
  - `make()` / `makeMany()` - Create models without persisting
  - `create()` / `createMany()` - Create and persist models
  - `has(string $relation, int|Factory)` - Create with has-many relationships
  - `for(string $relation, Factory|Model)` - Create with belongs-to relationships
  - `recycle(Collection|Model)` - Reuse existing models for relationships
  - `afterCreating(callable)` / `afterMaking(callable)` - Lifecycle callbacks
- **FakerBridge**: New `Glueful\Database\Factory\FakerBridge` class for optional Faker integration:
  - `getInstance()` - Get cached Faker instance
  - `isAvailable()` - Check if Faker is installed
  - `setLocale(string)` - Configure Faker locale
  - `create(string $locale)` - Create new Faker instance
  - Helpful error messages when Faker is not installed
- **Seeder**: New `Glueful\Database\Seeders\Seeder` base class for database seeding:
  - `run()` - Abstract method to implement seeding logic
  - `call(string|array $class)` - Call other seeders
  - `withTransaction(callable)` - Wrap operations in database transaction
  - `truncate(string $table)` - Clear table before seeding
  - `$dependencies` - Declare seeder execution order
- **HasFactory**: New `Glueful\Database\ORM\Concerns\HasFactory` trait for models:
  - `factory(int $count = 1)` - Get factory instance for model
  - `factoryUsing(string $factoryClass)` - Use custom factory class
  - Auto-resolves factory class from model name convention

#### Console Commands

- **db:seed**: New command to run database seeders with options:
  - `[class]` - Specific seeder class to run (default: DatabaseSeeder)
  - `--force` / `-f` - Required to run in production environment
  - Environment protection prevents accidental production seeding
- **scaffold:factory**: New command to generate model factory classes with options:
  - `--model` / `-m` - The model class the factory creates
  - `--force` / `-f` - Overwrite existing files
  - `--path` / `-p` - Custom output path
  - Warns if Faker is not installed
- **scaffold:seeder**: New command to generate database seeder classes with options:
  - `--model` / `-m` - The model class to use for seeding
  - `--force` / `-f` - Overwrite existing files
  - `--path` / `-p` - Custom output path
  - Special handling for DatabaseSeeder (main orchestrator)

### Changed

- **Console**: All new commands registered in `ConsoleProvider` and `Application` command list.
- **Application.php**: Added `SeedCommand`, `FactoryCommand`, `SeederCommand`, `MiddlewareCommand`, `JobCommand`, `RuleCommand`, `TestCommand` to command registry.

### Documentation

- New `docs/FACTORIES.md` with comprehensive usage guide covering:
  - Factory creation and definition
  - Factory states and sequences
  - Relationships (has/for)
  - Seeder creation and execution
  - Console commands reference
  - Best practices
- Updated `docs/implementation-plans/priority-2/README.md` marking enhanced scaffold commands and factories/seeders as complete.

### Notes

- **Faker Dependency**: Factories require `fakerphp/faker` as a dev dependency. Install with `composer require --dev fakerphp/faker`.
- **Production Safety**: The `db:seed` command requires `--force` flag in production environments.
- **Generated Files**: Factories are created in `database/factories/`, seeders in `database/seeders/`.

## [1.12.0] - 2026-01-21 — Mintaka

Feature release introducing API Resource Transformers, completing all Priority 1 features for modern API development.

### Added

#### API Resource Transformers

- **JsonResource**: New base class for transforming data into consistent JSON API responses with property delegation and nested resource resolution.
- **ModelResource**: New ORM-aware resource class extending JsonResource with model-specific helpers:
  - `attribute()` / `hasAttribute()` - Attribute access with defaults
  - `dateAttribute()` / `whenDateNotNull()` - ISO 8601 date formatting
  - `isRelationLoaded()` / `getRelation()` - Relationship introspection
  - `relationshipResource()` / `relationshipCollection()` - Transform loaded relationships
  - `hasAnyRelationLoaded()` / `hasAllRelationsLoaded()` - Bulk relationship checks
- **ResourceCollection**: New collection class for transforming multiple items with:
  - `withPagination()` - Manual pagination metadata
  - `withPaginationFrom()` - Auto-detect QueryBuilder or ORM pagination format
  - `withLinks()` - Generate pagination links with query parameters
  - `additional()` - Add extra response data
  - `preserveKeys()` - Maintain array keys during iteration
- **AnonymousResourceCollection**: Dynamic collection creation from `JsonResource::collection()` calls.
- **PaginatedResourceResponse**: Advanced pagination handler with:
  - `fromQueryResult()` - Create from QueryBuilder flat format
  - `fromOrmResult()` - Create from ORM meta format
  - `withBaseUrl()` / `withQueryParams()` - Link generation
  - `setPage()` / `setPerPage()` / `setTotal()` - Manual configuration
  - `getMeta()` / `getLinks()` - Access pagination data
- **MissingValue**: Sentinel class for conditional attribute omission.
- **Traits**:
  - `ConditionallyLoadsAttributes` - Conditional inclusion helpers:
    - `when()` - Include attribute when condition is true
    - `unless()` - Include attribute when condition is false
    - `mergeWhen()` - Merge multiple attributes conditionally
    - `whenHas()` - Include if key exists in source data
    - `whenNotNull()` - Include if value is not null
    - `whenLoaded()` - Include only if relationship is loaded
    - `whenCounted()` - Include relationship count if loaded
    - `whenPivotLoaded()` - Access pivot table data
  - `DelegatesToResource` - Property access delegation to underlying resource
  - `CollectsResources` - Collection transformation logic

#### Console Commands

- **Scaffold**: New `scaffold:resource` command to generate API resource classes with options:
  - `--model` / `-m` - Generate ModelResource with ORM integration
  - `--collection` / `-c` - Generate ResourceCollection class
  - `--force` / `-f` - Overwrite existing files
  - `--path` / `-p` - Custom output path

### Changed

- **Console**: `ResourceCommand` registered in `ConsoleProvider` and `Application` command list.

### Documentation

- New `docs/RESOURCES.md` with comprehensive usage guide covering:
  - Basic usage and resource creation
  - Conditional attributes and relationships
  - Collections and pagination
  - Model resources and ORM integration
  - Response customization and best practices
- Updated `docs/implementation-plans/README.md` marking all Priority 1 features as complete.
- Updated `docs/implementation-plans/03-api-resource-transformers.md` with implementation status.

### Tests

- New test suite in `tests/Unit/Http/Resources/`:
  - `JsonResourceTest.php` - Base resource transformation
  - `ResourceCollectionTest.php` - Collection handling
  - `ConditionalAttributesTest.php` - Conditional inclusion logic
  - `ModelResourceTest.php` - ORM integration with mock models
  - `PaginationTest.php` - Pagination and link generation
- Total: 71 tests, 155 assertions

## [1.11.0] - 2026-01-21 — Alnilam

Feature release introducing the ORM/Active Record system, completing the data layer of Priority 1 features.

### Added

#### ORM / Active Record

- **Model**: New `Model` base class implementing Active Record pattern with CRUD operations, mass assignment protection, and attribute handling.
- **Builder**: New `Builder` class wrapping QueryBuilder with model-aware query functionality, eager loading, and scope support.
- **Collection**: New `Collection` class for model results with rich iteration, filtering, and transformation methods.
- **Relations**: Complete relationship system:
  - `HasOne` - One-to-one relationship (owning side)
  - `HasMany` - One-to-many relationship
  - `BelongsTo` - Inverse one-to-one/many relationship
  - `BelongsToMany` - Many-to-many with pivot table support
  - `HasOneThrough` - Has-one through intermediate model
  - `HasManyThrough` - Has-many through intermediate model
  - `Pivot` - Pivot model for many-to-many relationships
- **Traits**:
  - `HasAttributes` - Attribute get/set, casting, dirty tracking, and serialization
  - `HasEvents` - Model lifecycle events integration with framework event system
  - `HasRelationships` - Relationship definition and eager loading
  - `HasTimestamps` - Automatic `created_at`/`updated_at` management
  - `HasGlobalScopes` - Global query scope registration and removal
  - `SoftDeletes` - Soft delete support with `deleted_at` column
- **Casts**: Custom attribute casting system:
  - `AsJson` - JSON encode/decode
  - `AsArrayObject` - JSON to ArrayObject with ARRAY_AS_PROPS
  - `AsCollection` - JSON to Collection instance
  - `AsDateTime` - String to DateTimeImmutable with configurable format
  - `AsEncryptedString` - Transparent encryption/decryption
  - `AsEnum` - Backed enum casting
  - `Attribute` - Custom getter/setter accessors with caching
- **Events**: Model lifecycle events extending `BaseEvent`:
  - `ModelCreating` / `ModelCreated`
  - `ModelUpdating` / `ModelUpdated`
  - `ModelSaving` / `ModelSaved`
  - `ModelDeleting` / `ModelDeleted`
  - `ModelRetrieved`
- **Scopes**: `SoftDeletingScope` global scope with `withTrashed()`, `onlyTrashed()`, `restore()` macros.
- **Contracts**: `ModelInterface`, `CastsAttributes`, `Scope`, `SoftDeletable` interfaces.
- **Provider**: New `ORMProvider` service provider for DI container registration.

#### Console Commands

- **Scaffold**: New `scaffold:model` command to generate ORM model classes with options:
  - `--migration` / `-m` - Generate accompanying migration
  - `--soft-deletes` / `-s` - Include SoftDeletes trait
  - `--timestamps` / `-t` - Include HasTimestamps trait
  - `--fillable` - Comma-separated fillable attributes
  - `--table` - Custom table name
- **Reorganization**: Renamed command namespace from `make:*` / `generate:*` to `scaffold:*`:
  - `make:request` → `scaffold:request`
  - `generate:controller` → `scaffold:controller`

### Changed

- **Framework**: ORM initialization added to `Framework::initializeCoreServices()` via `Model::setContainer()`.
- **Container**: `ORMProvider` registered in `ContainerFactory` provider list.
- **CI**: GitHub Actions workflow jobs now run sequentially (lint → tests → coverage → static → security) for better debugging and resource usage.

### Documentation

- New `docs/ORM.md` with comprehensive usage guide covering models, relationships, eager loading, events, and casts.
- Updated `docs/implementation-plans/README.md` marking ORM as complete.
- Updated `docs/implementation-plans/01-orm-active-record.md` with implementation status.

### Tests

- New test suite in `tests/Unit/Database/ORM/`:
  - `ModelTest.php` - Model base functionality
  - `HasAttributesTest.php` - Attribute handling and casting
  - `RelationsTest.php` - Relationship loading and management
  - `CollectionTest.php` - Collection methods and iteration
  - `CastsTest.php` - Custom cast classes
  - `SoftDeletesTest.php` - Soft delete behavior

## [1.10.0] - 2026-01-21 — Elnath

Feature release introducing centralized exception handling and declarative request validation, completing the foundation layer of Priority 1 features.

### Added

#### Exception Handler

- **Exceptions**: New `ExceptionHandlerInterface` contract for customizable exception handling implementations.
- **Exceptions**: New `RenderableException` interface for exceptions that can render themselves to responses.
- **Exceptions**: New `HttpException` base class for all HTTP-related exceptions with status codes and context.
- **Exceptions**: New `Handler` class providing default exception handling with environment-aware error responses.
- **Exceptions**: New `ExceptionMiddleware` for automatic exception-to-response conversion in the middleware pipeline.
- **Exceptions**: New `ExceptionProvider` service provider for DI container registration.
- **Exceptions**: Client exceptions (4xx):
  - `BadRequestException` (400)
  - `UnauthorizedException` (401)
  - `ForbiddenException` (403)
  - `NotFoundException` (404)
  - `MethodNotAllowedException` (405)
  - `ConflictException` (409)
  - `UnprocessableEntityException` (422)
  - `TooManyRequestsException` (429)
- **Exceptions**: Server exceptions (5xx):
  - `InternalServerException` (500)
  - `ServiceUnavailableException` (503)
  - `GatewayTimeoutException` (504)
- **Exceptions**: Domain exceptions:
  - `ModelNotFoundException` - Entity not found in database
  - `AuthenticationException` - Authentication failure
  - `AuthorizationException` - Authorization/permission failure
  - `TokenExpiredException` - JWT/session token expired

#### Request Validation

- **Validation**: New `#[Validate]` attribute for declarative validation on controller methods.
- **Validation**: New `FormRequest` base class for complex validation with authorization, custom messages, and data preparation hooks.
- **Validation**: New `ValidatedRequest` wrapper for type-safe access to validated data.
- **Validation**: New `ValidationMiddleware` for automatic request validation in the middleware pipeline.
- **Validation**: New `RuleParser` for Laravel-style string rule syntax (`'required|email|max:255'`).
- **Validation**: New `'validate'` middleware alias for route-level validation.
- **Validation**: New validation rules:
  - `Confirmed` - Password confirmation matching
  - `Date` - Date format validation with optional format
  - `Before` / `After` - Date comparison rules
  - `Url` - URL format with optional protocol restriction
  - `Uuid` - UUID format validation
  - `Json` - JSON string validation
  - `Exists` - Database existence check
  - `Nullable` / `Sometimes` - Conditional validation
  - `File` - File upload validation (extensions, size)
  - `Image` - Image file validation (types, size)
  - `Dimensions` - Image dimensions (width, height, ratio)
- **Console**: New `make:request` command to generate FormRequest classes.

### Changed

- **Validation**: `ValidationException` now extends `ApiException` and returns proper 422 HTTP responses with structured error format.
- **Validation**: `DbUnique` rule updated to support both PDO injection and string-based syntax from `RuleParser`.
- **Application**: Request dispatch now uses centralized exception handling via `ExceptionMiddleware`.

### Documentation

- Updated implementation plans to mark Exception Handler and Request Validation as complete.
- Added implementation status indicators to architecture diagrams.

## [1.9.2] - 2026-01-20 — Deneb

Patch release with OpenAPI 3.1 support, automatic resource route expansion from database schemas, and documentation UI improvements.

### Added

- **Documentation**: New `ResourceRouteExpander` class that automatically expands `{resource}` routes to table-specific endpoints with full database schemas.
- **Documentation**: OpenAPI 3.1.0 support with proper JSON Schema draft 2020-12 alignment:
  - Nullable types use array syntax (`type: ["string", "null"]`)
  - License supports SPDX `identifier` field
  - `jsonSchemaDialect` declaration included
- **Documentation**: Scalar UI configuration options: `hide_client_button`, `show_developer_tools`.
- **Documentation**: Tags in documentation sidebar are now sorted alphabetically.

### Changed

- **Documentation**: Default OpenAPI version changed from 3.0.0 to 3.1.0.
- **Documentation**: Renamed output file from `swagger.json` to `openapi.json` (modern naming convention).
- **Documentation**: Resource route tags renamed from "Resources - {table}" to "Table - {table}" for clarity.
- **Documentation**: Config key `paths.swagger` renamed to `paths.openapi`.

### Removed

- **Documentation**: Removed `TableDefinitionGenerator` class - resource routes now expand directly from database schemas without intermediate JSON files.
- **Documentation**: Removed `--database` and `--table` options from `generate:openapi` command (no longer needed).

### Fixed

- **Database**: Fixed `SchemaBuilder::getTableColumns()` returning empty arrays due to incorrect `array_is_list()` check on associative column data.

## [1.9.1] - 2026-01-19 — Castor

Patch release with a major refactor of the OpenAPI documentation system, adding interactive UI generation and improved PHPDoc parsing.

### Added

- **Documentation**: New `DocumentationUIGenerator` class for generating interactive API documentation HTML pages supporting:
  - Scalar (default) - Modern, beautiful API documentation
  - Swagger UI - Classic OpenAPI documentation interface
  - Redoc - Clean, responsive three-panel design
- **Documentation**: New `--ui` option for `generate:openapi` command to generate documentation UI alongside openapi.json.
- **Documentation**: New `config/documentation.php` centralizing all documentation settings including paths, API info, servers, security schemes, and UI configuration.
- **Documentation**: New `OpenApiGenerator` class orchestrating the full documentation pipeline with lazy-loaded dependencies.
- **Validation**: New `Numeric` rule for validating numeric values with optional range, integer-only, and positive-only constraints.
- **Validation**: New `Regex` rule for validating values against regular expression patterns.

### Changed

- **Documentation**: Renamed `ApiDefinitionsCommand` to `OpenApiDocsCommand` with enhanced options and better UX.
- **Documentation**: `CommentsDocGenerator` now uses `phpDocumentor/ReflectionDocBlock` for robust PHPDoc parsing instead of regex patterns.
- **Documentation**: `CommentsDocGenerator` now discovers extension routes via `ExtensionManager::getProviders()` for Composer-installed extensions.
- **Documentation**: `CommentsDocGenerator` now caches parsed route files based on file modification time.
- **Documentation**: `DocGenerator` extracted shared `mergeDefinition()` method from duplicate extension/route merge logic.
- **Documentation**: OpenAPI version is now configurable via `config('documentation.openapi_version')`.
- **Dependencies**: Updated Symfony packages from `^7.3` to `^7.4`.
- **Dependencies**: Added `phpdocumentor/reflection-docblock: ^6.0` for PHPDoc parsing.

### Removed

- **Documentation**: Removed `ApiDefinitionGenerator` class (replaced by `OpenApiGenerator`).

### Fixed

- **Console**: Fixed `Application` to use `add()` instead of undefined `addCommand()` method for Symfony Console 7.x compatibility.

## [1.9.0] - 2026-01-17 — Betelgeuse

Minor release raising the minimum PHP version to 8.3 and addressing compatibility with Symfony Console 7.3.

### Breaking Changes

- **PHP**: Minimum required PHP version is now 8.3 (up from 8.2). Update your environment before upgrading.

### Fixed

- **Console**: Renamed `Application::addCommand(string)` to `Application::registerCommandClass(string)` to resolve method signature conflict with Symfony Console 7.3's new `addCommand(Command|callable)` method.
- **Routing**: `RouteManifest::load()` now prevents double-loading routes during framework initialization, eliminating "Route already defined" warnings in CLI commands.
- **Security**: Fixed PHPStan strict boolean check in `CSRFMiddleware` for cookie token validation.
- **Tests**: Added missing PSR-4 namespace declarations to async test files (`AsyncStreamHelpersTest`, `SchedulerTimerCancellationTest`, `HttpStreamingClientTest`, `HttpPoolingConfigTest`, `RaceSemanticsTest`).

### Changed

- **CI**: Test matrix now targets PHP 8.3 and 8.4 (dropped PHP 8.2 support).
- **Routing**: Added `RouteManifest::reset()` and `RouteManifest::isLoaded()` helper methods for testing scenarios.

### Upgrade Guide

1. Ensure your environment runs PHP 8.3 or higher.
2. If you called `$app->addCommand(MyCommand::class)` directly, rename to `$app->registerCommandClass(MyCommand::class)`.
3. Run `composer update` to refresh dependencies.

## [1.8.1] - 2025-11-23 — Vega

Small patch release tightening password policy options and improving async stream helper ergonomics for buffered I/O callers.

### Added

- Helpers/Security: `Utils::validatePassword()` gained a `$requireLowercase` flag so applications can explicitly enforce mixed-case passwords alongside numbers, symbols, and uppercase requirements.

### Fixed

- Async/IO: `async_stream()` now accepts raw resources, `AsyncStream`, or `BufferedAsyncStream` instances and normalizes them before wrapping. This ensures buffered streams always reference a canonical async transport, respects configured buffer sizes, and keeps static analysis annotations accurate.

## [1.8.0] - 2025-11-13 — Spica

Feature release adding first-class session and login response events, enabling safe enrichment of cached session payloads and login responses without modifying framework code.

### Added

- Events/Auth:
  - `SessionCachedEvent`: Dispatched after a session is written to cache (and DB). Listeners can augment the cached payload (e.g., `user.organization`) or warm related caches. Implemented at `src/Auth/SessionCacheManager.php` after successful `cache->set` in `storeSession()`.
  - `LoginResponseBuildingEvent`: Dispatched just before returning the login JSON. Provides a mutable response map so apps can extend the payload (e.g., `context.organization`).
  - `LoginResponseBuiltEvent`: Dispatched after the login response is finalized for metrics/analytics.
- Controllers/Auth:
  - `AuthController::login()`: Pre-return response enrichment hook wired using the new login response events.

### Changed

- Docs:
  - `docs/SESSION_EVENTS_PROPOSAL.md` updated to reflect final implementation (paths under `src/...`), setter-based mutation (no PHP by-ref promotion), dispatch locations, and a concrete listener example.

### Notes

- Backward compatible: No behavior change unless listeners are registered.
- Performance: Events are synchronous; heavy listeners should offload to queues.
- Guidance: Prefer adding app-specific data under a `context.*` key to avoid collisions with reserved fields.

## [1.7.4] - 2025-10-28 — Arcturus

Patch release adding a minimal, configurable account‑status gate to authentication and new docs for writing migrations that create views/functions.

### Added

- Auth: Optional status policy in `AuthenticationService::authenticate()` and refresh‑token flow. Users must have a status in `security.auth.allowed_login_statuses` (default: `['active']`) to log in or refresh.

### Changed

- Config: Introduced `security.auth.allowed_login_statuses` under `config/security.php` and read it in authentication flows. This centralizes auth policy under security.

### Notes

- Behavior is secure by default and silent on failure (prevents account enumeration). Override the allowed statuses in your app’s `config/security.php` as needed.
- If you previously added an `auth.allowed_login_statuses` key during development, move it to `security.auth.allowed_login_statuses`.

## [1.7.3] - 2025-10-21 — Pollux

Patch release fixing QueryBuilder 2‑argument where/orWhere handling and further improving dev‑server log clarity.

### Fixed

- Database/QueryBuilder: Normalize 2‑argument `where($column, $value)` and `orWhere($column, $value)` to
  use the `=` operator internally. This resolves a `TypeError` where non‑string values (e.g., integers)
  were interpreted as the operator and passed to `WhereClause::add()`.
  - Improves portability for boolean filters across PostgreSQL/MySQL/SQLite.

### Improved

- CLI: `serve` command further refines classification of PHP built‑in server access/lifecycle lines written to STDERR
  (e.g., “Accepted”, “Closed without sending a request”, “[200]: GET /…”) as normal output, while preserving real errors.

## [1.7.2] - 2025-10-21 — Antares

Patch release improving route loading resilience and dev-server log clarity.

### Fixed

- Extensions: `ServiceProvider::loadRoutesFrom()` is now idempotent and exception-safe.
  - Prevents duplicate route registration if the same routes file is loaded more than once.
  - Catches exceptions from route files; logs and continues in production, rethrows in non‑production for fast feedback.

### Improved

- CLI: `serve` command log handling reclassifies PHP built‑in server access/startup lines from STDERR as normal output, reducing false `[ERROR]` noise while preserving real error reporting.

## [1.7.1] - 2025-10-21 — Canopus

Patch release addressing extension discovery/boot sequencing so extensions reliably load at runtime.

### Fixed

- Extensions: Call `ExtensionManager::discover()` before `::boot()` during framework initialization
  (`src/Framework.php`). This resolves a bug where enabled extensions appeared as
  “EXCLUDED from final provider list” and their `boot()` never ran.
- Migrations: Extension migrations registered via `loadMigrationsFrom()` are now properly discovered
  by `migrate:status`/`migrate:run` once providers are discovered at boot.
- CLI: `extensions:why`/`extensions:list` now reflect included providers after boot, improving
  diagnostics when extensions are enabled via config or Composer discovery.

### Impact

- Applications that previously saw “No pending migrations found” for extension migrations should now
  see those migrations once the provider is enabled. No config changes are required.

## [1.7.0] - 2025-10-18 — Procyon

Major async/concurrency subsystem. Introduces a fiber-based scheduler, async HTTP client with streaming, buffered I/O, cooperative cancellation, metrics instrumentation, and a Promise-style wrapper for ergonomic chaining. Includes centralized async configuration and DI wiring.

### Added

- Async/Concurrency: Fiber-based `Glueful\Async\FiberScheduler` with `spawn`, `all`, `race`, and `sleep` semantics.
- Tasks: `FiberTask`, `ClosureTask`, `CompletedTask`, `FailedTask`, `DelayedTask`, `RepeatingTask`, `TimeoutTask`.
- Helpers: `scheduler()`, `async()`, `await()`, `await_all()`, `await_race()`, `async_sleep()`, `async_sleep_default()`, `async_stream()`, `cancellation_token()`.
- Async I/O: `Glueful\Async\IO\AsyncStream` and `BufferedAsyncStream` with line/whole-read helpers and buffered reads/writes.
- Async HTTP: `Glueful\Async\Http\CurlMultiHttpClient` with cooperative polling, pooling via `poolAsync()`, and streaming via `HttpStreamingClient::sendAsyncStream()`; `FakeHttpClient` for testing.
- Promise: `Glueful\Async\Promise` wrapper providing `then/catch/finally` and `all/race` composition over Tasks.
- Cancellation: `SimpleCancellationToken` and cooperative propagation across scheduler, I/O, and HTTP.
- Instrumentation: Expanded `Metrics` interface and implementations (`LoggerMetrics`, `NullMetrics`) with fiber/task events (suspend/resume, queue depth, cancellation, resource limits).
- Config: New `config/async.php` with `scheduler`, `http`, `streams`, and `limits` settings.
- DI: `AsyncProvider` wires `Metrics`, `Scheduler`, `HttpClient`, and registers `AsyncMiddleware` (alias `"async"`).

### Changed

- Scheduler: Resource limit enforcement (max concurrent tasks, per-task execution time, optional memory and file-descriptor caps); timer handling via min-heap; richer metrics hooks.
- HTTP: Refactored `CurlMultiHttpClient` to use a shared `curl_multi` pump and optional `max_concurrent` cap; retry knobs exposed via config.

### Fixed

- Cancellation and timeouts are honored during sleeps and I/O waits across scheduler and async streams.

### Documentation

- High-level async docs added to the site (API reference and troubleshooting); extensive PHPDoc across async packages.

### Tests

- New unit/integration coverage for async scheduler, HTTP client, streaming, timers, and helpers (see `tests/Unit/Async/*`, `tests/Integration/Async/*`).

### Migration Notes

- New `config/async.php`. Defaults are backward-compatible (limits disabled when set to 0). No changes required unless opting into limits or tuning.
- To use async within routes, add `AsyncMiddleware` (alias `async`) or use the helpers (`async()`, `await_all()`, etc.).

## [1.6.2] - 2025-10-14 — Capella

Template configuration responsibility moved to the Email Notification extension.

### Changed

- Mail/Templates: The primary templates directory is now controlled by the Email Notification
  extension configuration. The framework no longer sets a default `services.mail.templates.path`.
  Applications can still provide this key in their own config if desired; otherwise the extension’s
  `templates.extension_path` (and its internal default) will be used.
- Mail/Templates: `services.mail.templates.custom_paths`, caching, layout, mappings, and global
  variables remain supported at the framework level.

### Migration Notes

- If you previously relied on the framework’s default `templates.path`, set your preferred primary
  directory via the extension config (`email-notification.templates.extension_path`) or add your own
  `services.mail.templates.path` in application config.

## [1.6.1] - 2025-10-14 — Arcturus

JWT RS256 signing support.

### Added

- Auth/JWT: RS256 signing support via `JWTService::signRS256(array $claims, string $privateKey)`
  for generating JWTs using an RSA private key. Requires the `openssl` extension.

## [1.6.0] - 2025-10-13 — Sirius

Minor features and DX improvements.

### Added

- DI/Compile: emit `services.json` manifest during container compile at
  `storage/cache/container/services.json` containing `shared`, `tags`, `provider`, `type`, and `alias_of`.
- CLI: `di:container:map` now prefers the compiled `services.json` in production to avoid reflection.
- Runtime: `ContainerFactory` prefers a precompiled container class in production when available.
- Router: `ConditionalCacheMiddleware` for ETag/If-None-Match and Last-Modified/If-Modified-Since 304 handling.
- HTTP: `Response::withLastModified(DateTimeInterface)` helper.
- Config: `Glueful\Config\DsnParser` with `parseDbDsn()` and `parseRedisDsn()` utilities.
- CLI: `config:dsn:validate` to validate Database/Redis DSNs from flags or environment.
- Docs: `docs/roadmap-1.6-status.md` tracking 1.6 implementation status.

### Changed

- `di:container:compile` writes both the compiled container PHP and the `services.json` manifest.

### Fixed

- Removed redundant string casts flagged by PHPStan in container boot/loader paths.

## [1.5.0] - 2025-10-13 — Orion

Notification system wiring improvements and safer email verification flow.

### Added

- DI provider for notifications: `Glueful\Container\Providers\NotificationsProvider` registers
  `ChannelManager` and `NotificationDispatcher` as shared services.

### Changed

- EmailVerification and SendNotification now prefer DI-resolved `NotificationDispatcher`/`ChannelManager`
  with a safe fallback when DI isn’t available. This enables extensions to self‑register channels/hooks
  during boot without ad‑hoc construction.
- Removed hard dependency on `ExtensionManager` checks in email verification and password reset flows.
  Channel availability and configuration are determined at send time via the dispatcher.
- Soft diagnostics: added non‑blocking logs when the email channel is unavailable or no channels succeeded
  for email verification/password reset.
- Retry command now reads retry settings from `email-notification.retry` to align with the extension’s
  configuration namespace.

### Fixed

- Resolved namespace and escaping issues in SendNotification; addressed static analysis warnings and
  long‑line formatting in EmailVerification diagnostics.

### Developer Notes

- If an Email Notification extension is installed and enabled, it will be able to register its email
  channel and hooks against the shared dispatcher during boot. Existing fallback paths remain for
  environments without DI.

## [1.4.2] - 2025-10-11 — Rigel (patch)

Dev-only tidy-ups and documentation sync. No runtime changes.

### Fixed

- PSR-4 autoloading for tests: corrected namespace in `tests/Unit/Permissions/AttributeMiddlewareTest.php` to `Glueful\Tests\...`, removing Composer warnings during autoload generation.

### Documentation

- Updated ROADMAP and site release notes to reflect the 1.4.1 install flow improvements and guidance.

---

## [1.4.1] - 2025-10-11 — Rigel (patch)

Installation flow hardening and SQLite-first defaults. Improves non-interactive installs and avoids fragile checks during initial setup.

### Added

- Post-install guidance on switching databases and running migrations after install.
- Quiet/non-interactive support propagated to install sub-commands:
  - `migrate:run` and `cache:clear` honor `--no-interaction` and `--quiet` in install `--quiet` mode.

### Changed

- InstallCommand runs migrations with `--force` by default (equivalent to `-f`).
- Install process is SQLite-only; other engines are skipped during install and can be configured afterwards.
- `cache:clear` during install now passes `--force` (and non-interactive flags when quiet) to avoid confirmation prompts.

### Removed

- Database connection health check during install (SQLite does not require a network connection and migrations surface real issues).

### Fixed

- Eliminated redundant sqlite comparison that triggered a phpstan strict-comparison warning.
- `php glueful install --quiet` no longer prompts interactively when clearing cache or running migrations.

## [1.4.0] - 2025-10-11 — Rigel

Rigel release — consolidates session management behind a single, testable API and removes legacy token storage. This refactor simplifies dependency wiring, unifies TTL policy, and improves cache‑key safety for tokens.

### Added

- SessionStoreInterface and default SessionStore implementation as the canonical session API (create/update/revoke/lookup/health).
- TTL helpers on the store: `getAccessTtl()` and `getRefreshTtl()` with provider + remember‑me support.
- SessionStoreResolver utility and ResolvesSessionStore trait to consistently resolve the store via DI with a safe fallback.
- End‑to‑end smoke script for local validation: `tools/test_session_refactor.php` (temporary; remove as needed).

### Changed

- TokenManager now defers TTL policy to SessionStore and persists sessions via the store. Static resolver unified through SessionStoreResolver.
- JwtAuthenticationProvider and SessionCacheManager resolve the store via the new trait; reduced ad‑hoc instantiation.
- SessionAnalytics prefers the store for listing sessions (falls back to cache query when needed).
- Cache keys for sessions now use safe prefixes and hashed tokens:
  - `session_data_<uuid>`, `session_token_<sha256(token)>`, `session_refresh_<sha256(token)>`.
- JWTService cleaned up; in‑memory invalidation removed; DB‑backed revocation relied upon.

### Removed

- Legacy TokenStorageService and TokenStorageInterface (all usages migrated to SessionStore).
- Deprecated code paths and comments tied to the legacy storage/invalidation.

### Fixed

- Base64URL decoding uses URL‑safe decode paths in session flows.
- Cache key sanitization for tokens prevents invalid‑character failures across cache backends.

## [1.3.1] - 2025-10-10 — Altair

Altair patch — improves CI/automation ergonomics for initial installs and cleans up static analysis.

### Changed

- Console: `install` command is now truly non-interactive when any of these flags are present: `--quiet`, `--no-interaction`, or `--force`.
  - Skips the confirmation prompt about environment variables in these modes, enabling fully unattended setup in CI/CD.
  - Keeps informative output; for silent runs use Symfony’s global `-q` as usual.

### Fixed

- Console: removed redundant `method_exists()` guard around `InputInterface::isInteractive()` to satisfy PHPStan (the method is guaranteed by the interface).
- Minor DX polish in the install flow messaging.

## [1.3.0] - 2025-10-06 — Deneb

Deneb release — refines the HTTP client with first‑class, configurable retries via Symfony’s retry system, improving resilience and clarity for API integrations.

### Added

- HTTP client retry support using Symfony `RetryableHttpClient` with `GenericRetryStrategy`.
- `Client::withRetry(array $config)` to wrap any configured client with retries.
- `ApiClientBuilder` retry configuration via `retries(...)`, `buildWithRetries()`, and `getRetryConfig()`.
- Sensible defaults and presets in builders (e.g., payments/external service) for common retry scenarios.

### Changed

- Refactored client retry behavior to Symfony’s strategy-based approach (status codes, backoff, jitter, max retries), replacing custom retry handling for a more robust and testable implementation.

## [1.2.0] - 2025-09-23 — Vega

Vega release — introduces robust task management architecture and enhanced testing reliability. Named after one of the brightest stars in the night sky, this release brings enhanced reliability and clarity to task execution and framework testing infrastructure.

### Added

- **Tasks/Jobs Architecture**: Complete separation of business logic (Tasks) from queue execution (Jobs)
  - New `src/Tasks/` directory with business logic classes
  - New `src/Queue/Jobs/` wrappers for reliable queue integration
  - Support for both direct execution and queued processing
- **Task Management System**:
  - `CacheMaintenanceTask` - Comprehensive cache maintenance operations
  - `DatabaseBackupTask` - Database backup with configurable retention
  - `LogCleanupTask` - Log file cleanup with retention policies
  - `NotificationRetryTask` - Notification retry processing
  - `SessionCleanupTask` - Session cleanup and maintenance
- **Queue Job Wrappers**:
  - `CacheMaintenanceJob`, `DatabaseBackupJob`, `LogCleanupJob`, `NotificationRetryJob`, `SessionCleanupJob`
  - Reliable job execution with failure handling and logging
- **Enhanced Console Commands**:
  - New `cache:maintenance` command with improved options
  - Updated console application structure and service provider registration
- **Comprehensive Testing Suite**:
  - Complete integration test coverage for all Tasks and Jobs
  - Enhanced test bootstrap with proper DI container management
  - Fixed test interference issues and container state management

### Changed

- **Architecture Migration**: Migrated from `src/Cron/` to `src/Tasks/` + `src/Queue/Jobs/` pattern
- **Service Registration**: Tasks and Jobs now properly registered in DI container via `TasksProvider`
- **Testing Infrastructure**: Enhanced test bootstrap for better reliability and container management

### Removed

- **Legacy Cron Classes**: Removed all classes from `src/Cron/` directory
  - `CacheMaintenance.php`, `DatabaseBackup.php`, `LogCleaner.php`
  - `NotificationRetryProcessor.php`, `SessionCleaner.php`

### Fixed

- **Test Infrastructure**: Resolved integration test failures and DI container initialization issues
- **Code Quality**: Fixed PHP CodeSniffer violations across test files and bootstrap
- **Container Management**: Fixed test state interference between unit and integration tests

## [1.1.0] - 2025-09-22 — Polaris

Polaris release — introduces comprehensive testing infrastructure and enhanced documentation to guide framework development. Like the North Star that guides navigation, this release provides developers with the tools and knowledge to build robust applications with confidence.

### Added

- Testing utilities with `TestCase` base class for application testing
- Comprehensive event system documentation covering all framework events
- Support for framework state reset in testing environments
- Complete event listener registration patterns and best practices
- Event system abstraction layer with `BaseEvent` class

### Updated

- Enhanced event system documentation with complete examples and best practices
- Improved testing infrastructure for better framework integration

### Changed

- Event system now provides clear abstraction layer over PSR-14 implementation

## [1.0.0] - 2025-09-20 — Aurora

Aurora release — the first stable release of the split Glueful Framework package (formerly part of glueful/glueful). This version establishes the framework runtime as a standalone library with comprehensive features and sets a clear baseline for future 1.x releases.

### Added

- Comprehensive permissions and authorization system.
- Alias support for services and improved provider bootstrapping.
- Core and Console service providers for out-of-the-box wiring.
- Next‑Gen Router (complete rewrite)
  - Fast static/dynamic matching with first‑segment bucketing and deterministic precedence.
  - Attribute route loader (Controller/Get/Post/Put/Delete attributes).
  - Route cache compiler with dev TTL and invalidation for both app and framework routes.
  - Standardized JSON errors for 404/405 (405 includes Allow header).
- Dependency Injection overhaul
  - DSL for service registration (Def, ServiceDef, Utils) and compile‑time service generation.
  - Compiled DI container support for faster production startup.
- Configuration & bootstrap
  - Lazy configuration cache and path helpers; clarified Framework::create(...)->boot() flow.
  - App providers via `config/serviceproviders.php`; unified discovery with extensions.
- Extensions System v2
  - Deterministic provider discovery (app providers + vendor extensions) via ProviderLocator.
  - Extension service compilation and performance improvements.
- Observability & logging
  - BootProfiler for startup timing; standardized log processor.
  - MetricsMiddleware + ApiMetricsService; pluggable tracing middleware.
- Security
  - Expanded middleware set (Auth, Rate Limiter, CSRF, Security Headers, Admin, IP allow‑list).
  - Hardened health/readiness endpoints with allow‑list support.
  - Security CLI commands: `security:check`, `security:scan`, `security:report`, `security:vulnerabilities`.
- Caching & performance
  - File cache sharding + in‑process stats cache; tagging & warmup utilities.
- File uploads
  - FileUploader now accepts Symfony UploadedFile natively; extension+MIME validation; hazard scanning.
  - S3 storage with configurable ACL and signed URLs (private by default) and TTL.
- Field selection
  - GraphQL‑style field selection and projection utilities.
- Tooling & Docs
  - Unified GitHub Actions pipeline (`php-ci`), updated PR/Issue templates.
  - Cookbook expanded, with setup (`docs/cookbook/00-setup.md`) and uploads (`docs/cookbook/23-file-uploads.md`).

### Changed

- Dependency Injection: replaced Symfony DI with a lightweight, custom container optimized for Glueful.
- Events: migrated to PSR-14 with a custom dispatcher implementation.
- Storage: migrated to Flysystem; updated configuration structure and options.
- Configuration: refactored to array-based schemas for clarity and compile-time validation.
- Validation: moved to a rules-based system with clearer composition.
- Composer dependencies refreshed to latest compatible versions.
- Router now returns standardized JSON for 404/405 via `Glueful\Http\Response::error()`.
- DI: prefer DSL‑based `services()` definitions; compiled container recommended in production.
- Configuration/env alignment:
  - `REDIS_DB` (instead of `REDIS_CACHE_DB`), `MAIL_ENCRYPTION` (instead of `MAIL_SECURE`).
  - `LOG_FILE_PATH` (replaces `LOG_PATH`), PSR‑15 toggles (`PSR15_ENABLED`, `PSR15_AUTO_DETECT`, `PSR15_STRICT`).
  - S3 controls: `S3_ACL`, `S3_SIGNED_URLS`, `S3_SIGNED_URL_TTL`.
  - `.env.example` cleanup; `LOG_TO_DB=false` by default to avoid DB dependency.
- FileUploader resolves repositories via container; improved filename handling and MIME detection.
- Route cache invalidation also watches framework `src/routes/*.php` in development.
- ExceptionHandler removed from Composer autoload "files"; PSR‑4 autoload only.

Breaking changes:

- DI container swap may affect service definitions, compiler passes, and container-aware utilities.
- Event system changes require updating listener/subscriber registration to PSR-14.
- Storage configuration keys and adapters changed to Flysystem-based configuration.
- Config and validation refactors may require updating custom rules, schemas, and boot code.

### Removed

- Legacy LDAP/SAML authentication integration.
- Queue configuration management classes.
- Custom config and serialization modules superseded by the new configuration approach.
- Symfony DI usage and related integration points.
- Legacy route and middleware system and related documentation.
- Legacy docs/SETUP.md (moved to Cookbook); deprecated report docs.
- Old monolithic CI workflow and split test workflows (replaced by single `php-ci`).

### Fixed

- Documentation updates and cleanup in the database and storage guides.
- S3 bucket config typos in `S3Storage` (`services.storage.s3.bucket`).
- PHPStan short‑ternary warnings in `RouteCache` and `FileUploader`; safer file read fallbacks.
- Numerous type‑safety and strictness improvements across cache, auth, console, and DI layers.

### Security

- Allow‑listed health/readiness endpoints; expanded security checks and CLI audits.
