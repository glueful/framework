# CHANGELOG

All notable changes to the Glueful framework will be documented in this file.

The format is based on Keep a Changelog, and this project adheres to Semantic Versioning.

> Releases before 1.80.0 are in [docs/archive/CHANGELOG-1.0-1.79.md](docs/archive/CHANGELOG-1.0-1.79.md).

## [Unreleased]

## [1.110.0] - 2026-12-21 — Baekdu

Sessions, sign-in and private files. Every password login passes the two-factor gate, a replayed refresh token ends its session, and private uploads no longer give away where they are stored. Idle users stay signed in overnight, the nightly maintenance jobs delete only what they should, and an application boots without a reachable database. Read the upgrade notes: private-upload responses, `TRUSTED_PROXIES`, `cache:maintenance` and the exit code of a failed boot behave differently. No schema changes.

### Security

- **An empty `APP_KEY` no longer signs links.** With `APP_KEY=` in `.env`, as a new application has it until it runs `generate:key`, and no `uploads.signed_urls.secret`, `SignedUrl` used the empty text as its secret, so anyone could make a valid link to any private blob whose uuid they knew. An empty secret now counts as none: `SIGNED_URL_SECRET` and `APP_KEY` of the environment are tried, then making a link fails with the existing `RuntimeException`, and no link is accepted.
- **The answers about a private blob no longer tell where its file is stored.** A bucket with a public address (`cdn_base_url`, `base_url`) serves a file to whoever knows its name, private or not, and for ever. That name was in these places:
  - `GET /blobs/{uuid}` named the download after the stored file, so anyone with a signed link could work out the permanent address. The download is now named `<uuid>.<ext>`, for public blobs too, and the `ETag` is no longer a hash of the stored name.
  - `POST /blobs` answered a private upload with the storage address. Its `url` is now a signed link to `GET /blobs/{uuid}`, or the plain route when signed URLs are off, there is no signing secret, or the access policy does not let the uploader sign; `thumb_url` is the same for a resized copy; `filename` is `<uuid>.<ext>`, and `path` is `null`. No thumbnail file is made for a private upload, since nothing could keep it private. The answer to a public upload is unchanged.
  - `GET /blobs/{uuid}/info` gave the storage address of a private blob as `url`. It is now the blob's route. `native_url` is left out for a private blob on a disk with a public address, also for `POST /blobs/{uuid}/signed-url`.
  - Stored resized copies had a name made of the image's uuid, version and settings, which a link holds or which can be guessed. It is now keyed with `app.key`, or with `uploads.signed_urls.secret` when that is empty. With neither, no copy of a private image is stored.
  - `GET /data/blobs` and `GET /data/blobs/{uuid}`, the generic resource routes, returned `url` to callers with `resource.read`. They leave it out for every blob that is not public.
  - An upload that the storage refused was answered with the storage's message, which held the name. It is now `Upload failed`, and the message is logged.
- **Every password login passes the two-factor gate.** `POST /auth/login` treats a body with a password and no `provider` as a password login, whatever other fields it has. `AuthenticationService::authenticate()` returns `null` for a password login of an account with two-factor on, since it has no challenge to answer with; `LoginOrchestrator::login()` does. A `provider`, `token` or `api_key` that is not a string is a `401` (some were a `500`).
- **`TRUSTED_PROXIES` applies to every request.** It was applied only by the container's `Request` factory, which does not run when the entry script builds the request, so behind a proxy `getClientIp()` returned the proxy's address, for rate limits, IP allow-lists, sessions and logs alike. It is now applied at boot (`Glueful\Http\TrustedProxies`). With nothing configured, proxies the application sets with `Request::setTrustedProxies()` are left alone.
- **A used refresh token that comes back ends its session.** It was refused, but the session went on. Coming back more than 30 seconds after its rotation (`RefreshTokenStore::REPLAY_GRACE_SECONDS`), it now revokes the session and its tokens, and the session's access token stops working; the log has the reason `replayed`. Within those seconds it is refused and nothing else changes, so two refreshes at the same moment no longer revoke the session. A token that was never issued changes nothing.
- **An account that may not sign in may not refresh either.** A refresh checks the account's status against `security.auth.allowed_login_statuses`, as a login does (`IdentityResolver::allowsLogin()`). It is refused before the token is rotated, so an account that is allowed back keeps its session.

### Fixed

