<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Api\Webhooks;

use Glueful\Api\Webhooks\Http\Controllers\WebhookController;
use Glueful\Api\Webhooks\Webhook;
use Glueful\Api\Webhooks\WebhookDelivery;
use Glueful\Api\Webhooks\WebhookDispatcher;
use Glueful\Api\Webhooks\WebhookSubscription;
use Glueful\Bindings\Binding;
use Glueful\Bindings\BindingRegistry;
use Glueful\Bindings\Exceptions\AmbiguousBindingException;
use Glueful\Bindings\Exceptions\BindingRefusedException;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Container\Container;
use Glueful\Database\Connection;
use Glueful\Framework;
use Glueful\Migrations\Webhooks\AddWebhookSubscriptionBinding;
use Glueful\Migrations\Webhooks\CreateWebhookTables;
use Glueful\Routing\RouteManifest;
use Glueful\Tests\Support\Bindings\FakeBindingProvider;
use Glueful\Tests\Support\Bindings\FakeTargetValidatingBindingProvider;
use LogicException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Bound webhook subscriptions (design 2026-12-03 §4.4): an event raised inside a binding reaches
 * that binding's subscriptions plus the unbound ones, never another binding's. A subscription's
 * binding is fixed at creation. The binding provider is an in-suite fake.
 */
final class WebhookBindingTest extends TestCase
{
    private string $appPath;
    private ApplicationContext $context;
    private Connection $db;
    private FakeBindingProvider $tenants;
    private BindingRegistry $registry;

    protected function setUp(): void
    {
        RouteManifest::reset();
        $this->appPath = sys_get_temp_dir() . '/glueful-webhooks-binding-' . uniqid('', true);
        $cfg = $this->appPath . '/config';
        mkdir($cfg, 0755, true);
        $files = [
            'app' => "['name' => 'T', 'version_full' => '1.0.0', 'env' => 'testing', 'debug' => true, "
                . "'key' => 'test-key']",
            'database' => "['engine' => 'sqlite', 'sqlite' => ['primary' => '" . $this->appPath . "/w.sqlite'], "
                . "'pooling' => ['enabled' => false]]",
            'cache' => "['enabled' => true, 'default' => 'array', 'stores' => ['array' => ['driver' => 'array']]]",
            'security' => "['csrf' => ['enabled' => false]]",
            'session' => "['jwt_key' => 'test']",
            'queue' => "['default' => 'database', 'connections' => ['database' => ['driver' => 'database', "
                . "'table' => 'queue_jobs', 'queue' => 'default']]]",
            'api' => "['webhooks' => ['enabled' => true, 'require_https' => true]]",
        ];
        foreach ($files as $name => $body) {
            file_put_contents("{$cfg}/{$name}.php", "<?php\nreturn {$body};\n");
        }
        $app = Framework::create($this->appPath)->boot(allowReboot: true);
        $this->context = $app->getContext();
        $this->db = Connection::fromContext($this->context);

        $root = dirname(__DIR__, 4);
        require_once $root . '/migrations/webhooks/001_CreateWebhookTables.php';
        require_once $root . '/migrations/webhooks/002_AddWebhookSubscriptionBinding.php';
        require_once $root . '/migrations/queue/001_CreateQueueSystemTables.php';
        $schema = $this->db->getSchemaBuilder();
        (new CreateWebhookTables())->up($schema);
        (new AddWebhookSubscriptionBinding())->up($schema);
        (new \Glueful\Migrations\Queue\CreateQueueSystemTables())->up($schema);

        $this->tenants = new FakeBindingProvider('tenant');
        $this->registry = new BindingRegistry([$this->tenants]);
        $this->useRegistry($this->registry);

        Webhook::reset();
        Webhook::setContext($this->context);
    }

    protected function tearDown(): void
    {
        Webhook::reset();
        RouteManifest::reset();
        exec('rm -rf ' . escapeshellarg($this->appPath));
    }

    // ── Subscribe ──

