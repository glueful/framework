# Bound API Keys and Webhooks — Design

**Status:** approved by owner 2026-12-03 (§8: D1–D4 all as recommended); revised 2026-12-03 after
review (§9). Design only; no build scheduled.
**Repo scope:** framework (columns, contract, auth and dispatch hooks) and glueful/tenancy (the
`tenant` binding). Additive: an install without tenancy, and every existing key and
subscription, behaves as today.
**Release order:** framework minor first, then tenancy pinning it.

## 1. Intent and why

A multi-tenant app on Glueful wants each business to have its own integrations:
- an API key that can only ever act inside that business;
- webhook subscriptions that receive only that business's events.

Neither is possible today:

- **API keys belong to a user and nothing else** (`api_keys.user_uuid`).
  - Tenancy picks the business per request from a selector (header, domain, path, JWT claim) and
    checks the user's membership.
  - So a key works for every business its user belongs to: one leaked key from a user in three
    businesses reaches all three.
- **Webhook subscriptions have no owner at all.**
  - `WebhookDispatcher::dispatch()` sends every event to every active subscription that listens
    to it.
  - So business A's `order.placed` would reach business B's endpoint.

Each app could add its own binding tables, as Commerce did for seller keys
(`commerce_seller_api_keys` over core `api_keys`). That approach puts the security rule in every
app, and each app has to get it right on every request.

**The core/extension boundary still holds.** Tenancy is an extension, and core can't name
tenants. Core gains a generic, opaque **binding** (`type` + `id`) and one contract. Tenancy is
one implementation, binding type `tenant`. Others can use the same seam, for example a
marketplace seller or an organisation.

## 2. What exists today (verified)

- **`api_keys`** (`migrations/auth/003`, published):
  - columns `uuid`, `user_uuid`, `name`, `key_prefix`, `key_hash`, `scopes`, `allowed_ips`,
    `expires_at`, `rotated_from_id`, `revoked_at`;
  - `ApiKeyService::create/verify/rotate/revoke/forUser`;
  - created from the CLI only (`api-key:create`), with no HTTP management.
- **`ApiKeyAuthenticationProvider::authenticate()`:**
  - verifies the key and resolves the user through `UserProviderInterface`;
  - sets `authenticated`, `user_id`, `user_data`, `auth_method = api_key`, `api_key_scopes` and
    `api_key_uuid`.
- **`webhook_subscriptions` / `webhook_deliveries`** (`migrations/webhooks/001`, published):
  - subscriptions have `url`, `events`, `secret`, `is_active` and `metadata`;
  - deliveries point at `subscription_id`.
- **Dispatch:**
  - `WebhookDispatcher::dispatch(event, data, options)` loads active subscriptions and filters
    them with `listensTo()`.
  - `WebhookEventListener` calls it synchronously when a `#[Webhookable]` /
    `DispatchesWebhooks` event fires. That happens inside the request, or inside the job that
    raised the event.
  - `DeliverWebhookJob` later loads the delivery by id.
- **Management API** (`routes/webhooks.php`): platform permissions `system.config.view|edit`.
- **Tenancy:**
  - `TenantResolutionPipeline` resolves a selector, then requires an active tenant and (by
    default) an active `TenantMembership` for `auth.user.uuid`. A bypass principal is the
    exception.
  - `conflictReject` already refuses a header and a JWT claim that disagree.
  - A bypass principal gets `tenancy.bypass = forAnyTenant`, and `ORM\Scopes\TenantScope`
    then applies **no** tenant predicate.
  - `TenantMiddleware` in `soft` mode catches not-found and access-denied, clears the tenant and
    continues; `optional` routes and profiles with `requireMembership: false` also let a request
    through without a membership check. Routes without the middleware never run the pipeline.
  - `DeliverWebhookJob` reads the subscription's current `url` and `secret` at send time.
  - Queued jobs carry the tenant (`PropagatesTenant`).
  - Tenancy's row-level strategy scopes only tables registered through `TenantTableRegistry`.
    Neither core table is registered, and this design keeps it that way.
- **The framework does not depend on `glueful/contracts`** (contracts depends on the
  framework). So the new seam is a core contract, and tenancy implements it.

## 3. The model