- **Two browser tabs refreshing at once no longer sign the user out.** `POST /auth/session/refresh` answered the one that lost with a `401` that expired both session cookies, so if it arrived last it removed the cookies the other had just set. A refresh refused because the same cookie was refreshed within the last 30 seconds now leaves the cookies alone, and its `401` has the `error_code` `TOKEN_ALREADY_REFRESHED` and a message saying to retry. Every other refusal still expires both cookies and has the same body as before. `AuthenticationService::refreshLostRace()` tells the two apart for code that calls `refreshTokens()` itself.
- **Simultaneous refreshes wait for each other on SQLite.** A refresh that read inside its transaction while another was writing failed at once instead of waiting for the lock. The request that lost could not see that it had, and the one that won could fail to save its session and end it. Both now wait, as on PostgreSQL and MySQL.
- **Idle users are no longer signed out by the nightly session cleanup.** `auth_sessions.expires_at` is the access token's expiry, and the `session_cleaner` job expired every session past it. A refresh needs an active session, so anyone whose access token had run out when the job ran (midnight by default) had to sign in again, with days left on the refresh token. `SessionCleanupTask` and `SessionStore::cleanupExpired()` now expire a session only when its access token has run out and it has no active, unexpired refresh token. Sessions that never had a refresh token still end with their own expiry. Sessions an earlier cleanup already expired stay expired.
- **An expired access token is answered with `TOKEN_EXPIRED`.** `AuthMiddleware` answered it like a forged one, `401` `UNAUTHORIZED` `Invalid credentials`, so a client that refreshes on `TOKEN_EXPIRED` never did. A token this application signed whose only fault is its expiry now gets `401` with `error_code` `TOKEN_EXPIRED`, the message `Access token expired` and `refresh_available: true`; `HttpAuthFailureEvent` carries the reason `token_expired`. Forged, malformed and not-yet-valid tokens stay `UNAUTHORIZED`, and neither kind costs a database or cache read. `refresh_available` says a refresh is worth trying, not that it will succeed: a revoked session is refused by the refresh endpoint. `JWTService::hasOnlyExpired()` is the new check.
- **Old ended sessions are deleted.** Deleting revoked sessions past `session.cleanup.revoked_retention_days` (14) failed whenever one still had a refresh-token row: those are kept for `refresh_token_retention_days` (30) and reference the session, so the foreign key refused the whole delete and no session was removed. The cleanup now deletes the refresh-token rows first, then each session that has none left. Sessions marked `expired` were never deleted at all; they now follow the same retention as revoked ones.
- **`SessionCleanupJob` uses the application's configuration and reports what it did.** It built its task without the application context, so the application's database configuration, log path and retention periods were ignored. It also ran the expiry steps twice and reported the second run, which always found nothing, so the log read 0. It now runs the cleanup once. Every `cleanupType` already ran the whole cleanup and still does; the documented `options.retention_days` was never read and is no longer documented.
- **`CacheMaintenanceJob` no longer empties the cache folder.** The nightly `cache_maintenance` job and `cache:maintenance` looked for an `expires_at` that the file cache never writes, so they took every entry for a broken one. Run from the application's folder, the job deleted all of `storage/cache`, live entries and the compiled container, route cache and command manifest included; the command by default deleted every file there older than a day. They now delete the file cache's expired entries and leave everything else. They clean the folder the file cache uses (`cache.stores.file.path`, else the application's `storage/cache`); `CacheMaintenanceJob` worked on the folder the worker was started from. The job runs the maintenance once. `FileCacheDriver::purgeExpired()` is the new method, and `CacheFactory::fileCachePath()` is now public.
- **`LogCleanupJob` applies the application's log settings.** It built its task without the application context, so `logging.retention` was never read and no `activity_logs` row was ever pruned by channel, `cleanupType` `database` used the default database settings, and log files were looked for in the folder the worker was started from. All three now follow the application's configuration. The job's log line reports what was deleted; it read 0 for every `cleanupType` but `all`. An application that never logged to the database has no `activity_logs` table, and the cleanup skips it.
- **The core auth tables can be created on MySQL.** `auth_sessions.provider` is a `TEXT` column with a default, which MySQL refuses as a literal (error 1101), so the first core migration failed. The MySQL schema generator now writes a default on a `TEXT`, `BLOB` or `JSON` column as an expression, `DEFAULT ('jwt')`, which needs MySQL 8.0.13 or MariaDB 10.2.1.
- **A `Connection` opens its database on the first query, not when it is constructed.** Services hold a `Connection` from the boot on, so with pooling off an application whose database could not be reached did not boot at all: since a provider's failure stops a production boot (1.99.0), `composer create-project` of an application with sample credentials in `.env` failed at `extensions:cache`, and the installer that would have asked for the real ones could not start. The connection also reads the `database` configuration at that moment, so one made before an installer wrote the settings uses them; the engine stays the one it was constructed for, settings passed to the constructor still win, and a connection that has opened once keeps to its database.
- **A command whose application fails to start exits with 255.** The global exception handler printed the error and PHP then exited with 0, so `php glueful ... && next-step`, Composer scripts and deploys took a failed boot for a success. Web requests are answered as before.

### Upgrade Notes

- **A deploy that hid a failed boot now stops.** An uncaught exception on the command line exits with 255 where it exited with 0. If a script stops at a `php glueful` command after upgrading, that command was already failing: its output says why.
- **Run `blobs:variants:prune --all` once after upgrading.** Resized copies stored before have names that can be guessed, and stay in the bucket until then. Each copy is made again when it is next asked for. Clear the CDN's cache too if it may hold some. Do the same after changing `APP_KEY`: copies named with the old key are not found again, and count toward `max_stored_variants`.
- **Connecting can fail later than before.** `new Connection(...)` and `Connection::fromContext()` no longer throw when the database cannot be reached; the first query, or `getPDO()`, does. Code that constructs a `Connection` only to find out whether the database answers has to call `getPDO()`.
- **Names that were already given out still work.** Every private upload was answered with its permanent address, `GET /blobs/{uuid}/info` gave it, and a download with a signed link was named after the file. Where that matters, store the file again under a new name, or take the public address off the bucket.
- **Remove the thumbnails of private uploads.** With thumbnails on and `glueful/media` installed, a private upload also wrote a public thumbnail, `thumbs/<time>_<random>_thumb.<ext>` below its path prefix. Nothing in the database refers to it, and no command removes it. Look through the `thumbs/` folders and delete what must not be public.
- **Set `APP_KEY`** (`generate:key`) if it is empty. Until then uploads of private files answer with an unsigned link, and `POST /blobs/{uuid}/signed-url` fails.
- **Clients that read `path`, `filename` or `url` from a private upload** should use `blob_uuid`, and ask for a link when they need one: `path` is `null` and `url` expires. Code that calls `FileUploader::uploadMedia()` itself still gets the storage values, and must not send them to a client for a private blob.
- **A private bucket is the stronger protection.** These changes keep the names secret; only a bucket without a public address refuses the request itself. Keep private files on a disk of their own where you can.
- **Behind a proxy, check `TRUSTED_PROXIES`.** It now takes effect. The listed proxies must set or remove `X-Forwarded-For`, `-Host`, `-Port`, `-Proto` and `-Prefix` themselves, since all five are read from them. Set it also when the proxy runs on the same machine (`127.0.0.1`, `::1`); without it, every client still has the proxy's address.
- **Code that logs users in with `AuthenticationService::authenticate()`** should use `LoginOrchestrator::login()`: accounts with two-factor on now get `null`.
- **Clients must store the new refresh token from every refresh** and drop the old one. One that keeps using an old token was refused before; now its session ends too.
- **Clients matching on `UNAUTHORIZED` or `Invalid credentials` for an expired access token** should read `TOKEN_EXPIRED`; the status is still `401`.
- **Idle sessions stay `active` in `auth_sessions` until their last refresh token runs out**, where the cleanup used to mark them `expired` overnight. A query counting `status = 'active'` rows counts them too; add `expires_at > now` for sessions with a current access token.
- **The first cleanup after upgrading may delete many rows.** It removes the revoked and expired sessions that piled up, once they are past `REVOKED_SESSION_RETENTION_DAYS` (14) and have no refresh-token row left. Raise it, or export the rows, before upgrading if you keep them as sign-in history.
- **The first log cleanup after upgrading may delete many `activity_logs` rows**, if you log to the database. Channel retention (`logging.retention`, by default 365 days for `auth`, `security` and `error` and 90 or fewer for the rest in production) was not applied by the nightly job before. Raise the `LOG_RETENTION_*_DAYS` values, or export the rows, before upgrading if you need them.
- **`cache:maintenance` is not a way to clear the cache.** It removes expired entries only, and `--operation=optimizeCache` only records statistics; use `cache:clear`. Entries stored without an expiry are no longer removed every night.
- **`session-cleanup.log` labels changed** to `Ended sessions expired`, `Expired refresh tokens` and `Old ended sessions removed`, and the file is now in the application's configured log path.

## [1.109.0] - 2026-12-11 — Azmidi

Typed requests and `?fields=` answer the way clients are told they will: bad bodies are `400`s, bad values `422`s with one wording, field-selection errors in the standard envelope and refused before the handler, and every error carries a code, a UTC timestamp and the request's id.

### Added

- **Every response carries `X-Request-Id`.** It is the request's own id, the same value an error body's `request_id` carries and the request log records. The application sets it on every response, replacing any a handler set; a client-sent `X-Request-Id` is not echoed.

### Changed

- **In strict mode, a handler's `ResponseData` return type is a field contract.** On a strict route whose handler declares a `ResponseData` DTO (nullable or not, method or closure), a `?fields=` path the DTO does not have is refused before the handler runs, at any depth: `400` `INVALID_FIELDS` with every unknown path in `details.unknown`. Unknown fields were checked only against a literal whitelist and only at the top level, so such a request ran the handler (a `POST` committed) and the unknown name was silently dropped. The fields are the DTO's documented schema (`ClassSchemaReflector`, as in the generated OpenAPI); a field whose shape isn't declared (untyped `array`, `mixed`) accepts any child, a scalar, enum or date accepts none, and a DTO with its own `toArray()` has no contract. Non-strict routes are unchanged.
- **Unknown-field errors list the fields.** `INVALID_FIELDS` read `Unknown fields in strict mode.`; it now reads `Unknown fields: a, b.`, and `details.unknown` is sorted.
- **A typed request DTO's body must be a JSON object, and an unreadable one is a `400`.** Malformed JSON was a `422` with `errors.body: ["Invalid JSON body."]`; it is now a `400` with `Malformed JSON body.` in the standard error envelope. A JSON array or a bare value (`5`, `"x"`, `null`) was accepted and read as if it were the fields; it is now a `400` with `The request body must be a JSON object.`. An empty body, `{}` and an empty `[]` (what `json_encode([])` sends) still mean no fields. Handlers that read the raw body themselves are unaffected.
- **One wording per problem in request-DTO errors.** A missing field without a `required` rule reported `The {name} field is required.` (in a nested DTO, the local name); with one, `This field is required.`. Every missing field now reports `This field is required.`, keyed by its path. A path or query value that does not convert, and a list element of the wrong type, reported `The page field must be an integer.`, `... must be a number.`, `... must be true or false.` or `The ids.1 field must be of type int.`; they now report `Expected type integer.`, `Expected type number.`, `Expected type boolean.` (or `string`), as body values do.
- **Field-selection errors use the standard error envelope.** An invalid `?fields=` was a `400` with `{"error": {"code": "<REASON>", "message", "meta"}}`; it is now a `400` with `success: false`, the message, and `error.code` `400`, `error_code` `BAD_REQUEST`, `timestamp`, `request_id`, and `details` holding the reason and its members (`{"reason": "INVALID_SYNTAX", "position": 11}`). Clients that read the reason from `error.code` should read `error.details.reason`. `InvalidFieldSelectionException` is now a `RenderableException`, so one thrown outside the middleware is the same `400` instead of a `500`.

### Fixed

- **A `null` from a handler that declares a typed response is a `500`.** A handler declaring `?PostData` (a `ResponseData` DTO), `?CollectionResponse` or `?PaginatedResponse` that returned `null` sent an empty `200`; the router now raises a `LogicException` naming the handler and the declared type, which renders as a `500`. Handlers that declare no typed response (untyped, `mixed`, `void`, `?array`, ...) still send an empty `200` for `null`.
- **The OpenAPI 422 example shows the message a request-DTO failure sends.** The `ValidationErrorResponse` component's `message` example read `Validation failed`, and the auto-derived 422 for a `RequestData` handler had none; both now show `The given data was invalid.`. `docs/REQUEST_DTOS.md` shows that body too, and `docs/RESPONSE_DTOS.md` shows a `201`'s default message as `Created successfully` (it read `Created`). `Response::validation()` and `BaseController::validationError()` keep `Validation failed` for existing callers.
- **`?fields=*` selects every field.** On a route without a whitelist it returned `[]` (no field is named `*`); it now returns the data whole, and `*,author.name` keeps `author` whole too. With a whitelist, `*` still selects only the whitelisted fields, and with `useAdvancedPatterns` only what the patterns allow (`*,-password` never returns `password`).
- **A selected response is encoded as the whole one is.** The middleware re-encoded the selected data with plain `json_encode()`, so `/` and non-ASCII characters came out escaped only when `?fields=` was used. A `JsonResponse` now goes back through `setData()` with its own encoding options.
- **`?fields=` selects inside `data` instead of emptying the response.** `FieldSelectionMiddleware` projected the whole decoded response, so on a standard `{success, message, data}` envelope `?fields=id,name` found neither field at the top level and returned `[]`. A Glueful envelope is now projected inside `data` only: the object itself, or each item of a list. `success`, `message`, and the pagination keys from `Response::paginated()` and `PaginatedResponse` are kept, and a scalar or `null` `data` is left alone. A JSON payload that is not an envelope is projected whole, as before.
- **Dotted paths in `?fields=` narrow nested objects.** `RestProjectionParser` lost each path's children while building the tree, so `fields=author.name` returned `author` whole and only the parenthesised `author(name)` narrowed. `author.name` and `author.name,author.id` now behave exactly like `author(name)` and `author(name,id)`. A field selected whole stays whole when a narrower path also names it, in either order (`author,author.name`). This also applies to dotted paths in `expand`.
- **A bad `?fields=` is refused before the handler runs.** The depth, field-count and (in strict mode with a literal whitelist) unknown-field checks ran on the handler's response, so a `POST` with a bad selection committed its write and then answered `400`. `FieldSelectionMiddleware` now runs them before calling the handler, through the new `Projector::validate()`. Selections that depend on the data, such as advanced whitelist patterns, are still applied after the handler.
- **An unbalanced `?fields=` selection is a `400`.** `author(name` was read as `author(name)`, and `name)` as a field named `name)`. Both parsers now reject a selection whose parentheses do not pair up, with the reason `INVALID_SYNTAX`, the message `Invalid field selection at position n.`, and `position`: the zero-based byte offset of the stray `)`, or the end of the selection when a `(` is never closed.
- **`?fields=id,author(name)` no longer selects a field named `,`.** The parenthesised parser left the comma after a plain field in place and read it as a field, so in strict mode with a whitelist that selection was refused as an unknown field.
- **A request-DTO body value that cannot be converted to the field's type is a `422`.** `{"count": "abc"}` for an `int` field reached the constructor and failed there with a `TypeError`, a `500`. The hydrator now checks each scalar and array field before constructing, and reports `Expected type integer.` (or `number`, `string`, `array`) for that field, alongside any other field errors. The conversions it already made are unchanged: `"5"` is still `5`, `5` is still `"5"` for a string field, and `5.7` is still `5`.
- **A `null` for a request-DTO field that cannot hold one is a `422`.** `{"title": null}` for a `string` field reached the constructor and failed there with a `TypeError`, a `500`, even when the field had a default. The hydrator now reports `This field must not be null.` for that field, keyed by its path in nested DTOs. Nullable, `mixed` and untyped fields still accept `null`.
- **An integer outside PHP's range is a `422`, not capped.** `?page=99999999999999999999` bound as `9223372036854775807`, and the same in a body, as a JSON number or a numeric string. Query, route, body and `#[ArrayOf('int')]` values beyond `PHP_INT_MAX` or `PHP_INT_MIN` now report `Value is out of range.` for that field. Values at the edges of the range still bind.
- **`Response::error()` carries `error_code`, so the router's 404 and 405 do too.** Its `error` block had only `code`, `timestamp` and `request_id`, while an exception's had an `error_code` as well. Both now take the code from one table (`Glueful\Http\ErrorEnvelope::codeFor()`), so a 404 from the router reads `NOT_FOUND` like any other. The 405 keeps its `Allow` header and `details.allowed_methods`.
- **413 and 415 have their own codes and messages.** They fell through to `error_code` `"413"` and the message `An error occurred`. They are now `PAYLOAD_TOO_LARGE` and `UNSUPPORTED_MEDIA_TYPE`, with `Payload Too Large` and `Unsupported Media Type` when the error has no message of its own.
- **Error timestamps are UTC.** `error.timestamp` followed the server's timezone (`-05:00` on a server set to New York). Error bodies from `Response::error()`, the exception handler and `SecureErrorResponse` now use UTC with a `+00:00` offset.
- **The request log records the request's own id.** `Application::handle()` read the id before the per-request reset, so the log line carried the previous request's id (or one the reset discarded), not the one in the response.

### Upgrade Notes

- **Field-selection error bodies changed.** A bad `?fields=` is still a `400`, but in the standard error envelope: read the reason from `error.details.reason` (it was `error.code`) and its members from `error.details` (they were in `error.meta`). `error.code` is now the status, `400`.
- **Request-DTO bodies must be JSON objects.** Malformed JSON is a `400` `Malformed JSON body.` (it was a `422` with `errors.body`), and a JSON array or bare value is a `400` `The request body must be a JSON object.` (it was read as the fields). An empty body, `{}` and `[]` still mean no fields.
- **Request-DTO messages changed.** Clients matching on message text: every missing field reads `This field is required.`, and a path, query or list value of the wrong type reads `Expected type integer.` (`number`, `boolean`, `string`). A `null` for a non-nullable field is now `422` `This field must not be null.`, and an integer outside PHP's range is `422` `Value is out of range.` (it was capped).
- **Strict `#[Fields]` routes whose handler declares a `ResponseData` return type now refuse unknown `?fields=` paths** with `400` `INVALID_FIELDS` before the handler. Check strict routes' clients for selections naming fields the DTO doesn't have; non-strict routes are unchanged.
- **`?fields=*` returns every field** on a route without a whitelist; it returned `[]`.
- **A handler declaring a typed response that returns `null` is now a `500`** (it was an empty `200`). Return the DTO, or drop the typed return type for an intentionally empty response.
- Error `timestamp`s are now UTC, and every response carries `X-Request-Id`; a proxy or client that sets its own `X-Request-Id` gets the server's id back, not its own.

## [1.108.1] - 2026-12-10 — Azha

PostgreSQL soft-delete detection resolves tables like the query does, and aggregates quote their identifiers.

### Fixed

- **PostgreSQL: the soft-delete filter resolves a table the way the query does.** Whether a table has `deleted_at` was looked up in `information_schema.columns` by bare name in any schema. A same-named table in another schema decided for this one (a query on a table without `deleted_at` then failed with an undefined-column error), and a schema-qualified name (`app.orders`) never matched, so its deleted rows were returned and deletes were hard. It now asks `pg_catalog` for the same quoted identifier through the connection's `search_path`, which honours a schema qualifier and case-preserved names. It is also cheaper: about 130 µs per table against about 780 µs (median on a local PostgreSQL 19, mostly warm queries on fresh connections), and every request pays it once for each distinct table it reads. The answer is still cached per connection, so a `search_path` changed mid-connection is not picked up; keep it fixed (`DB_PGSQL_SCHEMA`). MySQL and SQLite are unchanged.
- **`count()`, `exists()` and `max()` quote the table, and `max()` its column, the way `get()` does.** They put both into the SQL bare, so a table or column named with a reserved word (`check`, `order`) failed there on every driver while `get()` worked, and on PostgreSQL a mixed-case table or column was folded to lowercase and not found. The select builder gains `buildFromClause()` and `formatColumnReference()` (also on `SelectBuilderInterface`), which these use.

### Upgrade Notes

- A custom `SelectBuilderInterface` implementation must add `buildFromClause()` and `formatColumnReference()`; the framework's own `SelectBuilder` is the only one in the ecosystem.
- Keep the PostgreSQL `search_path` fixed per connection (`DB_PGSQL_SCHEMA`); the soft-delete answer is cached per connection.

## [1.108.0] - 2026-12-10 — Azha

Public requests stop building the auth stack, logging stops authenticating, forged tokens are refused without I/O, and framework route changes invalidate the route cache.

### Added

- **`Glueful\Container\TracksResolvedServices::isResolved($id)`**, implemented by the runtime and the compiled container: whether a shared service already exists, without building it. A compiled container written by an earlier release doesn't implement it; code checking for the interface falls back to `has()` until the container is recompiled.

### Changed

- **The per-request resets only touch services this process has already built.** They called `has()` then `get()` on the session store, token manager, auth guard and request context, which built all four, and the PSR-7 request, database connection and cache behind them, on every request, including public ones that never authenticate. A service first built mid-request is still reset at the next request boundary.
- **A log record's `user_id` comes only from the identity already on the request** (`auth.user`, then the legacy `user` attribute), through the new `Glueful\Logging\RequestUserIdResolver`. Resolving it used to build the authentication service and validate the request's bearer token again on every record. A request that hasn't been authenticated (a public route, or one refused before authentication) now logs no `user_id`, even when it carries a bearer token.
- **`JwtAuthenticationProvider` verifies a token's signature and expiry before asking the session store about it**, so a forged, malformed or expired token is refused without a cache or database read. It reads the token from the request being authenticated first, and only then from `RequestContext` and its fallbacks. A token that fails verification now reports `Invalid or expired authentication token`.

### Removed

- **`Glueful\Database\Execution\ResultProcessor`, `ResultProcessorInterface` and `QueryBuilder`'s `$resultProcessor` constructor argument.** Deprecated and unused (the query executor fetches rows itself), it was still built for every query. Code that constructs a `QueryBuilder` directly drops that argument; the arguments after it move up one place.

### Fixed

- **The compiled route table is invalidated when the framework's own route or config files change.** `RouteCache` looked for them under `src/routes` and `src/config` instead of the package root, so they never reached the cache signature: after a framework upgrade that changed one of its route files or config defaults, an app kept serving the table compiled before it until the cache was cleared by hand. The first boot after upgrading rebuilds the table once. `ROUTE_CACHE_CONFIG_WHITELIST` now names the framework's copy of each listed config file too.

### Upgrade Notes

- Code that constructs a `QueryBuilder` directly drops the `$resultProcessor` argument (the one after `$queryExecutor`); none of the framework's extensions do.
- Run `php glueful container:compile` after upgrading so production's compiled container gains `isResolved()`; until then the request resets build services as before.
- Logs from requests that were never authenticated no longer carry `user_id`, even with a bearer token present.
- The first boot after upgrading rebuilds the route cache once.

## [1.107.0] - 2026-12-08 — Atlas

Scheduled tasks get stable ids, one outcome event per run, and `queue:scheduler run --job`.

### Added

- **Stable scheduled-task ids, and a read-only `JobScheduler::inventory()`.** Every task now has an id: `db:{name}` for a stored task and `mem:{key}` for an in-memory one, where the key is the optional `id` (on `JobScheduler::register()`'s new fourth argument, or on a `schedule.jobs` entry) and otherwise the name. An unnamed `register()` task is named `job_{n}`, so its id depends on registration order: give a task a name or an id to keep its id stable. The two namespaces never collide, and a name that happens to look like an id (`mem:x`) is still just a name. `getJobs()` entries carry `id` and `ambiguous`; two in-memory tasks that share a key are both kept and both marked ambiguous, and `register()` logs a `Scheduled jobs share an id` warning. Enabled stored rows that share a name with no persistent config entry to collapse them (duplicates an earlier release inserted) are likewise all kept, all `db:{name}` and all marked ambiguous, with the same warning logged once per id when the scheduler is constructed. `JobScheduler::inventory(ApplicationContext)` lists the tasks the scheduler loads at construction (not tasks app code adds later with `register()`) as `ResolvedJob` objects (an in-memory one carries its `key`), using the same pure `ScheduleResolver` the constructor uses, and issues only `SELECT`s: a persistent entry that execution would `INSERT` or `UPDATE` is listed without being written. It throws a `\RuntimeException` when the store is on but `scheduled_jobs` can't be read. `runJob($identifier)` runs the first task matching a name, uuid or id.
- **`schedule.database_store` is now read by the scheduler.** Default `true`, so nothing changes until an app sets it to `false`; with it off, constructing a scheduler, running it and `inventory()` no longer read `scheduled_jobs`, and a `persistence: true` task runs in memory with a warning instead of failing.
- **One outcome event per scheduled-task run: `Glueful\Events\Scheduler\ScheduledJobSucceeded` and `ScheduledJobFailed`.** Due, forced and single runs go through one path and dispatch exactly one of them through the PSR-14 dispatcher, after the task's lock is released. Both carry `id`, `name`, `schedule`, `ambiguous`, `startedAt`, `finishedAt` and `durationMs`; `ScheduledJobFailed` adds `phase`, `error`, `exceptionClass` and `releaseError`. The phase is `acquire` when the lock couldn't be taken and the task never ran, `run` when the task threw (with any release failure that followed in `releaseError`), and `release` when the task succeeded but releasing its lock failed; a lock conflict is a skip and fires nothing, and so is a lock manager that returns without running the task, which is logged as a `Scheduled job did not run: the lock manager returned without running it` warning. `JobScheduler`'s constructor takes the dispatcher as an optional third argument and otherwise resolves `Psr\EventDispatcher\EventDispatcherInterface` from the container when bound. A throwing listener is logged (`Scheduled job outcome listener failed`) and never changes the run or its result.
- **`queue:scheduler run --job=<id>` and `JobScheduler::runJobById()`.** Runs the one task with that id (`db:{name}` or `mem:{key}`) under its lock, through the same path as due and forced runs, so it fires one outcome event. The match is strict: the id is compared only with task ids, never with a name or uuid. An unknown id, or an id shared by more than one task, throws `\InvalidArgumentException` (the command prints it and exits 1). The command prints `✓`, `✗`, `already running` or `did not run (the lock manager did not run it)` (by the skipped entry's `reason`) and exits 1 only on a failure. `--job` is valid with `run` only and not with `--force`, and an empty `--job=` is refused. `queue:scheduler list` now shows each task's id, and the `work` loop prints the same skip line for a skipped task.

### Changed

- `runAllJobs()` (`--force`) and `runJob()` now take the task's lock; a forced run skips a task already running instead of running it twice. Result entries gain `skipped`, and a skipped entry carries `reason`: `already_running` for a lock conflict, `not_run` when the lock manager returned without running the task (both keep `ok: true`). `runJob()` returns `null` when the task is already running, as it does when not found. `runJob()` and `runAllJobs()` now go through `executeJob()`, so they log `Executed scheduled job` and the lock lines, and a subclass's `executeJob()` override now affects forced and single runs.

### Fixed

- A failing stored task no longer gets a second 'Lock error:' job_executions row and 'Lock error' log; those now mean the lock itself failed. Both are written only when a lock manager is in use, on due, forced and single runs alike.

### Upgrade Notes

- `runJob()` keeps matching the first task by name or uuid (and now also id); only `runJobById()` and `--job` are strict about ids.
- Give tasks that share a name an explicit `id` (config `'id' => '...'`) to track and re-run them separately.
- `runJob()` returns `null` when the task is already running.
- Overriding the protected `runJobWithLock()` no longer changes how due runs execute; due, forced and single runs all go through one internal path.
- A task that itself throws `LockConflictedException` after starting is now reported as a failed run, not as skipped.

## [1.106.0] - 2026-12-06 — Atik

Binding providers can refuse an id; the webhook management routes get a route switch.

### Added

- **Binding providers can refuse an id: `Glueful\Bindings\Contracts\ValidatesBindingTargets`.** Creating a bound webhook subscription or API key only checked that some provider was enforcing the binding's type, so any id of that type was accepted, including an owner that doesn't exist or is inactive. A provider can now also implement `ValidatesBindingTargets::accepts(ApplicationContext, Binding): bool`, and the new `BindingRegistry::accepts()` combines it with `enforcing()`. `Webhook::subscribe()` and `ApiKeyService::create()` both call it, so the framework's `/webhooks/subscriptions` route, an application's own routes and the `apikey:create` command are all refused the same way: `BindingRefusedException`, which the webhook route returns as `422` with the reason. Providers that don't implement the interface accept any id, as before.
- **Route switch for the webhook management routes: `api.webhooks.routes.enabled`** (`WEBHOOKS_ROUTES_ENABLED`, default on). Applications that manage webhooks through their own endpoints, or not at all, can turn off `/webhooks/subscriptions` and `/webhooks/deliveries`. Before this they couldn't: registering the same route again fails a fresh boot. Dispatching and delivery are unaffected. Like the other framework switches, a change rebuilds the cached route table on the next boot.

### Upgrade Notes

- Nothing changes until a binding provider implements `ValidatesBindingTargets`; existing providers accept any id, as before.
- Code that caught `BindingRefusedException` from `Webhook::subscribe()` or `ApiKeyService::create()` may now also see it for an id the provider refuses. The webhook create route's `422` body now carries the refusal reason instead of a fixed message.
- Apps with their own copy of `config/api.php` can add `'routes' => ['enabled' => env('WEBHOOKS_ROUTES_ENABLED', true)]` under `webhooks`; without it the switch uses its default (on).

## [1.105.6] - 2026-12-05 — Aspidiske

Schedulers release their pooled connection; the OpenAPI server URL honours `BASE_URL`.

### Fixed

- **The OpenAPI server URL falls back to `BASE_URL`.** The framework's `config/documentation.php` resolved the documented server from `API_SERVER_URL` and then `APP_URL`, skipping `BASE_URL`, the app's canonical address (`app.urls.base`). The skeleton's copy already did this, but apps without that copy documented `http://localhost` when only `BASE_URL` was set. The order is now `API_SERVER_URL`, then `BASE_URL`, then `APP_URL`.
- **A dropped `JobScheduler` releases its pooled database connection.** The scheduler kept its job closures in `$this->jobs`, and each one was bound to `$this`. That reference cycle kept a scheduler, its `Connection` and the pooled handle alive until PHP's cycle collector ran. A second scheduler on SQLite (one-connection pool) waited out the full 30-second acquisition timeout. On other drivers, every scheduler created in a long-running process held a pool slot. The closures are now static and capture only the application context.
- `config/queue.php`: the worker-options comment no longer describes auto-scaling and resource limits, which moved to `glueful/queue-ops`.

### Documentation

- Removed references to code deleted or moved in 1.105.0–1.105.1. `SECURITY_NOTES.md` no longer lists the removed `LogManager::logApiRequest()`, and `RESPONSE_DTOS.md` no longer lists `ConfigController`. `openapi-hybrid-documentation.md` is now marked as shipped in 1.59.0 and points at the split `ParameterDocBuilder` / `ResponseDocBuilder` methods.

## [1.105.5] - 2026-12-05 — Aspidiske

The client IP honours trusted proxies only.

### Security

- **The client IP no longer trusts forwarding headers from any client.** `RequestContext::getClientIp()`, which supplies the `ip_address` stored on auth sessions and the IP in `AuthenticationFailedEvent`, took the first `X-Forwarded-For` or `X-Real-IP` entry from any caller. `Utils::getClientIp()` also read `CF-Connecting-IP`, `Client-IP` and similar headers, and `LockdownMiddleware` fell back to them when Symfony returned no address. A client could therefore set the address recorded in sessions, audit and security logs. All three now resolve the address the same way as `Request::getClientIp()`: forwarding headers count only when the connecting address is in `security.trusted_proxies`. Apps behind a load balancer must list it there, which the rate limiter and IP allowlists already required. `X-Real-IP` and the vendor headers are no longer read.

## [1.105.4] - 2026-12-05 — Aspidiske

Pooled database connections honour the configured SSL mode.

### Security

- **Pooled connections honour the database SSL mode.** With pooling on (the default), `ConnectionPoolManager` built its DSN and PDO options from its own copy of the code, which never received the pgsql `sslmode` and `connect_timeout` or the connect-timeout option. A production `sslmode=require` (the default when `APP_ENV=production`) was dropped for every pooled connection, leaving libpq's `prefer`, which falls back to an unencrypted connection. Pooled and direct connections now open handles the same way.

### Changed

- **`Connection` opens handles through `Glueful\Database\PdoConnector`** (`@internal`): the DSN, PDO options and pgsql `search_path`, shared with `ConnectionPoolManager`, whose duplicate `buildDSN()`/`buildPDOOptions()` are removed. A pooled SQLite connection with no configured path now resolves `DB_SQLITE_DATABASE` like a direct one, instead of opening `:memory:`.

### Upgrade Notes

- No configuration or schema changes. With pooling on, pgsql connections now use the configured `sslmode` (`require` by default in production): a server without TLS that pooled connections silently reached in plaintext now refuses them, as direct connections already did. Set `DB_PGSQL_SSL_MODE` explicitly if that server is intentionally unencrypted.

## [1.105.3] - 2026-12-05 — Aspidiske

Internal refactor of the blob upload controller; no behaviour change.

### Changed

- **`UploadController` split.** Serving a blob's bytes (stored file with Range and ETag, resized variants, cache and security headers) moved to `Glueful\Uploader\BlobResponder`, and the access decisions (uploads.access mode, signed-URL check, visibility gate, shareability) to `Glueful\Uploader\BlobAccessGate`, both `@internal`. The controller's constructor and its public `blobUrl()`, `nativeUrlFor()` and `nativeUrlViaRegistry()` are unchanged. No behaviour change.

### Upgrade Notes

- None. No public API, configuration or schema changes.

## [1.105.2] - 2026-12-05 — Aspidiske

Health checks stop disclosing configuration; `Router` split into focused collaborators.

### Changed

- **`Router` split into focused collaborators.** The 1,640-line class keeps registration, groups, matching, `dispatch()`, named routes and route switches, and delegates the rest to `@internal` classes in `Glueful\Routing\Internal`: `HandlerInvoker` (argument resolution, DTO hydration, `#[ResponseStatus]`, per-request controller binding), `MiddlewarePipeline` (pipeline build/cache, middleware and PSR-15 resolution), `ResponseNormalizer` (return value → Response), `PreflightCors` (automatic OPTIONS headers) and `CachedRouteHydrator` (routes from the route cache). No behaviour change: responses from a dispatch snapshot (preflight, HEAD, 404/405, auth, validation) are identical. The protected `maybeWrapPsr15Middleware()` (from `Psr15MiddlewareResolverTrait`) is no longer on `Router`.

### Security

- **Health checks no longer disclose configuration or exception text.** With the migrations table missing, the public `/health` endpoints returned `_debug_env` and `_debug_config` blocks (database host and name, the server's base path) whatever `app.debug` was set to, and a failed database or cache check returned the raw exception message, which can name hosts, users or credentials. The debug blocks are removed; exception text is shown only with `app.debug` on and is otherwise logged.

### Fixed

- **`[$instance, 'method']` route handlers dispatch.** They registered, but dispatching one passed the object to the container as a class name and threw a `TypeError`.

### Upgrade Notes

- No configuration or schema changes. Monitors that parsed exception text from a failed health check now get a short summary (`Database error`, `Cache error`) unless `app.debug` is on; the full text is in the framework log.
- `Router` no longer has the protected `maybeWrapPsr15Middleware()`; only a subclass calling it is affected.

## [1.105.1] - 2026-12-05 — Aspidiske

Internal refactor of the OpenAPI reflect generator; no behaviour change.

### Changed

- **`RouteReflectionDocGenerator` split into focused builders.** The 1,600-line class now assembles each operation and delegates parameters to `ParameterDocBuilder`, request bodies to `RequestBodyDocBuilder`, responses to `ResponseDocBuilder`, and handler reflection to `HandlerReflector` (all `@internal`). No behaviour change: the generated OpenAPI paths are byte-identical.

### Upgrade Notes

- None. No public API, configuration or schema changes; generated OpenAPI output is unchanged.

## [1.105.0] - 2026-12-05 — Aspidiske

Dead-code removal: unreachable, broken or superseded APIs.

### Removed

- **`Glueful\Controllers\ConfigController`.** It was registered in the container but no route ever pointed at it, so its config-file read/write endpoints were unreachable. An app that routed to it itself should stop: it wrote to config files on disk.
- **`DocGenerator`'s old JSON-definition pipeline**: `generateFromJson()`, `generateFromRoutes()`, `generateFromRouteFiles()`, `generateFromExtensions()`, `generateFromExtensionFiles()` and `addRouteWithFieldsAttribute()`, with their private helpers. They read `documentation.paths.route_definitions` / `extension_definitions`, keys removed in an earlier release, and nothing called them; the OpenAPI spec comes from `OpenApiGenerator` (route reflection, resource routes and `docs/json-definitions/*.json` fragments), which is unchanged.
- **`CSRFMiddleware::withApiExemptions()`, `forSpa()` and `forApi()`.** They built the middleware with no cache, so the tokens they issued were never stored and never validated; `withApiExemptions()` also exempted stale `api/auth/*` paths. Use the `csrf` middleware alias, `CSRFMiddleware::forContext()` or `fromConfig()`.
- **`AdminPermissionMiddleware::superuser()`, `systemAdmin()`, `userAdmin()`, `contentAdmin()` and `readOnly()`.** They built the middleware with no container or application context, so it had no permission manager or user provider to check against. Use the `admin` route middleware alias, which resolves it from the container.
- **`LogManager::logApiRequest()`**, with the `formatExecutionTime()`, `getClientIp()`, `getRequestBody()`, `getAuthInfo()` and `isJson()` helpers only it used. Nothing called it; request logging is done by `RequestResponseLoggingMiddleware` and the API metrics pipeline.

### Upgrade Notes

- No configuration or schema changes. Code calling a removed method fails with an undefined-method error; each entry above names the replacement.

## [1.104.1] - 2026-12-05 — Ascella

FormRequest custom messages reach the client.

### Fixed

- **A `FormRequest`'s `messages()` never reached the client.** The exception handler rendered the raw validation errors, not the ones with custom messages applied. It now renders the formatted errors.
- **Custom messages are matched to the rule that failed.** `messages()` keys like `email.required` were matched by searching the default message text for the rule name, so `email.email` could replace a "The email field is required." error. The validator now records which rule produced each error and the rule parser each rule's name (internal methods), and `FormRequest` applies `field.rule`, then `field`, exactly. `FormRequest::failedValidation()` now receives the errors with the messages already applied.

### Removed

- **`FormRequest::attributes()`.** It was meant to rename fields in error messages, but nothing ever read it, so overriding it had no effect. Word errors with `messages()` instead. A subclass that still defines `attributes()` keeps working; the method is simply no longer part of `FormRequest`.

## [1.104.0] - 2026-12-05 — Ascella

Repeated boots in one process: routes load again, and harnesses can start from clean static registries.

### Upgrade Notes

- A test case that overrides `createApplication()` to boot a fresh app per test should call `Framework::resetStatics()` before booting, so extension query hooks do not stack across tests. A harness that keeps reusing one app must not call it.
- Calls to `RouteManifest::reset()` or `ServiceProvider::resetLoadedRoutes()` before a boot can be removed.

### Added

- **`Framework::resetStatics()`** clears the process-wide state a boot fills: the route-file latches, `Connection` table and insert hooks, `QueryExecutor` interceptors and execution wrappers, recorded provider failures, and per-request statics. Extensions register those hooks in static registries bound to their boot's services, so a process that boots one app after another (a test harness booting one app per test) otherwise stacks another set on every boot. Do not call it while an earlier app is still in use: that app would lose its extensions' hooks. `Glueful\Testing\TestCase::createApplication()` now calls it; a test case that overrides `createApplication()` and boots a fresh app should call it too.

### Fixed

- **A second boot in one process got a router with no routes.** The route manifest and each extension's routes file were loaded once per process, so a later boot (a test suite booting per test, an app rebooting with other config) skipped them, unless routes came from the route cache. A repeat boot now loads them again. Test code that called `RouteManifest::reset()` or `ServiceProvider::resetLoadedRoutes()` before booting no longer needs to.

## [1.103.0] - 2026-12-05 — Arneb

Request context and response wrapping that hold up in long-running workers; shared cache tag mappings stay consistent.

### Upgrade Notes

- If you call `JsonResource::wrap()` or `withoutWrapping()` while handling a request, switch to the new per-response `withWrapper()` / `withoutWrapper()`: the static calls change every later response in a worker.
- `RequestContext` now reflects the request passed to `Application::handle()`. Code that changed `$_SERVER` mid-request and expected `RequestContext` to pick it up on the next reset should read the request instead.

### Added

- **`JsonResource::withWrapper(?string)` and `withoutWrapper()`** set the wrapper key for one response. The static `wrap()` and `withoutWrapping()` change it for every resource in the process (also when called on a subclass that does not redeclare `$wrap`), so they belong at boot: called while handling a request, they also changed every later response a long-running worker sent. Their docblocks now say so.
- **`ServerRequestFactory::fromSymfony()`** builds a PSR-7 request from a Symfony request, parsing a JSON body as `fromGlobals()` does.

### Fixed

- **`RequestContext` described the globals, not the request being handled.** It was rebuilt each request from `$_SERVER`, `$_COOKIE` and the request body, which a worker server that hands the application a request object without filling the globals leaves empty or stale, so bearer-token lookups through `RequestContext` (`TokenManager`, `RequestUserContext`) found nothing. `Application::handle()` now binds the PSR-7 request (`ServerRequestInterface`) built from the request it handles, and `RequestContext` is reset from it at the start of each request. Under PHP-FPM and FrankenPHP the globals already matched.
- A JSON body that decodes to a scalar no longer makes `ServerRequestFactory::fromGlobals()` throw; only an object or array becomes the parsed body.

- **Cache tag mappings could lose tags and miss keys across processes.** `CacheTaggingService` keeps its tag-to-key mappings in the shared cache and writes them back whole, but read them only once per process (and `tagCache()` not at all). A long-running worker kept a stale copy, so `invalidateByTag()` missed keys other processes had tagged, and its next write erased the tags they recorded. The mappings are now read from the cache at the start of every operation.
- **`PermissionManager`'s debug log grew without limit.** With debug mode on, every permission check appended to a process-wide log; it now keeps the most recent 1000 entries.

## [1.102.1] - 2026-12-05 — Arkab

More request isolation for long-running workers.

### Upgrade Notes

- In a long-running worker, a transaction still open when a request ends is now rolled back and a warning is logged. Commit or roll back every transaction you begin within the request.

### Fixed

- **Services that get `Request` from the container saw the first request in a long-running worker.** The container's `Request` (and its `'request'` alias) was built once from the globals, so in a worker `SecurityManager`, `AuthenticationService`, `Cors`, `RequestHelper`, `ValidatedRequest` and anything else resolving it read the first request's path, headers and client IP. `Application::handle()` now binds the request it is handling. PHP-FPM was not affected.
- **A transaction a request left open carried into the next request in a long-running worker.** Database handles are shared by the whole process, so a request that began a transaction and never committed or rolled it back made the next request's writes part of it, and the connection's transaction level stayed raised, so its next `begin()` created a savepoint instead of a transaction. At the end of each request (`terminate()`), open transactions are now rolled back and a warning is logged (new `Connection::rollBackAbandonedTransactions()`). Nothing is rolled back at the start of a request, so a test that wraps `handle()` in its own transaction is unaffected. Pooled connections already rolled back on release.
- **`Container::load()` now replaces a service that was already resolved.** The development container kept serving the old instance after a re-pin; the compiled production container already replaced it.

## [1.102.0] - 2026-12-05 — Arkab

Request isolation for long-running workers.

### Upgrade Notes

- Upgrade promptly if you run under a long-running worker (`APP_LONG_RUNNING`: RoadRunner, Swoole, FrankenPHP): before this release a worker could authorize a request as the first user it served. PHP-FPM deployments are not exposed but should still upgrade.
- `request_id()` now changes per request in a worker. Code that relied on it staying constant across requests in one process should keep its own id.
- The request-lifecycle resets now also run in production and at the start of each request. A custom `onBeginRequest`/`onEndRequest` hook still runs; nothing to change.

### Security

- **Long-running workers attached the first request's user to later requests.** Under `APP_LONG_RUNNING` (RoadRunner, Swoole, FrankenPHP) one process serves many requests, but `RequestUserContext` computed its request id once per process and was never reset, so after the first authenticated request it kept that user, token and permissions. `AuthMiddleware`'s enrichment step then set `auth.user` (with that user's roles and permissions) on every later request, and permission gates and `#[RequireScope]` authorized the new caller as the first user. PHP-FPM and other one-request-per-process setups were not affected. Fixed in three layers:
  - `AuthMiddleware` keeps the enriched `auth.user`, `auth.user.uuid`, `auth.roles`, `jwt.claims` and `tenant.id` only when they describe the user this request authenticated as; otherwise it restores what was there and builds `auth.user` from the authenticated user.
  - `RequestUserContext` is reset in place between requests (new `RequestUserContext::resetRequestState()`; `cleanup()` now calls it), at the start and the end of every request.
  - Controllers extending `BaseController` are shared services, so the request, user and token their constructor captured belonged to the first request. The router now points them at the current request before each action (`BaseController::useRequest()`, internal), and on an authenticated route `$currentUser` is the `auth.user` the auth middleware verified from that request.

### Fixed

- **Per-request resets never ran in production.** The request-lifecycle hooks (session and token caches, the authentication guard, `RequestContext`) were registered only when the container was the development `Container` class. Production builds a compiled container, so in a long-running production worker none of them ran. They are now registered for any `RebindableContainer`, and also run at the start of each request, which covers callers that `handle()` without `terminate()`.
- **`request_id()` returned the same id for every request a worker served**, so logs, traces, metrics and response envelopes from different requests shared one id. It is now generated per request (`Glueful\Http\RequestId`) and cleared between requests.
- In development, the query monitor and field-selection metrics accumulated across requests in a worker (totals reported as one request's, false N+1 warnings, unbounded memory). They are now cleared at the start of each request.

### Internal

- Release history before 1.80.0 moved verbatim from `CHANGELOG.md` and `ROADMAP.md` to `docs/archive/CHANGELOG-1.0-1.79.md` and `docs/archive/ROADMAP-1.0-1.79.md`. The root files keep 1.80.0 onward and link to the archives.
- Removed 62 test methods that only ever skipped: `ExtensionServiceCompilerTest` (for a compiler deleted long ago), the all-placeholder `ORM\ModelTest`, and the placeholder methods in `ORM\RelationsTest` and `ORM\SoftDeletesTest`. None had assertions (the suite's assertion count is unchanged), and the ORM is covered by the integration suite. The suite now reports 4 skips, all environment-dependent (Redis, OPcache, CLI infrastructure), so a new skip stands out.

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
