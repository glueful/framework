<?php

declare(strict_types=1);

namespace Glueful\Api\Webhooks\Http\Controllers;

use Glueful\Api\Webhooks\Contracts\WebhookDispatcherInterface;
use Glueful\Api\Webhooks\DTOs\Responses\WebhookDeliveryDetailData;
use Glueful\Api\Webhooks\DTOs\Responses\WebhookDeliveryListData;
use Glueful\Api\Webhooks\DTOs\Responses\WebhookStatsData;
use Glueful\Api\Webhooks\DTOs\Responses\WebhookSubscriptionCreatedData;
use Glueful\Api\Webhooks\DTOs\Responses\WebhookSubscriptionData;
use Glueful\Api\Webhooks\DTOs\Responses\WebhookSubscriptionListData;
use Glueful\Api\Webhooks\DTOs\WebhookSubscriptionInputData;
use Glueful\Api\Webhooks\DTOs\WebhookSubscriptionUpdateData;
use Glueful\Api\Webhooks\Webhook;
use Glueful\Api\Webhooks\WebhookDelivery;
use Glueful\Api\Webhooks\WebhookSubscription;
use Glueful\Bindings\Binding;
use Glueful\Bindings\Exceptions\BindingRefusedException;
use Glueful\Controllers\BaseController;
use Glueful\Http\Response;
use Glueful\Routing\Attributes\ApiOperation;
use Glueful\Routing\Attributes\ApiRequestBody;
use Glueful\Routing\Attributes\ApiResponse;
use Glueful\Routing\Attributes\QueryParam;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Request;

/**
 * REST API Controller for webhook management
 *
 * Routed by core's routes/webhooks.php under the API prefix (e.g. /api/v1), every route behind
 * `auth`. Reads require `system.config.view`; anything that changes state (or reveals/rotates a
 * secret, or sends a test request) requires `system.config.edit`.
 *
 * - GET    /webhooks/subscriptions                    List subscriptions          (view)
 * - POST   /webhooks/subscriptions                    Create subscription         (edit)
 * - GET    /webhooks/subscriptions/{id}               Get subscription            (view)
 * - PATCH  /webhooks/subscriptions/{id}               Update subscription         (edit)
 * - DELETE /webhooks/subscriptions/{id}               Delete subscription         (edit)
 * - POST   /webhooks/subscriptions/{id}/rotate-secret Rotate signing secret       (edit)
 * - POST   /webhooks/subscriptions/{id}/test          Send test webhook           (edit)
 * - GET    /webhooks/subscriptions/{id}/stats         Delivery statistics         (view)
 * - GET    /webhooks/deliveries                       List deliveries             (view)
 * - GET    /webhooks/deliveries/{id}                  Get delivery                (view)
 * - POST   /webhooks/deliveries/{id}/retry            Retry delivery              (edit)
 */
class WebhookController extends BaseController
{
    public function __construct(
        \Glueful\Bootstrap\ApplicationContext $context,
        private ?WebhookDispatcherInterface $dispatcher = null
    ) {
        parent::__construct($context);

        if ($this->dispatcher === null && function_exists('app')) {
            if (app($this->getContext())->has(WebhookDispatcherInterface::class)) {
                $this->dispatcher = app($this->getContext(), WebhookDispatcherInterface::class);
            }
        }
    }

