<?php

declare(strict_types=1);

namespace Glueful\Api\Webhooks;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Api\Webhooks\Contracts\WebhookDispatcherInterface;
use Glueful\Bindings\Binding;
use Glueful\Bindings\BindingRegistry;
use Glueful\Bindings\Exceptions\BindingRefusedException;

/**
 * Webhook Facade
 *
 * Provides a static interface for working with webhooks. This facade
 * offers convenient methods for dispatching webhooks, creating
 * subscriptions, and managing deliveries.
 *
 * @example
 * ```php
 * // Dispatch a webhook event
 * Webhook::dispatch('user.created', ['id' => 123, 'name' => 'John']);
 *
 * // Create a new subscription
 * $subscription = Webhook::subscribe(['user.*', 'order.created'], 'https://example.com/webhooks');
 *
 * // Get subscription by UUID
 * $subscription = Webhook::findSubscription('wh_sub_abc123');
 *
 * // Test a webhook endpoint
 * Webhook::test('https://example.com/webhooks', 'webhook.test');
 * ```
 */
class Webhook
{
    private static ?WebhookDispatcherInterface $dispatcher = null;
    private static ?ApplicationContext $context = null;

    /**
     * Set the dispatcher instance
     *
     * @param WebhookDispatcherInterface $dispatcher The dispatcher to use
     */
    public static function setDispatcher(WebhookDispatcherInterface $dispatcher): void
    {
        self::$dispatcher = $dispatcher;
    }

    public static function setContext(ApplicationContext $context): void
    {
        self::$context = $context;
    }

    /**
     * Get the dispatcher instance
     *
     * @return WebhookDispatcherInterface
     * @throws \RuntimeException If dispatcher is not configured
     */
    public static function getDispatcher(): WebhookDispatcherInterface
    {
        if (self::$dispatcher === null) {
            // Try to get from container
            if (self::$context !== null) {
                $container = container(self::$context);
                if ($container->has(WebhookDispatcherInterface::class)) {
                    self::$dispatcher = $container->get(WebhookDispatcherInterface::class);
                } elseif ($container->has(WebhookDispatcher::class)) {
                    self::$dispatcher = $container->get(WebhookDispatcher::class);
                }
            }
            if (self::$dispatcher === null) {
                // Create a default dispatcher
                self::$dispatcher = new WebhookDispatcher(context: self::requireContext());
            }
        }

        return self::$dispatcher;
    }

    /**
     * Dispatch a webhook event to all matching subscribers
     *
     * @param string $event Event name (e.g., 'user.created')
     * @param array<string, mixed> $data Event data
     * @param array<string, mixed> $options Additional options
     * @return array<WebhookDelivery> Created delivery records
     */
    public static function dispatch(string $event, array $data, array $options = []): array
    {
        return self::getDispatcher()->dispatch($event, $data, $options);
    }

    /**
     * Create a new webhook subscription
     *
     * A `$binding` makes the subscription receive only events raised inside that binding, for
     * its whole life (it can't be changed later). Refused unless a provider is enforcing that
     * binding type right now and accepts its id (see BindingRegistry::accepts()).
     *
     * @param array<string>|string $events Events to subscribe to (supports wildcards)
     * @param string $url The webhook endpoint URL
     * @param array<string, mixed> $metadata Optional metadata
     * @param Binding|null $binding Optional owner; null = unbound (receives every event)
     * @return WebhookSubscription The created subscription
     * @throws BindingRefusedException when the binding's type is not being enforced, or its
     *         provider does not accept the id
     */
    public static function subscribe(
        array|string $events,
        string $url,
        array $metadata = [],
        ?Binding $binding = null
    ): WebhookSubscription {
        $context = self::requireContext();
        $events = is_array($events) ? $events : [$events];

        $attributes = [
            'url' => $url,
            'events' => $events,
            'is_active' => true,
            'metadata' => $metadata,
        ];
        // Binding columns are written only for a bound subscription, so an unbound one inserts
        // exactly the columns it always did.
        if ($binding !== null) {
            $registry = BindingRegistry::fromContext($context);
            if (!$registry->enforcing($context, $binding->type)) {
                throw new BindingRefusedException(sprintf(
                    'Cannot create a webhook subscription bound to "%s": that binding type is not being enforced.',
                    $binding->type
                ));
            }
            if (!$registry->accepts($context, $binding)) {
                throw new BindingRefusedException(sprintf(
                    'Cannot create a webhook subscription bound to "%s": its provider does not accept that id.',
                    $binding->type
                ));
            }
            $attributes['binding_type'] = $binding->type;
            $attributes['binding_id'] = $binding->id;
        }

        return WebhookSubscription::create($context, $attributes);
    }