    public function testABoundSubscriptionStoresItsBinding(): void
    {
        $sub = Webhook::subscribe(['order.*'], 'https://a.example/hook', [], new Binding('tenant', 'A'));

        $fresh = Webhook::findSubscription($sub->uuid);
        self::assertNotNull($fresh);
        self::assertTrue($fresh->getBinding()?->equals(new Binding('tenant', 'A')) ?? false);
    }

    public function testSubscribingForATypeThatIsNotEnforcedIsRefused(): void
    {
        $this->tenants->enforcingNow = false;

        $this->expectException(BindingRefusedException::class);
        Webhook::subscribe(['order.*'], 'https://a.example/hook', [], new Binding('tenant', 'A'));
    }

    public function testSubscribingForATypeNoProviderOwnsIsRefused(): void
    {
        $this->expectException(BindingRefusedException::class);
        Webhook::subscribe(['order.*'], 'https://a.example/hook', [], new Binding('seller', 'S'));
    }

    public function testSubscribingToAnIdTheProviderDoesNotAcceptIsRefused(): void
    {
        $this->useRegistry(new BindingRegistry([new FakeTargetValidatingBindingProvider(['A'])]));
        $sub = Webhook::subscribe(['order.*'], 'https://a.example/hook', [], new Binding('tenant', 'A'));
        self::assertSame('A', $sub->getBinding()?->id);

        $this->expectException(BindingRefusedException::class);
        $this->expectExceptionMessage('does not accept that id');
        Webhook::subscribe(['order.*'], 'https://a.example/hook', [], new Binding('tenant', 'unknown'));
    }

    public function testASubscriptionsBindingIsImmutableOnTheModel(): void
    {
        $sub = Webhook::subscribe(['order.*'], 'https://a.example/hook', [], new Binding('tenant', 'A'));
        $fresh = Webhook::findSubscription($sub->uuid);
        self::assertNotNull($fresh);

        // URL and secret changes stay allowed within the same binding.
        $fresh->update(['url' => 'https://a.example/v2']);
        $fresh->rotateSecret();

        $this->expectException(LogicException::class);
        $fresh->update(['binding_id' => 'B']);
    }

    public function testAnUnboundSubscriptionCannotBeBoundLater(): void
    {
        $sub = Webhook::subscribe(['order.*'], 'https://p.example/hook');
        $fresh = Webhook::findSubscription($sub->uuid);
        self::assertNotNull($fresh);

        $this->expectException(LogicException::class);
        $fresh->update(['binding_type' => 'tenant', 'binding_id' => 'A']);
    }

    // ── Dispatch ──

    public function testAnEventRaisedInABindingReachesItsSubscriptionsAndUnboundOnesNeverAnothers(): void
    {
        $a = Webhook::subscribe(['order.*'], 'https://a.example/hook', [], new Binding('tenant', 'A'));
        $b = Webhook::subscribe(['order.*'], 'https://b.example/hook', [], new Binding('tenant', 'B'));
        $platform = Webhook::subscribe(['order.*'], 'https://platform.example/hook');

        $this->tenants->pinned = new Binding('tenant', 'A');
        $deliveries = $this->dispatcher()->dispatch('order.placed', ['id' => 1]);

        self::assertEqualsCanonicalizing([$a->id, $platform->id], $this->subscriptionIds($deliveries));
        self::assertNotContains($b->id, $this->subscriptionIds($deliveries));
    }

    public function testAnEventRaisedOutsideAnyBindingReachesUnboundSubscriptionsOnly(): void
    {
        Webhook::subscribe(['order.*'], 'https://a.example/hook', [], new Binding('tenant', 'A'));
        $platform = Webhook::subscribe(['order.*'], 'https://platform.example/hook');

        $deliveries = $this->dispatcher()->dispatch('order.placed', ['id' => 1]);

        self::assertSame([$platform->id], $this->subscriptionIds($deliveries));
    }