    /**
     * List all webhook subscriptions
     *
     * GET /api/webhooks/subscriptions
     *
     * @param Request $request
     * @return \Symfony\Component\HttpFoundation\Response
     */
    #[ApiOperation(
        summary: 'List webhook subscriptions',
        description: 'Paginated list of webhook subscriptions. Optional `active=true` to return only '
            . 'active ones, `binding_type` / `binding_id` to return only subscriptions with that '
            . 'binding, plus `page` and `per_page` (max 100).',
        tags: ['Webhooks'],
    )]
    #[QueryParam('active', type: 'boolean', description: 'When true, return only active subscriptions.')]
    #[QueryParam('binding_type', type: 'string', description: 'Only subscriptions bound to this binding type.')]
    #[QueryParam('binding_id', type: 'string', description: 'Only subscriptions bound to this binding id.')]
    #[QueryParam('page', type: 'integer', description: 'Page number (default 1).')]
    #[QueryParam('per_page', type: 'integer', description: 'Items per page (default 25, max 100).')]
    #[ApiResponse(200, schema: WebhookSubscriptionListData::class, description: 'Subscriptions page.')]
    public function listSubscriptions(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $this->requirePermission('system.config.view');

        $page = max(1, (int) $request->query->get('page', 1));
        $perPage = min((int) $request->query->get('per_page', 25), 100);
        $activeOnly = $request->query->get('active') === 'true';

        $query = WebhookSubscription::query($this->context);

        if ($activeOnly) {
            $query->where('is_active', true);
        }

        foreach (['binding_type', 'binding_id'] as $column) {
            $value = $request->query->get($column);
            if (is_string($value) && $value !== '') {
                $query->where($column, $value);
            }
        }

        // Get total count
        $total = $query->count();

        // Calculate pagination
        $totalPages = $total > 0 ? (int) ceil($total / $perPage) : 1;
        $offset = ($page - 1) * $perPage;

        // Get paginated results
        $results = $query->limit($perPage)->offset($offset)->get();

        $subscriptions = [];
        /** @var WebhookSubscription $subscription */
        foreach ($results as $subscription) {
            $subscriptions[] = $this->formatSubscription($subscription);
        }

        return Response::success([
            'subscriptions' => $subscriptions,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
        ], 'Subscriptions retrieved successfully');
    }

    /**
     * Create a new webhook subscription
     *
     * POST /api/webhooks/subscriptions
     *
     * @param Request $request
     * @return \Symfony\Component\HttpFoundation\Response
     */
    #[ApiOperation(
        summary: 'Create a webhook subscription',
        description: 'Subscribe an endpoint to events. Body: `url` (required, must be a valid URL — '
            . 'HTTPS when require_https is on), `events` (required, non-empty array; supports `*` and '
            . '`prefix.*` wildcards), optional `metadata`, optional `binding` (`{type, id}`; the '
            . 'subscription then receives only events raised in that binding, and the binding can '
            . 'never be changed). The signing `secret` is returned once.',
        tags: ['Webhooks'],
    )]
    #[ApiRequestBody(schema: WebhookSubscriptionInputData::class)]
    #[ApiResponse(
        201,
        schema: WebhookSubscriptionCreatedData::class,
        description: 'Created subscription + signing secret.',
    )]
    #[ApiResponse(400, description: 'Invalid URL, events or binding.')]
    #[ApiResponse(422, description: 'Binding refused: its type is not being enforced, or its id is not accepted.')]
    public function createSubscription(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $this->requirePermission('system.config.edit');

        $data = $this->getJsonBody($request);

        // Validate required fields
        if (!isset($data['url']) || filter_var($data['url'], FILTER_VALIDATE_URL) === false) {
            return Response::error('Invalid or missing URL', 400);
        }

        if (!isset($data['events']) || !is_array($data['events']) || count($data['events']) === 0) {
            return Response::error('Events must be a non-empty array', 400);
        }

        // Check HTTPS requirement
        if ($this->requiresHttps() && !str_starts_with($data['url'], 'https://')) {
            return Response::error('HTTPS is required for webhook URLs', 400);
        }

        $binding = null;
        if (isset($data['binding'])) {
            if (!is_array($data['binding'])) {
                return Response::error('Invalid binding: expected an object with type and id', 400);
            }
            try {
                $binding = Binding::fromArray($data['binding']);
            } catch (InvalidArgumentException $e) {
                return Response::error('Invalid binding: ' . $e->getMessage(), 400);
            }
        }

        try {
            $subscription = Webhook::subscribe(
                $data['events'],
                $data['url'],
                $data['metadata'] ?? [],
                $binding
            );
        } catch (BindingRefusedException $e) {
            return Response::error($e->getMessage(), 422);
        }

        return Response::success(
            $this->formatSubscription($subscription, true),
            'Subscription created successfully'
        )->setStatusCode(201);
    }

    /**
     * Get a single subscription
     *
     * GET /api/webhooks/subscriptions/{id}
     *
     * @param string $id Subscription UUID
     * @return \Symfony\Component\HttpFoundation\Response
     */
    #[ApiOperation(summary: 'Get a webhook subscription', tags: ['Webhooks'])]
    #[ApiResponse(200, schema: WebhookSubscriptionData::class, description: 'Subscription.')]
    #[ApiResponse(404, description: 'No such subscription.')]
    public function getSubscription(string $id): \Symfony\Component\HttpFoundation\Response
    {
        $this->requirePermission('system.config.view');

        $subscription = Webhook::findSubscription($id);

        if ($subscription === null) {
            return Response::error('Subscription not found', 404);
        }

        return Response::success(
            $this->formatSubscription($subscription),
            'Subscription retrieved successfully'
        );
    }

    /**
     * Update a subscription
     *
     * PATCH /api/webhooks/subscriptions/{id}
     *
     * @param Request $request
     * @param string $id Subscription UUID
     * @return \Symfony\Component\HttpFoundation\Response
     */
    #[ApiOperation(
        summary: 'Update a webhook subscription',
        description: 'Partial update. Body may include `url`, `events` (non-empty array), `is_active`, '
            . '`metadata`; only supplied fields change. `binding` is immutable: a body that includes '
            . 'it is refused (create a new subscription for a new owner).',
        tags: ['Webhooks'],
    )]
    #[ApiRequestBody(schema: WebhookSubscriptionUpdateData::class)]
    #[ApiResponse(200, schema: WebhookSubscriptionData::class, description: 'Updated subscription.')]
    #[ApiResponse(400, description: 'Invalid URL or events.')]
    #[ApiResponse(404, description: 'No such subscription.')]
    #[ApiResponse(422, description: 'The body tries to change the binding.')]
    public function updateSubscription(Request $request, string $id): \Symfony\Component\HttpFoundation\Response
    {
        $this->requirePermission('system.config.edit');

        $subscription = Webhook::findSubscription($id);

        if ($subscription === null) {
            return Response::error('Subscription not found', 404);
        }

        $data = $this->getJsonBody($request);

        // A binding is set at creation and never changes: re-binding would deliver queued and
        // retried payloads to the new owner's URL, signed with the new owner's secret.
        if (array_key_exists('binding', $data)) {
            return Response::error(
                'A subscription\'s binding cannot be changed; create a new subscription instead',
                422
            );
        }

        $updates = [];

        if (isset($data['url'])) {
            if (filter_var($data['url'], FILTER_VALIDATE_URL) === false) {
                return Response::error('Invalid URL', 400);
            }
            if ($this->requiresHttps() && !str_starts_with($data['url'], 'https://')) {
                return Response::error('HTTPS is required for webhook URLs', 400);
            }
            $updates['url'] = $data['url'];
        }

        if (isset($data['events'])) {
            if (!is_array($data['events']) || count($data['events']) === 0) {
                return Response::error('Events must be a non-empty array', 400);
            }
            $updates['events'] = $data['events'];
        }

        if (isset($data['is_active'])) {
            $updates['is_active'] = (bool) $data['is_active'];
        }

        if (isset($data['metadata'])) {
            $updates['metadata'] = $data['metadata'];
        }

        if (count($updates) > 0) {
            $subscription->update($updates);
        }

        return Response::success(
            $this->formatSubscription($subscription),
            'Subscription updated successfully'
        );
    }

    /**
     * Delete a subscription
     *
     * DELETE /api/webhooks/subscriptions/{id}
     *
     * @param string $id Subscription UUID
     * @return \Symfony\Component\HttpFoundation\Response
     */
    #[ApiOperation(summary: 'Delete a webhook subscription', tags: ['Webhooks'])]
    #[ApiResponse(200, description: 'Deleted.')]
    #[ApiResponse(404, description: 'No such subscription.')]
    public function deleteSubscription(string $id): \Symfony\Component\HttpFoundation\Response
    {
        $this->requirePermission('system.config.edit');

        $subscription = Webhook::findSubscription($id);

        if ($subscription === null) {
            return Response::error('Subscription not found', 404);
        }

        $subscription->delete();

        return Response::success(null, 'Subscription deleted successfully');
    }

    /**
     * Rotate a subscription's secret
     *
     * POST /api/webhooks/subscriptions/{id}/rotate-secret
     *
     * @param string $id Subscription UUID
     * @return \Symfony\Component\HttpFoundation\Response
     */
    #[ApiOperation(
        summary: 'Rotate a subscription secret',
        description: 'Generates a new signing secret and returns it once. Existing signatures using '
            . 'the old secret stop verifying.',
        tags: ['Webhooks'],
    )]
    #[ApiResponse(200, description: 'New signing secret.')]
    #[ApiResponse(404, description: 'No such subscription.')]
    public function rotateSecret(string $id): \Symfony\Component\HttpFoundation\Response
    {
        $this->requirePermission('system.config.edit');

        $subscription = Webhook::findSubscription($id);

        if ($subscription === null) {
            return Response::error('Subscription not found', 404);
        }

        $newSecret = $subscription->rotateSecret();

        return Response::success([
            'uuid' => $subscription->uuid,
            'secret' => $newSecret,
        ], 'Secret rotated successfully');
    }

    /**
     * Send a test webhook to a subscription
     *
     * POST /api/webhooks/subscriptions/{id}/test
     *
     * @param string $id Subscription UUID
     * @return \Symfony\Component\HttpFoundation\Response
     */
    #[ApiOperation(
        summary: 'Send a test webhook',
        description: 'Delivers a signed `webhook.test` event to the subscription URL synchronously and '
            . 'returns the endpoint response.',
        tags: ['Webhooks'],
    )]
    #[ApiResponse(200, description: 'Endpoint accepted the test.')]
    #[ApiResponse(404, description: 'No such subscription.')]
    #[ApiResponse(502, description: 'Endpoint rejected or failed the test.')]
    public function testSubscription(string $id): \Symfony\Component\HttpFoundation\Response
    {
        $this->requirePermission('system.config.edit');

        $subscription = Webhook::findSubscription($id);

        if ($subscription === null) {
            return Response::error('Subscription not found', 404);
        }

        $result = Webhook::test($subscription->url, 'webhook.test', $subscription->secret);

        if ($result['success']) {
            return Response::success([
                'status_code' => $result['status_code'] ?? null,
                'response' => $result['response'] ?? null,
            ], 'Test webhook delivered successfully');
        }

        return Response::error(
            'Test webhook failed: ' . ($result['error'] ?? 'Unknown error'),
            502,
            [
                'status_code' => $result['status_code'] ?? null,
                'response' => $result['response'] ?? null,
            ]
        );
    }

    /**
     * Get subscription statistics
     *
     * GET /api/webhooks/subscriptions/{id}/stats
     *
     * @param Request $request
     * @param string $id Subscription UUID
     * @return \Symfony\Component\HttpFoundation\Response
     */
    #[ApiOperation(
        summary: 'Get subscription delivery stats',
        description: 'Delivery counts and success rate over a window. Optional `days` query (default 30).',
        tags: ['Webhooks'],
    )]
    #[QueryParam('days', type: 'integer', description: 'Window in days (default 30).')]
    #[ApiResponse(200, schema: WebhookStatsData::class, description: 'Delivery statistics.')]
    #[ApiResponse(404, description: 'No such subscription.')]
    public function getSubscriptionStats(Request $request, string $id): \Symfony\Component\HttpFoundation\Response
    {
        $this->requirePermission('system.config.view');

        $subscription = Webhook::findSubscription($id);

        if ($subscription === null) {
            return Response::error('Subscription not found', 404);
        }

        $days = (int) $request->query->get('days', 30);
        $stats = $subscription->stats($days);
        $successRate = $subscription->successRate($days);

        return Response::success([
            'uuid' => $subscription->uuid,
            'period_days' => $days,
            'total_deliveries' => $stats['total'],
            'delivered' => $stats['delivered'],
            'failed' => $stats['failed'],
            'pending' => $stats['pending'],
            'success_rate' => $successRate,
        ], 'Statistics retrieved successfully');
    }

    /**
     * List webhook deliveries
     *
     * GET /api/webhooks/deliveries
     *
     * @param Request $request
     * @return \Symfony\Component\HttpFoundation\Response
     */
    #[ApiOperation(
        summary: 'List webhook deliveries',
        description: 'Paginated delivery log. Optional `status` (pending|delivered|failed|retrying), '
            . '`subscription` (UUID) filters, plus `page` and `per_page` (max 100).',
        tags: ['Webhooks'],
    )]
    #[QueryParam('status', type: 'string', description: 'Filter by status (pending|delivered|failed|retrying).')]
    #[QueryParam('subscription', type: 'string', description: 'Filter by subscription UUID.')]
    #[QueryParam('page', type: 'integer', description: 'Page number (default 1).')]
    #[QueryParam('per_page', type: 'integer', description: 'Items per page (default 25, max 100).')]
    #[ApiResponse(200, schema: WebhookDeliveryListData::class, description: 'Deliveries page.')]
    public function listDeliveries(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $this->requirePermission('system.config.view');

        $page = max(1, (int) $request->query->get('page', 1));
        $perPage = min((int) $request->query->get('per_page', 25), 100);
        $status = $request->query->get('status');
        $subscriptionId = $request->query->get('subscription');

        $query = WebhookDelivery::query($this->context);

        if ($status !== null && $status !== '') {
            $query->where('status', $status);
        }

        if ($subscriptionId !== null && $subscriptionId !== '') {
            $subscription = Webhook::findSubscription($subscriptionId);
            if ($subscription !== null) {
                $query->where('subscription_id', $subscription->id);
            }
        }

        $query->orderBy('created_at', 'desc');

        // Get total count
        $total = $query->count();

        // Calculate pagination
        $totalPages = $total > 0 ? (int) ceil($total / $perPage) : 1;
        $offset = ($page - 1) * $perPage;

        // Get paginated results
        $results = $query->limit($perPage)->offset($offset)->get();

        $deliveries = [];
        /** @var WebhookDelivery $delivery */
        foreach ($results as $delivery) {
            $deliveries[] = $this->formatDelivery($delivery);
        }

        return Response::success([
            'deliveries' => $deliveries,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
        ], 'Deliveries retrieved successfully');
    }

    /**
     * Get a single delivery
     *
     * GET /api/webhooks/deliveries/{id}
     *
     * @param string $id Delivery UUID
     * @return \Symfony\Component\HttpFoundation\Response
     */
    #[ApiOperation(
        summary: 'Get a webhook delivery',
        description: 'A single delivery including its request payload and the endpoint response body.',
        tags: ['Webhooks'],
    )]
    #[ApiResponse(200, schema: WebhookDeliveryDetailData::class, description: 'Delivery with payload + response.')]
    #[ApiResponse(404, description: 'No such delivery.')]
    public function getDelivery(string $id): \Symfony\Component\HttpFoundation\Response
    {
        $this->requirePermission('system.config.view');

        $delivery = Webhook::findDelivery($id);

        if ($delivery === null) {
            return Response::error('Delivery not found', 404);
        }

        return Response::success(
            $this->formatDelivery($delivery, true),
            'Delivery retrieved successfully'
        );
    }

    /**
     * Retry a failed delivery
     *
     * POST /api/webhooks/deliveries/{id}/retry
     *
     * @param string $id Delivery UUID
     * @return \Symfony\Component\HttpFoundation\Response
     */
    #[ApiOperation(
        summary: 'Retry a webhook delivery',
        description: 'Re-queues a failed or retrying delivery for another attempt.',
        tags: ['Webhooks'],
    )]
    #[ApiResponse(200, description: 'Delivery re-queued.')]
    #[ApiResponse(400, description: 'Delivery is not in a retryable state.')]
    #[ApiResponse(404, description: 'No such delivery.')]
    public function retryDelivery(string $id): \Symfony\Component\HttpFoundation\Response
    {
        $this->requirePermission('system.config.edit');

        $delivery = Webhook::findDelivery($id);

        if ($delivery === null) {
            return Response::error('Delivery not found', 404);
        }

        if (!$delivery->isFailed() && !$delivery->isRetrying()) {
            return Response::error('Only failed or retrying deliveries can be retried', 400);
        }

        $success = Webhook::retry($id);

        if ($success) {
            return Response::success([
                'uuid' => $delivery->uuid,
                'status' => 'pending',
            ], 'Delivery queued for retry');
        }

        return Response::error('Failed to queue retry', 500);
    }

    /**
     * Format a subscription for API response
     *
     * @param WebhookSubscription $subscription
     * @param bool $includeSecret Whether to include the secret (only on create)
     * @return array<string, mixed>
     */
    private function formatSubscription(WebhookSubscription $subscription, bool $includeSecret = false): array
    {
        $data = [
            'uuid' => $subscription->uuid,
            'url' => $subscription->url,
            'events' => $subscription->events,
            'is_active' => $subscription->is_active,
            'metadata' => $subscription->metadata,
            'binding' => $subscription->getBinding()?->toArray(),
            'created_at' => $subscription->created_at,
            'updated_at' => $subscription->updated_at,
        ];

        if ($includeSecret) {
            $data['secret'] = $subscription->secret;
        }

        return $data;
    }

    /**
     * Format a delivery for API response
     *
     * @param WebhookDelivery $delivery
     * @param bool $includePayload Whether to include the full payload
     * @return array<string, mixed>
     */
    private function formatDelivery(WebhookDelivery $delivery, bool $includePayload = false): array
    {
        $data = [
            'uuid' => $delivery->uuid,
            'event' => $delivery->event,
            'status' => $delivery->status,
            'attempts' => $delivery->attempts,
            'response_code' => $delivery->response_code,
            'delivered_at' => $delivery->delivered_at,
            'next_retry_at' => $delivery->next_retry_at,
            'created_at' => $delivery->created_at,
        ];

        if ($includePayload) {
            $data['payload'] = $delivery->payload;
            $data['response_body'] = $delivery->response_body;
        }

        return $data;
    }

    /**
     * Get JSON body from request
     *
     * @param Request $request
     * @return array<string, mixed>
     */
    private function getJsonBody(Request $request): array
    {
        $content = $request->getContent();
        if ($content === '' || $content === false) {
            return [];
        }

        $data = json_decode($content, true);
        return is_array($data) ? $data : [];
    }

    /**
     * Check if HTTPS is required for webhook URLs
     *
     * @return bool
     */
    private function requiresHttps(): bool
    {
        if (function_exists('config')) {
            return (bool) config($this->getContext(), 'api.webhooks.require_https', true);
        }

        return true;
    }
}