A **binding** is an opaque pair, `{type: string ≤ 32, id: string ≤ 64}`. Core stores it,
compares it for equality and passes it on. It never interprets it.

| Thing | Unbound (`null`, every existing row) | Bound |
|---|---|---|
| API key | acts as its user, wherever the user may act (today) | acts as its user **only inside its binding** |
| Webhook subscription | platform-wide: see §8 D3 | receives only events raised inside its binding |

## 4. Core (framework)

### 4.1 Storage

These are additive migrations, because both tables are published:
- `migrations/auth/004_AddApiKeyBinding`;
- `migrations/webhooks/002_AddWebhookSubscriptionBinding`.

Each adds nullable `binding_type` (string 32) and `binding_id` (string 64), plus an index on
`(binding_type, binding_id)`. Both are null, or both are set.

### 4.2 The contract

```php
namespace Glueful\Bindings;

final readonly class Binding { public function __construct(public string $type, public string $id) {} }

namespace Glueful\Bindings\Contracts;

interface BindingProvider
{
    /** The ONE binding type this provider owns, e.g. 'tenant'. */
    public function type(): string;

    /** Whether this provider is enforcing its bindings right now (not merely registered). */
    public function isEnforcing(ApplicationContext $context): bool;

    /**
     * Confine the current request to `$binding` for `$user` (the key's resolved principal).
     * Called by authentication for every bound key, before any route middleware runs.
     * All-or-nothing: it writes request state only after every check has passed.
     *
     * @throws BindingRefusedException  invalid/inactive binding, or the user may not act in it
     * @throws BindingConflictException the request also selects a different binding
     */
    public function enforce(
        ApplicationContext $context,
        Request $request,
        Binding $binding,
        UserIdentity $user,
    ): void;

    /** Undo whatever enforce() wrote for this request. Idempotent; safe when nothing was set. */
    public function release(ApplicationContext $context): void;

    /** The binding of this provider's type the current execution runs inside, or null. */
    public function current(ApplicationContext $context): ?Binding;
}
```

- **Registration.** Providers register through a tagged container service
  (`bindings.providers`). Core ships a `BindingRegistry`. Two providers claiming the same
  `type()` fail at boot with a `LogicException`; ownership of a binding type is never decided
  by registration order.
- **Lookup.**
  - `registry->current(context, type)` asks one provider.
  - `registry->current(context)` (no type) returns the single active binding across all
    providers. It returns null when none is active, and throws `AmbiguousBindingException`
    when more than one provider returns a binding. Callers that legitimately run under two
    bindings at once must ask by type.
- **Readiness.** `registry->enforcing(context, type)` is true only when a provider owns the type
  **and** its `isEnforcing()` is true. A registered provider whose enforcement is switched off
  enforces nothing.
- With no provider registered, `current()` is always null and nothing is enforced: a
  single-business install.

### 4.3 API keys

- **Create and rotate:**
  - `ApiKeyService::create()` accepts an optional `binding`.
  - `rotate()` copies the binding to the successor; a rotation never moves a key to another
    binding. No API changes a key's binding.
  - `api-key:create` gains `--binding=type:id`.
  - Creating a key for a binding type that is not being enforced right now is refused.
