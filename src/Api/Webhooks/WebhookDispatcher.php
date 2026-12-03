<?php

declare(strict_types=1);

namespace Glueful\Api\Webhooks;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Api\Webhooks\Contracts\WebhookDispatcherInterface;
use Glueful\Api\Webhooks\Contracts\WebhookPayloadInterface;
use Glueful\Api\Webhooks\Events\WebhookDispatchedEvent;
use Glueful\Api\Webhooks\Jobs\DeliverWebhookJob;
use Glueful\Bindings\Binding;
use Glueful\Bindings\BindingRegistry;
use Glueful\Bindings\Exceptions\AmbiguousBindingException;
use Glueful\Events\EventService;
use InvalidArgumentException;

/**
 * Central webhook dispatcher
 *
 * Orchestrates webhook dispatching by:
 * - Finding matching subscriptions for events (and, for bound subscriptions, the binding the
 *   event was raised in)
 * - Creating delivery records
 * - Queueing delivery jobs
 */
class WebhookDispatcher implements WebhookDispatcherInterface
{
    private WebhookPayloadInterface $payloadBuilder;
    private ?ApplicationContext $context;
    private ?BindingRegistry $bindings = null;

    public function __construct(
        ?WebhookPayloadInterface $payloadBuilder = null,
        ?ApplicationContext $context = null,
        ?BindingRegistry $bindings = null
    ) {
        $this->context = $context;
        $this->payloadBuilder = $payloadBuilder ?? new WebhookPayload();
        $this->bindings = $bindings;
    }

    /**
     * Dispatch a webhook event to all matching subscribers
     *
     * Options (all optional) apply to the queued delivery jobs:
     * - `queue` (string): queue name, overriding `api.webhooks.queue`
     * - `connection` (string): queue connection, overriding `api.webhooks.connection`
     * - `delay` (int): seconds before the first delivery attempt
     *
     * And one that selects the recipients:
     * - `binding` (Binding|array{type: string, id: string}|null): the binding the event was raised
     *   in. When the key is absent, the current binding is asked of the BindingRegistry. An
     *   explicit null means "raised outside any binding".
     *
     * An event raised in a binding goes to the active subscriptions bound to that binding plus
     * the unbound ones; an event raised outside any binding goes to unbound subscriptions only.
     *
     * @param string $event Event name (e.g., 'user.created')
     * @param array<string, mixed> $data Event data
     * @param array<string, mixed> $options Additional options (see above)
     * @return array<WebhookDelivery> Created delivery records
     * @throws AmbiguousBindingException when no binding is given and more than one is active
     * @throws InvalidArgumentException when the `binding` option is malformed
     */
    public function dispatch(string $event, array $data, array $options = []): array
    {
        $deliveries = [];
        $config = $this->getConfig();

        // Check if webhooks are enabled
        $isEnabled = (bool) ($config['enabled'] ?? true);
        if (!$isEnabled) {
            return $deliveries;
        }

        // Find active subscriptions for this event
        if ($this->context === null) {
            throw new \RuntimeException('ApplicationContext is required for webhook dispatch.');
        }

        $binding = $this->resolveBinding($this->context, $options);

        // Filtered in PHP, like listensTo(): an unbound subscription matches every binding, a
        // bound one only its own (a half-set binding matches nothing).
        $subscriptions = WebhookSubscription::query($this->context)
            ->where('is_active', true)
            ->get()
            ->filter(fn(WebhookSubscription $sub) => $sub->listensTo($event)
                && (!$sub->isBound() || ($binding !== null && $sub->hasBinding($binding))));

        /** @var WebhookSubscription $subscription */
        foreach ($subscriptions as $subscription) {
            $delivery = $this->createDelivery($subscription, $event, $data);
            $deliveries[] = $delivery;

            // Queue the delivery job
            $this->queueDelivery($delivery, $config, $options);
        }

        // Dispatch internal event if any deliveries were created
        if (count($deliveries) > 0) {
            if ($this->context !== null) {
                app($this->context, EventService::class)->dispatch(
                    new WebhookDispatchedEvent($event, count($deliveries))
                );
            }
        }

        return $deliveries;
    }

    /**
     * The binding the event was raised in: the `binding` option when the caller passed one
     * (an explicit null = none), else the registry's single current binding.
     *
     * @param array<string, mixed> $options
     */
    private function resolveBinding(ApplicationContext $context, array $options): ?Binding
    {
        if (!array_key_exists('binding', $options)) {
            return ($this->bindings ?? BindingRegistry::fromContext($context))->current($context);
        }

        $value = $options['binding'];
        if ($value === null || $value instanceof Binding) {
            return $value;
        }
        if (is_array($value)) {
            return Binding::fromArray($value);
        }

        throw new InvalidArgumentException(
            'The "binding" dispatch option must be a Binding, an array{type, id} or null.'
        );
    }

    /**
     * Create a delivery record
     *
     * @param array<string, mixed> $data
     */
    private function createDelivery(
        WebhookSubscription $subscription,
        string $event,
        array $data
    ): WebhookDelivery {
        if ($this->context === null) {
            throw new \RuntimeException('ApplicationContext is required for webhook delivery creation.');
        }

        $delivery = WebhookDelivery::query($this->context)->create([
            'subscription_id' => $subscription->id,
            'event' => $event,
            'payload' => $this->payloadBuilder->build($event, $data),
            'status' => WebhookDelivery::STATUS_PENDING,
            'attempts' => 0,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        if (!$delivery instanceof WebhookDelivery) {
            throw new \RuntimeException('Unexpected delivery model returned.');
        }

        return $delivery;
    }

    /**
     * Queue a delivery job
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $options Per-dispatch `queue`, `connection`, `delay`
     */
    private function queueDelivery(WebhookDelivery $delivery, array $config, array $options = []): void
    {
        if ($this->context === null) {
            return;
        }

        $queue = self::nonEmptyString($options['queue'] ?? null)
            ?? self::nonEmptyString($config['queue'] ?? null)
            ?? 'webhooks';
        $connection = self::nonEmptyString($options['connection'] ?? null)
            ?? self::nonEmptyString($config['connection'] ?? null);
        $delay = is_numeric($options['delay'] ?? null) ? max(0, (int) $options['delay']) : 0;

        DeliverWebhookJob::enqueue($this->context, $delivery->id, $queue, $connection, $delay);
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Get webhook configuration
     *
     * @return array<string, mixed>
     */
    private function getConfig(): array
    {
        if (function_exists('config') && $this->context !== null) {
            return (array) config($this->context, 'api.webhooks', []);
        }

        return [];
    }
}