    public function testAnExplicitBindingOptionWinsOverTheCurrentOne(): void
    {
        $a = Webhook::subscribe(['order.*'], 'https://a.example/hook', [], new Binding('tenant', 'A'));
        $b = Webhook::subscribe(['order.*'], 'https://b.example/hook', [], new Binding('tenant', 'B'));
        $platform = Webhook::subscribe(['order.*'], 'https://platform.example/hook');
        $this->tenants->pinned = new Binding('tenant', 'A');
        $dispatcher = $this->dispatcher();

        $asB = $dispatcher->dispatch('order.placed', [], ['binding' => ['type' => 'tenant', 'id' => 'B']]);
        self::assertEqualsCanonicalizing([$b->id, $platform->id], $this->subscriptionIds($asB));

        $asA = $dispatcher->dispatch('order.placed', [], ['binding' => new Binding('tenant', 'A')]);
        self::assertEqualsCanonicalizing([$a->id, $platform->id], $this->subscriptionIds($asA));

        $outside = $dispatcher->dispatch('order.placed', [], ['binding' => null]);
        self::assertSame([$platform->id], $this->subscriptionIds($outside));
    }

    public function testAnAmbiguousContextThrowsInsteadOfGuessing(): void
    {
        $sellers = new FakeBindingProvider('seller');
        $this->tenants->pinned = new Binding('tenant', 'A');
        $sellers->pinned = new Binding('seller', 'S');
        $dispatcher = new WebhookDispatcher(null, $this->context, new BindingRegistry([$this->tenants, $sellers]));
        Webhook::subscribe(['order.*'], 'https://platform.example/hook');

        try {
            $dispatcher->dispatch('order.placed', []);
            self::fail('an ambiguous binding context must throw');
        } catch (AmbiguousBindingException) {
            self::assertSame(0, (int) $this->db->table('webhook_deliveries')->count(), 'nothing was sent');
        }
    }

    public function testAMalformedBindingOptionIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->dispatcher()->dispatch('order.placed', [], ['binding' => 'tenant:A']);
    }

    public function testAHalfSetSubscriptionReceivesNothing(): void
    {
        $sub = Webhook::subscribe(['order.*'], 'https://x.example/hook');
        $this->db->table('webhook_subscriptions')->where('id', $sub->id)->update(['binding_type' => 'tenant']);

        $this->tenants->pinned = new Binding('tenant', 'A');
        self::assertSame([], $this->dispatcher()->dispatch('order.placed', []));
        $this->tenants->pinned = null;
        self::assertSame([], $this->dispatcher()->dispatch('order.placed', []));
    }

    // ── Management API ──

    public function testCreateAcceptsABindingAndResponsesCarryIt(): void
    {
        $response = $this->controller()->createSubscription($this->jsonRequest('POST', [
            'url' => 'https://a.example/hook',
            'events' => ['order.*'],
            'binding' => ['type' => 'tenant', 'id' => 'A'],
        ]));

        self::assertSame(201, $response->getStatusCode());
        $data = $this->decode($response)['data'];
        self::assertSame(['type' => 'tenant', 'id' => 'A'], $data['binding']);

        $read = $this->decode($this->controller()->getSubscription($data['uuid']))['data'];
        self::assertSame(['type' => 'tenant', 'id' => 'A'], $read['binding']);
    }

    public function testAnUnboundSubscriptionReportsANullBinding(): void
    {
        $sub = Webhook::subscribe(['order.*'], 'https://p.example/hook');

        $read = $this->decode($this->controller()->getSubscription($sub->uuid))['data'];
        self::assertArrayHasKey('binding', $read);
        self::assertNull($read['binding']);
    }

    public function testCreateRefusesAMalformedOrUnenforcedBinding(): void
    {
        $malformed = $this->controller()->createSubscription($this->jsonRequest('POST', [
            'url' => 'https://a.example/hook',
            'events' => ['order.*'],
            'binding' => ['type' => 'tenant'],
        ]));
        self::assertSame(400, $malformed->getStatusCode());

        $unenforced = $this->controller()->createSubscription($this->jsonRequest('POST', [
            'url' => 'https://a.example/hook',
            'events' => ['order.*'],
            'binding' => ['type' => 'seller', 'id' => 'S'],
        ]));
        self::assertSame(422, $unenforced->getStatusCode());
        self::assertSame(0, (int) $this->db->table('webhook_subscriptions')->count());
    }

    public function testCreateRefusesAnIdTheProviderDoesNotAcceptWith422(): void
    {
        // The management route takes the binding from the body; the provider has the last word.
        $this->useRegistry(new BindingRegistry([new FakeTargetValidatingBindingProvider(['A'])]));

        $response = $this->controller()->createSubscription($this->jsonRequest('POST', [
            'url' => 'https://a.example/hook',
            'events' => ['order.*'],
            'binding' => ['type' => 'tenant', 'id' => 'inactive-or-unknown'],
        ]));

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(0, (int) $this->db->table('webhook_subscriptions')->count());
    }

    public function testUpdateRefusesABindingWith422AndLeavesTheSubscriptionAlone(): void
    {
        $sub = Webhook::subscribe(['order.*'], 'https://a.example/hook', [], new Binding('tenant', 'A'));

        $response = $this->controller()->updateSubscription($this->jsonRequest('PATCH', [
            'url' => 'https://b.example/hook',
            'binding' => ['type' => 'tenant', 'id' => 'B'],
        ]), $sub->uuid);

        self::assertSame(422, $response->getStatusCode());
        $fresh = Webhook::findSubscription($sub->uuid);
        self::assertNotNull($fresh);
        self::assertSame('https://a.example/hook', $fresh->url);
        self::assertSame('A', $fresh->binding_id);
    }

    public function testUpdateWithoutABindingStillWorks(): void
    {
        $sub = Webhook::subscribe(['order.*'], 'https://a.example/hook', [], new Binding('tenant', 'A'));

        $response = $this->controller()->updateSubscription(
            $this->jsonRequest('PATCH', ['url' => 'https://a.example/v2']),
            $sub->uuid
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['type' => 'tenant', 'id' => 'A'], $this->decode($response)['data']['binding']);
    }

    public function testListFiltersByBinding(): void
    {
        $a = Webhook::subscribe(['order.*'], 'https://a.example/hook', [], new Binding('tenant', 'A'));
        Webhook::subscribe(['order.*'], 'https://b.example/hook', [], new Binding('tenant', 'B'));
        Webhook::subscribe(['order.*'], 'https://platform.example/hook');

        $response = $this->controller()->listSubscriptions(
            Request::create('/', 'GET', ['binding_type' => 'tenant', 'binding_id' => 'A'])
        );
        $data = $this->decode($response)['data'];

        self::assertSame([$a->uuid], array_column($data['subscriptions'], 'uuid'));
        self::assertSame(1, $data['pagination']['total']);
    }

    // ── Harness ──

    private function dispatcher(): WebhookDispatcher
    {
        return new WebhookDispatcher(null, $this->context);
    }

    /**
     * @param array<WebhookDelivery> $deliveries
     * @return list<int>
     */
    private function subscriptionIds(array $deliveries): array
    {
        return array_values(array_map(static fn(WebhookDelivery $d): int => (int) $d->subscription_id, $deliveries));
    }

    private function controller(): WebhookController
    {
        return new class ($this->context) extends WebhookController {
            protected function requirePermission(
                string $permission,
                string $resource = 'system',
                array $context = []
            ): void {
            }
        };
    }

    private function useRegistry(BindingRegistry $registry): void
    {
        $container = $this->context->getContainer();
        self::assertInstanceOf(Container::class, $container);
        $this->context->setContainer($container->with([BindingRegistry::class => $registry]));
    }

    /** @param array<string, mixed> $body */
    private function jsonRequest(string $method, array $body): Request
    {
        return Request::create('/', $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($body));
    }

    /** @return array<string, mixed> */
    private function decode(\Symfony\Component\HttpFoundation\Response $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
