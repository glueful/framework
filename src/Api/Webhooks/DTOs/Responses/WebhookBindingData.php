<?php

declare(strict_types=1);

namespace Glueful\Api\Webhooks\DTOs\Responses;

/**
 * Documentation-only shape of a subscription's binding: the opaque owner whose events it receives
 * (for example `{"type": "tenant", "id": "<tenant uuid>"}`). Set at creation, never changed.
 * Doc-only — reflected for #[ApiRequestBody] / #[ApiResponse], never constructed at runtime.
 */
final class WebhookBindingData
{
    /** Binding type (1-32 characters), owned by one binding provider, e.g. `tenant`. */
    public string $type = '';

    /** Binding id (1-64 characters), e.g. a tenant uuid. */
    public string $id = '';
}
