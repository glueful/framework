# Bound API Keys and Webhooks — Design

**Status:** approved by owner 2026-12-03 (§8: D1–D4 all as recommended). Design only; no build scheduled.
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
    /** The binding types this provider enforces, e.g. ['tenant']. */
    public function types(): array;

    /** The binding the current execution runs inside, or null (request, job or CLI). */
    public function current(ApplicationContext $context): ?Binding;
}
```

- Providers register through a tagged container service (`bindings.providers`).
- Core ships a `BindingRegistry` that:
  - answers `current()` as the first non-null provider result;
  - answers `enforces(type)`.
- With no provider registered, `current()` is always null and nothing is enforced: a
  single-business install.

### 4.3 API keys

- **Create and rotate:**
  - `ApiKeyService::create()` accepts an optional `binding`.
  - `rotate()` copies the binding to the successor; a rotation never moves a key to another
    binding.
  - `api-key:create` gains `--binding=type:id`.
  - Creating a key with a binding type no registered provider enforces is refused.
- **Authenticate:** when the key is bound, the provider also sets the request attribute
  `api_key_binding` (`['type' => …, 'id' => …]`).
- **Fail closed:** if no registered provider enforces the key's binding type, authentication
  fails with the same generic "Invalid API key". This covers tenancy being uninstalled or
  disabled after the key was issued. A bound key is never used as an unbound one.
- **Enforcement belongs to the provider:** core publishes the binding, and the provider makes
  the request run inside it (§5).

### 4.4 Webhooks

- **Subscribe:** `Webhook::subscribe()` and the subscription service accept an optional
  `binding`.
- **Dispatch:**
  - `dispatch()` resolves the binding the event was raised in: `$options['binding']` if the
    caller passed one, else `BindingRegistry::current()`.
  - It selects active subscriptions where `binding = that binding`, plus the unbound ones
    (§8 D3).
  - An event raised with no binding goes to unbound subscriptions only.
- **Deliveries** need no column; they inherit the binding through `subscription_id`.
  `DeliverWebhookJob` is unchanged.
- **Management API (platform admin):**
  - responses gain `binding` (`{type, id}` or `null`);
  - the list accepts `?binding_type=&binding_id=`;
  - create and update accept `binding`.
  - There is still no business-facing endpoint (§7).

## 5. Tenancy (binding type `tenant`)

- **Provider:** `TenancyBindingProvider` implements `BindingProvider`.
  - `types()` is `['tenant']`.
  - `current()` returns `Binding('tenant', <current tenant uuid>)` when a tenant context is set.
    That holds in requests, and in jobs through `PropagatesTenant`.
  - It is registered by the always-on control-plane provider, so an issued key fails closed
    rather than silently working unbound when enforcement is off.
- **A bound key pins the tenant.** The pipeline reads `api_key_binding` before any selector:
  - The key's tenant is the request's tenant, on every route, including routes where tenancy
    would otherwise leave the context empty. A bound key never runs tenant-less.
  - It still requires the tenant to be active, and the key's user to be an active member,
    unless the user is a bypass principal (§8 D2).
  - If any selector names a different tenant (header, domain, path, JWT claim), the request is
    refused with the existing "Conflicting tenant selectors" 403 (§8 D4).
- **Removal kills keys:** revoking the user's membership disables that user's keys bound to the
  business on the next request, without touching `api_keys`.
- **Helpers:**
  - `TenantAdministration` gains `issueApiKey(tenantUuid, userUuid, name, scopes, …)`.
  - It also gains `subscribeWebhook(tenantUuid, url, events)`.
  - Both validate membership and bind. These are the calls an app's business-facing UI makes.

## 6. Security properties (what tests must prove)

1. A key bound to A, used with a selector for B, gets a 403, and no B data is read.
2. A key bound to A works with no selector and runs as A, including on a central route.
3. Once the user's membership in A is revoked, the key is refused with the same response as a
   non-member.
4. If tenancy is removed or disabled, every bound key is refused, and unbound keys still work.
5. An event raised in A reaches A's subscriptions and unbound subscriptions only. It never
   reaches B's.
6. An event raised in a queued job for A, with the tenant propagated, behaves like (5).
7. Rotating a bound key keeps the binding. No API moves a key to another binding.
8. No existing key or subscription changes behaviour: everything stays null.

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
    person stops their keys.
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