    /**
     * Find a subscription by UUID
     *
     * @param string $uuid The subscription UUID
     * @return WebhookSubscription|null The subscription or null
     */
    public static function findSubscription(string $uuid): ?WebhookSubscription
    {
        $result = WebhookSubscription::query(self::requireContext())
            ->where('uuid', $uuid)
            ->first();

        return $result instanceof WebhookSubscription ? $result : null;
    }

    /**
     * Find a subscription by ID
     *
     * @param int $id The subscription ID
     * @return WebhookSubscription|null The subscription or null
     */
    public static function findSubscriptionById(int $id): ?WebhookSubscription
    {
        $result = WebhookSubscription::query(self::requireContext())->find($id);
        return $result instanceof WebhookSubscription ? $result : null;
    }

    /**
     * Get all active subscriptions
     *
     * @return array<WebhookSubscription> Active subscriptions
     */
    public static function activeSubscriptions(): array
    {
        $results = WebhookSubscription::query(self::requireContext())
            ->where('is_active', true)
            ->get();

        $subscriptions = [];
        /** @var WebhookSubscription $subscription */
        foreach ($results as $subscription) {
            $subscriptions[] = $subscription;
        }

        return $subscriptions;
    }

    /**
     * Get subscriptions for a specific event
     *
     * @param string $event The event name
     * @return array<WebhookSubscription> Matching subscriptions
     */
    public static function subscriptionsForEvent(string $event): array
    {
        $all = WebhookSubscription::query(self::requireContext())
            ->where('is_active', true)
            ->get();

        $matching = [];

        /** @var WebhookSubscription $subscription */
        foreach ($all as $subscription) {
            if ($subscription->listensTo($event)) {
                $matching[] = $subscription;
            }
        }

        return $matching;
    }

    /**
     * Find a delivery by UUID
     *
     * @param string $uuid The delivery UUID
     * @return WebhookDelivery|null The delivery or null
     */
    public static function findDelivery(string $uuid): ?WebhookDelivery
    {
        $result = WebhookDelivery::query(self::requireContext())
            ->where('uuid', $uuid)
            ->first();

        return $result instanceof WebhookDelivery ? $result : null;
    }

    /**
     * Get pending deliveries that are ready for retry
     *
     * @param int $limit Maximum number of deliveries to return
     * @return array<WebhookDelivery> Pending deliveries
     */
    public static function pendingRetries(int $limit = 100): array
    {
        $now = date('Y-m-d H:i:s');

        $results = WebhookDelivery::query(self::requireContext())
            ->where('status', WebhookDelivery::STATUS_RETRYING)
            ->where('next_retry_at', '<=', $now)
            ->orderBy('next_retry_at', 'asc')
            ->limit($limit)
            ->get();

        $deliveries = [];
        /** @var WebhookDelivery $delivery */
        foreach ($results as $delivery) {
            $deliveries[] = $delivery;
        }

        return $deliveries;
    }

    /**
     * Get failed deliveries
     *
     * @param int $limit Maximum number of deliveries to return
     * @param string|null $since Only get failures since this date
     * @return array<WebhookDelivery> Failed deliveries
     */
    public static function failedDeliveries(int $limit = 100, ?string $since = null): array
    {
        $query = WebhookDelivery::query(self::requireContext())
            ->where('status', WebhookDelivery::STATUS_FAILED)
            ->orderBy('created_at', 'desc')
            ->limit($limit);

        if ($since !== null) {
            $query->where('created_at', '>=', $since);
        }

        $deliveries = [];
        /** @var WebhookDelivery $delivery */
        foreach ($query->get() as $delivery) {
            $deliveries[] = $delivery;
        }

        return $deliveries;
    }

    /**
     * Retry a failed delivery
     *
     * @param string $uuid The delivery UUID to retry
     * @return bool Whether the retry was scheduled
     */
    public static function retry(string $uuid): bool
    {
        $delivery = self::findDelivery($uuid);

        if ($delivery === null) {
            return false;
        }

        if (!$delivery->isFailed() && !$delivery->isRetrying()) {
            return false;
        }

        $delivery->resetForRetry();

        if (self::$context !== null) {
            $queue = (string) config(self::$context, 'api.webhooks.queue', 'webhooks');
            Jobs\DeliverWebhookJob::enqueue(
                self::$context,
                $delivery->id,
                $queue,
                Jobs\DeliverWebhookJob::configuredConnection(self::$context)
            );
        }

        return true;
    }