- **Authenticate.** For a bound key, `ApiKeyAuthenticationProvider::authenticate()`, right after
  `verify()` and the user lookup (which yields the key's `UserIdentity`):
  1. refuses the key unless `registry->enforcing(context, binding.type)`;
  2. calls the owning provider's `enforce(context, request, binding, $identity)`, passing the
     resolved identity explicitly, because no user attribute is on the request yet;
  3. only then sets the usual attributes, plus `api_key_binding` (`['type' => …, 'id' => …]`).

  If anything fails after step 2 has succeeded, authentication calls the provider's `release()`
  before returning.

  This is the **mandatory hook**: it runs in authentication, not in route middleware. So a route
  with no tenant middleware, a `soft` or `optional` tenant route, a central route, and a profile
  that waives membership are all still confined. A bound key is never used as an unbound one.
- **Failure responses are distinct:**

  | Cause | Exception | Response |
  |---|---|---|
  | Binding type not enforced; binding invalid or inactive; user not allowed in it (for example, not a member) | `BindingRefusedException` | the generic API-key authentication failure (401 "Invalid API key"), the same as an unknown key, so a client can't probe which check failed |
  | The request also selects a different binding (a conflicting selector) | `BindingConflictException` extends `Http\Exceptions\Client\ForbiddenException` | **403**, the existing "Conflicting tenant selectors" message |

  The authentication path rethrows a conflict, and both layers have to be told to.
  `ApiKeyAuthenticationProvider` catches every `\Throwable` today and returns null, and
  `AuthMiddleware` maps any other `\Exception` to a 401. Both rethrow `BindingConflictException`,
  as `AuthMiddleware` already does for `PermissionUnauthorizedException`, so the exception
  handler renders the 403. A refusal stays inside the existing null/401 path.

### 4.4 Webhooks

- **Subscribe.** `Webhook::subscribe()` and the subscription service accept an optional
  `binding`, and refuse a binding type that is not being enforced.
- **Bindings are immutable.** A subscription's binding is set when it is created and never
  changes. A change of owner means a new subscription, and deactivating or deleting the old one.
  Why: `DeliverWebhookJob` reads the subscription's *current* URL and secret when it sends. A
  re-bound subscription would deliver the old owner's queued and retried payloads to the new
  owner's endpoint, signed with the new owner's secret. Immutability removes that case, so
  deliveries need no binding column and the job is unchanged.
- **URL and secret changes** stay allowed within the same binding (same owner).
- **Dispatch:**
  - `dispatch()` resolves the binding the event was raised in: `$options['binding']` if the
    caller passed one, else `registry->current(context)`. An ambiguous context throws rather than
    guessing.
  - It selects active subscriptions where `binding = that binding`, plus the unbound ones
    (§8 D3).
  - An event raised with no binding goes to unbound subscriptions only.
- **Management API (platform admin):**
  - responses gain `binding` (`{type, id}` or `null`);
  - the list accepts `?binding_type=&binding_id=`;
  - create accepts `binding`;
  - update **refuses** `binding` with a 422.
  - There is still no business-facing endpoint (§7).

## 5. Tenancy (binding type `tenant`)

- **Provider.** `TenancyBindingProvider`, `type()` is `'tenant'`.
  - It is registered by the always-on control-plane provider, so it stays registered when
    enforcement is off.
  - `isEnforcing()` is true only once the enforcement-gated `TenancyServiceProvider` has booted
    its enforcement (table scoping, query guard, insert stamping) without error; a host's own
    enforcement switch (for example an app-level flag) decides whether that provider loads at
    all. With enforcement off, every
    tenant-bound key is refused (§4.3), and no tenant-bound subscription or key can be created.
  - `current()` returns `Binding('tenant', <current tenant uuid>)` when a tenant context is set.
    That holds in requests, and in jobs through `PropagatesTenant`.
- **`enforce()` pins the tenant at authentication time.** The checks below run in order, and
  request state is written only after all of them pass:
  - the bound tenant must exist and be active; otherwise a refusal;
  - the given `UserIdentity` must be an active member of it, otherwise a refusal. A
    bypass-holding user may skip *this check only* (§8 D2);
  - every selector the request already carries (header, JWT claim, domain or subdomain, and the
    path segment when the route is matched) must name the same tenant or none; otherwise a
    conflict (403). The pipeline re-checks against the pin later, on routes that run it;
  - only then does it set the tenant context **and** a pinned marker
    (`tenancy.pinned_by = api_key`).
- **The pin overrides every looser path.** With the marker set:
  - **No bypass mode, ever.** The pipeline never sets `tenancy.bypass` (`forAnyTenant`) for a
    pinned request, even for a bypass-holding user. `TenantScope` drops the tenant predicate
    whenever bypass is set, so allowing it would let a privileged user's bound key read every
    tenant. Explicit `withoutTenantScope()` / `forAnyTenant()` calls in a pinned request throw
    `TenantContextRequiredException`.
  - **Selectors can only agree.** If any selector (header, domain, path, JWT claim) names another
    tenant, the request gets the "Conflicting tenant selectors" 403 (§8 D4). This happens on
    every route kind: a `soft` route returns the 403 instead of clearing the context and
    continuing, and an `optional` or central route keeps the pinned tenant instead of running
    tenant-less.
  - **Waived membership doesn't widen it.** A profile with `requireMembership: false` still runs
    pinned to the key's tenant.
  - **Clearing doesn't escape it.** `TenantMiddleware`'s own clear (its `finally`, and the
    soft-path clear) leaves a pinned request's tenant and marker in place. Only the
    request-boundary cleanup below removes them.
- **Request-boundary cleanup.** Authentication now sets tenant state on routes that have no
  tenant middleware, so cleanup can't depend on that middleware. It runs at the outer request
  boundary:
  - **End:** the pin lives in `ApplicationContext` request state, which
    `RequestLifecycle::endRequest()` resets (`Application::terminate()`). Tenancy also registers
    `onEndRequest(release)`.
  - **Start:** tenancy registers `onBeginRequest(release)`. A long-running worker whose previous
    request never reached `terminate()` (a fatal error, or a host that skips it) can't carry a
    pinned tenant into the next request.
  - **Exceptions:** `Application::handle()` turns every exception into a response through the
    exception handler, and the request then ends normally. So a 403 conflict, a 500 in a
    controller, or any other exception still reaches the end-of-request cleanup.
  - **Failed authentication:** `enforce()` writes nothing until every check passes. If a later
    authentication step fails, `release()` runs before the failure returns. A refused or
    conflicting key leaves no tenant state behind.
- **Removal kills keys:** revoking the user's membership refuses that user's keys bound to the
  business on the next request, without touching `api_keys`.
- **Helpers:**
  - `TenantAdministration` gains `issueApiKey(tenantUuid, userUuid, name, scopes, …)`.
  - It also gains `subscribeWebhook(tenantUuid, url, events)`.
  - Both validate membership and bind. These are the calls an app's business-facing UI makes.
- **Upgrade note.** Existing unbound subscriptions keep receiving every tenant's events (§8 D3).
  A platform onboarding tenants should review them deliberately, and move any that belong to
  one tenant onto a new bound subscription.

## 6. Security properties (what tests must prove)

**Confinement**

1. A key bound to A, used with a selector for B, gets a 403, and no B data is read.
2. A key bound to A works with no selector and runs as A.
3. **Privileged user:** a bypass-holding user's key bound to A reads only A's rows. Its
   `forAnyTenant()` / `withoutTenantScope()` calls throw, and the pipeline never sets bypass.
4. **Every route kind:** a key bound to A is confined to A on each of these, and never runs
   tenant-less or as another tenant:
   - a route with no tenant middleware;
   - a `soft` tenant route, including with a conflicting selector, which must 403 rather than
     clear and continue;
   - an `optional` tenant route;
   - a central route;
   - a route whose profile waives membership.
5. Once the user's membership in A is revoked, the key is refused, with the same response as an
   invalid key (401).
5a. **Distinct failures:** an invalid or inactive binding, and a non-member, both give the
    generic 401. A conflicting selector gives 403 "Conflicting tenant selectors" on every route
    kind, and is not swallowed into a 401 by the provider or by `AuthMiddleware`.
5b. **Identity:** `enforce()` receives the key's resolved `UserIdentity`, and the membership
    check uses that user's uuid even on a route with no tenant middleware.
5c. **Cleanup:** after a bound request, the next request on the same worker starts with no
    tenant state. That holds when the bound request succeeded, threw (403 or 500), was refused
    at authentication, or never reached `terminate()`.

**Enforcement readiness**

6. If tenancy is uninstalled, **or installed with enforcement off**, every tenant-bound key is
   refused, and no tenant-bound key or subscription can be created. Unbound keys still work.
7. Two providers claiming one binding type fail at boot. An ambiguous `current()` (two active
   bindings) throws, and dispatch never guesses.

**Webhooks**

8. An event raised in A reaches A's subscriptions and unbound subscriptions only. It never
   reaches B's.
9. An event raised in a queued job for A, with the tenant propagated, behaves like (8).
10. **No re-binding:** updating a subscription's binding is refused. With deliveries for A
    pending or retrying, replacing A's subscription with a new one for B never sends an A payload
    to B's URL or signs it with B's secret.

**Compatibility**

11. Rotating a bound key keeps the binding. No API moves a key to another binding.
12. No existing key or subscription changes behaviour: everything stays null.

## 7. Out of scope

- **Business-facing HTTP endpoints for keys and webhooks.** Apps build their own UI on the §5
  helpers, with their own authorization (for example a business owner role).
- **Business-owned service principals** with no user behind the key: §8 D2's alternative.
- **Per-binding webhook signing secrets or delivery quotas.** Each subscription already has its
  own secret.
- **Moving Commerce's seller keys onto bindings.** They have a stricter lineage, exact scope and
  one-seller model. They could adopt `binding_type = seller` later, but that is not part of this
  design.

## 8. Decisions

- **D1. Where the binding lives.**
  - *Recommended:* generic `binding_type` / `binding_id` columns on the two core tables, with
    the `BindingProvider` contract. One check runs in one place for every app, and core stays
    tenant-agnostic.
  - *Alternative:* binding tables owned by tenancy over the core tables (the Commerce seller
    pattern). Core is untouched, but every dispatch and every authentication needs the extension
    to intercept, and webhook filtering can't be done without a dispatcher hook anyway.
- **D2. Who a bound key acts as.**
  - *Recommended:* still its user, now confined to one business, with membership re-checked on
    every request. There is no new kind of principal, RBAC works unchanged, and removing the
    person stops their keys. A bypass-holding user may skip the membership check, but never the
    tenant restriction (§5, revised after review).
  - *Alternative:* a business-owned service key with no user. It survives staff changes, but
    needs a non-user principal across auth, RBAC and audit, which is a much larger change.
- **D3. Unbound subscriptions.**
  - *Recommended:* they keep receiving every event, from every business. That is today's
    behaviour, and platform operators rely on it.
  - *Alternative:* unbound subscriptions receive only events raised outside any business. That
    is stricter, but it silently changes what existing platform subscriptions receive.
- **D4. A bound key with a conflicting selector.**
  - *Recommended:* a 403. A mismatch means a misconfigured client or an attack, and failing
    loudly is safer.
  - *Alternative:* the binding silently wins and the selector is ignored. That is friendlier to
    a sloppy client, but it hides mistakes.

## 9. Revision after review (2026-12-03)

An external review accepted the architecture and D1–D4, and found four gaps. Each was checked
against the code and fixed above:

1. **A bypass principal escaped the pin.** The pipeline sets `forAnyTenant` for bypass users,
   and `TenantScope::apply()` drops the tenant predicate whenever bypass is set. Fixed: a pinned
   request never gets bypass mode, and bypass may only skip the membership check (§5).
2. **Registration was mistaken for enforcement, and route middleware was not mandatory.** A
   `soft` `TenantMiddleware` clears the context and continues on access denied, and routes
   without tenant middleware never run the pipeline. Fixed: `isEnforcing()` readiness, plus
   `enforce()` called from authentication itself (§4.2, §4.3), and the pin overrides soft,
   optional, central and membership-waived paths (§5).
3. **Re-binding a subscription would leak pending deliveries.** `DeliverWebhookJob` reads the
   subscription's current URL and secret. Fixed: bindings are immutable, and an ownership change
   is a new subscription (§4.4).
4. **"First non-null provider" made integration order significant.** Fixed: one provider per
   type (boot failure otherwise), lookup by type, and an ambiguous untyped `current()` throws
   (§4.2).

The acceptance tests the review asked for are §6 items 3, 4, 6, 7 and 10.

### Second review (2026-12-03)

The second review accepted the four fixes above and found three more problems in the new
authentication contract, all now fixed:

1. **`enforce()` had no user.** It ran before authentication set any user attribute, so the
   membership check had no reliable uuid. Fixed: `enforce()` takes the resolved `UserIdentity`
   explicitly (§4.2, §4.3).
2. **The failure responses contradicted each other.** §4.3 made every refusal a generic
   "Invalid API key", while §5 required a 403 for selector conflicts. Fixed: there are two
   distinct exceptions. A refusal is the generic 401; a conflict is a `ForbiddenException`
   subtype that the provider and `AuthMiddleware` rethrow, because both catch broadly today
   (§4.3).
3. **Cleanup depended on tenant middleware.** Authentication now sets tenant state on routes
   without that middleware. Fixed: `enforce()` is all-or-nothing with `release()`, and tenancy
   clears state at request start and end through `RequestLifecycle`. The context's request state
   is reset at `endRequest()` anyway, and exceptions become responses inside `handle()` (§5).