    /**
     * Delete delivery records past their retention (`api.webhooks.cleanup`): delivered ones older
     * than `keep_successful_days` (by delivery time), failed ones older than `keep_failed_days`
     * (by creation time). Pending and retrying deliveries are never removed by age.
     *
     * @return array{delivered: int, failed: int} rows removed
     */
    public static function cleanup(): array
    {
        $context = self::requireContext();
        $keepDelivered = max(1, (int) config($context, 'api.webhooks.cleanup.keep_successful_days', 7));
        $keepFailed = max(1, (int) config($context, 'api.webhooks.cleanup.keep_failed_days', 30));
        $db = WebhookDelivery::query($context)->getModel()->getConnection();
        if (!$db->getSchemaBuilder()->hasTable('webhook_deliveries')) {
            return ['delivered' => 0, 'failed' => 0];
        }
        $day = 86400;

        return [
            'delivered' => $db->table('webhook_deliveries')
                ->where('status', WebhookDelivery::STATUS_DELIVERED)
                ->where('delivered_at', '<', date('Y-m-d H:i:s', time() - $keepDelivered * $day))
                ->delete(),
            'failed' => $db->table('webhook_deliveries')
                ->where('status', WebhookDelivery::STATUS_FAILED)
                ->where('created_at', '<', date('Y-m-d H:i:s', time() - $keepFailed * $day))
                ->delete(),
        ];
    }

    /**
     * Send a test webhook to an endpoint
     *
     * @param string $url The URL to test
     * @param string $event The event name (default: 'webhook.test')
     * @param string|null $secret Optional secret for signing
     * @return array{success: bool, status_code?: int, response?: string, error?: string}
     */
    public static function test(string $url, string $event = 'webhook.test', ?string $secret = null): array
    {
        $payload = [
            'event' => $event,
            'timestamp' => time(),
            'data' => [
                'message' => 'This is a test webhook',
                'test' => true,
            ],
        ];

        $jsonPayload = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($jsonPayload === false) {
            return [
                'success' => false,
                'error' => 'Failed to encode payload',
            ];
        }

        // The same destination guard a queued delivery applies, and the same DNS pinning.
        $destination = (new Jobs\DeliverWebhookJob([], self::$context))->checkDestination($url);
        if ($destination['error'] !== null) {
            return [
                'success' => false,
                'error' => $destination['error'],
            ];
        }

        $timestamp = time();

        try {
            $options = [
                'timeout' => 30,
                'max_redirects' => 0,
            ];
            if ($destination['resolve'] !== []) {
                $options['resolve'] = $destination['resolve'];
            }
            $httpClient = \Symfony\Component\HttpClient\HttpClient::create($options);

            $headers = [
                'Content-Type' => 'application/json',
                'X-Webhook-Event' => $event,
                WebhookSignature::TIMESTAMP_HEADER => (string) $timestamp,
                'User-Agent' => 'Glueful-Webhooks/1.0',
            ];

            if ($secret !== null && $secret !== '') {
                $headers = WebhookSignature::headers($jsonPayload, $secret, self::$context, $timestamp) + $headers;
            }

            $response = $httpClient->request('POST', $url, [
                'headers' => $headers,
                'body' => $jsonPayload,
            ]);

            $statusCode = $response->getStatusCode();

            return [
                'success' => $statusCode >= 200 && $statusCode < 300,
                'status_code' => $statusCode,
                'response' => $response->getContent(false),
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Verify a webhook signature
     *
     * @param string $payload The raw request payload
     * @param string $signature The signature from the request
     * @param string $secret The webhook secret
     * @param int|null $tolerance Max age in seconds (null = no check)
     * @return bool Whether the signature is valid
     */
    public static function verify(string $payload, string $signature, string $secret, ?int $tolerance = 300): bool
    {
        return WebhookSignature::verify(
            $payload,
            $signature,
            $secret,
            $tolerance,
            WebhookSignature::getAlgorithm(self::$context)
        );
    }

    private static function requireContext(): ApplicationContext
    {
        if (self::$context === null) {
            throw new \RuntimeException('ApplicationContext is required for webhook operations.');
        }

        return self::$context;
    }

    /**
     * Reset the facade instance (for testing)
     */
    public static function reset(): void
    {
        self::$dispatcher = null;
        self::$context = null;
    }
}
