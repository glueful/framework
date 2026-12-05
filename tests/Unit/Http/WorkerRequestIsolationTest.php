<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Http;

use Glueful\Application;
use Glueful\Auth\UserIdentity;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Bootstrap\RequestLifecycle;
use Glueful\Container\Container;
use Glueful\Container\Definition\DefinitionInterface;
use Glueful\Container\Definition\FactoryDefinition;
use Glueful\Container\RebindableContainer;
use Glueful\Controllers\BaseController;
use Glueful\Database\Connection;
use Glueful\Framework;
use Glueful\Http\RequestContext;
use Glueful\Http\RequestId;
use Glueful\Http\RequestUserContext;
use Glueful\Http\ServerRequestFactory;
use Glueful\Routing\Middleware\AuthMiddleware;
use Glueful\Routing\RouteCache;
use Glueful\Routing\Router;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;

/**
 * A long-running worker (RoadRunner, Swoole, FrankenPHP) serves many requests from one
 * process. Request and user state kept in statics or shared services leaked from one request
 * into the next: the first authenticated user's identity was attached to later requests.
 */
final class WorkerRequestIsolationTest extends TestCase
{
    protected function tearDown(): void
    {
        RequestUserContext::resetRequestState();
        RequestId::reset();
    }

    public function testTheSharedUserContextForgetsThePreviousRequest(): void
    {
        $first = RequestUserContext::getInstance();
        $this->setPrivate($first, 'user', new UserIdentity(uuid: 'first-user'));
        $this->setPrivate($first, 'authAttempted', true);
        $this->setPrivate($first, 'isAuthenticated', true);
        $firstId = $this->getPrivate($first, 'requestId');

        RequestUserContext::resetRequestState();
        $second = RequestUserContext::getInstance();

        self::assertSame($first, $second, 'holders of the shared instance must see the reset');
        // Checked before getUser(), which itself re-runs authentication for the new request.
        self::assertFalse($this->getPrivate($second, 'authAttempted'), 'the next request must authenticate again');
        self::assertNull($second->getUser());
        self::assertNotSame($firstId, $this->getPrivate($second, 'requestId'));
    }

    public function testTheRequestIdChangesBetweenRequests(): void
    {
        $id = request_id();
        self::assertSame($id, request_id(), 'stable within a request');

        RequestId::reset();

        self::assertNotSame($id, request_id());
    }

    public function testAuthAttributesForADifferentUserAreDiscarded(): void
    {
        // The enricher reads the shared user context, which a worker may still hold for an
        // earlier request's user.
        $enricher = new class {
            public function enrichRequest(Request $request): Request
            {
                $request->attributes->set('auth.user', new UserIdentity(uuid: 'first-user', roles: ['admin']));
                $request->attributes->set('auth.user.uuid', 'first-user');
                $request->attributes->set('auth.roles', ['admin']);
                $request->attributes->set('tenant.id', 'tenant-of-first-user');
                return $request;
            }
        };
        $middleware = new AuthMiddleware(
            container: $this->containerWith([
                \Glueful\Permissions\Middleware\AuthToRequestAttributesMiddleware::class => $enricher,
            ]),
            context: ApplicationContext::forTesting(dirname(__DIR__, 3)),
        );

        $request = Request::create('/');
        $request->attributes->set('tenant.id', 'tenant-from-routing');
        $this->callPrivate($middleware, 'autoEnrichRequest', $request, ['uuid' => 'second-user']);

        self::assertFalse($request->attributes->has('auth.user'));
        self::assertFalse($request->attributes->has('auth.user.uuid'));
        self::assertFalse($request->attributes->has('auth.roles'));
        self::assertSame('tenant-from-routing', $request->attributes->get('tenant.id'));
    }

    public function testAuthAttributesForTheAuthenticatedUserAreKept(): void
    {
        $enricher = new class {
            public function enrichRequest(Request $request): Request
            {
                $request->attributes->set('auth.user', new UserIdentity(uuid: 'second-user', roles: ['editor']));
                return $request;
            }
        };
        $middleware = new AuthMiddleware(
            container: $this->containerWith([
                \Glueful\Permissions\Middleware\AuthToRequestAttributesMiddleware::class => $enricher,
            ]),
            context: ApplicationContext::forTesting(dirname(__DIR__, 3)),
        );

        $request = Request::create('/');
        $this->callPrivate($middleware, 'autoEnrichRequest', $request, ['uuid' => 'second-user']);

        $identity = $request->attributes->get('auth.user');
        self::assertInstanceOf(UserIdentity::class, $identity);
        self::assertSame(['editor'], $identity->roles());
    }

    public function testRequestResetsAreRegisteredOnAProductionCompiledContainer(): void
    {
        // Production builds a compiled container, which implements RebindableContainer but is not
        // the dev Container class. The resets used to be registered only for the latter.
        $container = new class implements RebindableContainer {
            /** @var array<string, DefinitionInterface> */
            private array $defs = [];
            /** @var array<string, mixed> */
            private array $resolved = [];

            public function load(array $defs): void
            {
                foreach ($defs as $id => $def) {
                    if ($def instanceof DefinitionInterface) {
                        $this->defs[$id] = $def;
                    }
                }
            }

            public function has(string $id): bool
            {
                return isset($this->defs[$id]);
            }

            public function get(string $id): mixed
            {
                return $this->resolved[$id] ??= $this->defs[$id]->resolve($this);
            }
        };
        $context = ApplicationContext::forTesting(dirname(__DIR__, 3));
        $context->setContainer($container);

        $framework = (new \ReflectionClass(Framework::class))->newInstanceWithoutConstructor();
        $this->setPrivate($framework, 'container', $container);
        $this->callPrivate($framework, 'registerContextServices', $context);
        $this->callPrivate($framework, 'registerRequestLifecycleHooks', $context);

        self::assertTrue($container->has(RequestLifecycle::class));

        $userContext = RequestUserContext::getInstance();
        $this->setPrivate($userContext, 'user', new UserIdentity(uuid: 'first-user'));
        $this->setPrivate($userContext, 'authAttempted', true);

        $lifecycle = $container->get(RequestLifecycle::class);
        self::assertInstanceOf(RequestLifecycle::class, $lifecycle);
        $lifecycle->endRequest();

        self::assertNull($userContext->getUser());
    }

    public function testASharedControllerSeesTheCurrentRequest(): void
    {
        $context = new ApplicationContext(sys_get_temp_dir() . '/worker_isolation_' . uniqid());
        (new RouteCache($context))->clear();

        $controller = new class extends BaseController {
            public function __construct()
            {
                // Skip the parent constructor: only the per-request state is under test.
            }

            /** @return array<string, string> */
            public function show(): array
            {
                return ['path' => $this->request->getPathInfo()];
            }
        };
        $class = $controller::class;
        $container = $this->containerWith([ApplicationContext::class => $context, $class => $controller]);

        $router = new Router($container);
        $router->get('/first', [$class, 'show']);
        $router->get('/second', [$class, 'show']);

        $router->dispatch(Request::create('/first'));
        $response = $router->dispatch(Request::create('/second'));
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame('/second', $payload['data']['path'] ?? $payload['path'] ?? null);
    }

    public function testAControllerPrefersTheUserTheAuthMiddlewareVerified(): void
    {
        $controller = new class extends BaseController {
            public function __construct()
            {
            }

            public function user(): ?UserIdentity
            {
                return $this->currentUser;
            }
        };
        // The process-wide user context still describes an earlier request's user.
        $stale = RequestUserContext::getInstance();
        $this->setPrivate($stale, 'user', new UserIdentity(uuid: 'first-user'));
        $this->setPrivate($stale, 'authAttempted', true);

        $request = Request::create('/');
        $request->attributes->set('auth.user', new UserIdentity(uuid: 'second-user'));
        $controller->useRequest($request);

        self::assertSame('second-user', $controller->user()?->uuid());
    }

    public function testServicesGetTheRequestBeingHandled(): void
    {
        $context = new ApplicationContext(sys_get_temp_dir() . '/worker_isolation_' . uniqid());
        (new RouteCache($context))->clear();
        // Like RequestProvider: the container's Request is built once, from the globals.
        $container = new Container([
            Request::class => new FactoryDefinition(Request::class, static fn() => Request::create('/from-globals')),
            'request' => new FactoryDefinition('request', static fn($c) => $c->get(Request::class)),
            LoggerInterface::class => new NullLogger(),
            ApplicationContext::class => $context,
        ]);
        $context->setContainer($container);
        $container->get(Request::class); // resolved during boot, before any request

        $router = new Router($container);
        $router->get('/{name}', static fn(): array => [
            'request' => $container->get(Request::class)->getPathInfo(),
            'alias' => $container->get('request')->getPathInfo(),
        ]);
        $container->load([Router::class => $router]);

        $app = new Application($context);
        $app->handle(Request::create('/first'));
        $payload = json_decode((string) $app->handle(Request::create('/second'))->getContent(), true);

        self::assertSame(['request' => '/second', 'alias' => '/second'], $payload['data'] ?? $payload);
    }

    public function testATransactionLeftOpenIsRolledBackAtTheEndOfTheRequestOnly(): void
    {
        $container = new Container([LoggerInterface::class => new NullLogger()]);
        $context = ApplicationContext::forTesting(dirname(__DIR__, 3));
        $context->setContainer($container);
        $framework = (new \ReflectionClass(Framework::class))->newInstanceWithoutConstructor();
        $this->setPrivate($framework, 'container', $container);
        $this->callPrivate($framework, 'registerContextServices', $context);
        $this->callPrivate($framework, 'registerRequestLifecycleHooks', $context);
        $lifecycle = $container->get(RequestLifecycle::class);
        self::assertInstanceOf(RequestLifecycle::class, $lifecycle);

        $connection = new Connection([
            'engine' => 'sqlite',
            'sqlite' => ['primary' => ':memory:'],
            'pooling' => ['enabled' => false],
        ]);
        $connection->getTransactionManager()->begin();

        // A test may wrap handle() in a transaction of its own: the start of a request keeps it.
        $lifecycle->beginRequest();
        self::assertSame(1, $connection->transactionLevel());

        $lifecycle->endRequest();
        self::assertSame(0, $connection->transactionLevel());
        self::assertFalse($connection->getPDO()->inTransaction());
    }

    public function testRequestContextDescribesTheHandledRequestNotTheGlobals(): void
    {
        // A worker server may hand the application a request without filling the PHP globals.
        $context = new ApplicationContext(sys_get_temp_dir() . '/worker_isolation_' . uniqid());
        (new RouteCache($context))->clear();
        $container = new Container([
            ServerRequestInterface::class => new FactoryDefinition(
                ServerRequestInterface::class,
                static fn() => ServerRequestFactory::fromGlobals()
            ),
            RequestContext::class => new FactoryDefinition(
                RequestContext::class,
                static fn($c) => new RequestContext($c->get(ServerRequestInterface::class))
            ),
            LoggerInterface::class => new NullLogger(),
            ApplicationContext::class => $context,
        ]);
        $context->setContainer($container);
        $framework = (new \ReflectionClass(Framework::class))->newInstanceWithoutConstructor();
        $this->setPrivate($framework, 'container', $container);
        $this->callPrivate($framework, 'registerContextServices', $context);
        $this->callPrivate($framework, 'registerRequestLifecycleHooks', $context);
        $container->get(RequestContext::class); // resolved during boot

        $router = new Router($container);
        $router->post('/{name}', static function () use ($container): array {
            $rc = $container->get(RequestContext::class);
            return ['token' => $rc->getBearerToken(), 'title' => $rc->getBodyParam('title')];
        });
        $container->load([Router::class => $router]);
        $app = new Application($context);

        $payloads = [];
        foreach (['first', 'second'] as $name) {
            $request = Request::create('/' . $name, 'POST', server: [
                'HTTP_AUTHORIZATION' => 'Bearer token-' . $name,
                'CONTENT_TYPE' => 'application/json',
            ], content: (string) json_encode(['title' => 'title-' . $name]));
            $response = $app->handle($request);
            $app->terminate($request, $response);
            $payload = json_decode((string) $response->getContent(), true);
            $payloads[] = $payload['data'] ?? $payload;
        }

        self::assertSame([
            ['token' => 'token-first', 'title' => 'title-first'],
            ['token' => 'token-second', 'title' => 'title-second'],
        ], $payloads);
    }

    public function testReloadingAResolvedServiceReplacesIt(): void
    {
        $container = new Container(['svc' => new FactoryDefinition('svc', static fn() => 'old')]);
        self::assertSame('old', $container->get('svc'));

        $container->load(['svc' => 'new']);

        self::assertSame('new', $container->get('svc'));
    }

    /** @param array<string, mixed> $services */
    private function containerWith(array $services): ContainerInterface
    {
        return new class ($services) implements ContainerInterface {
            /** @param array<string, mixed> $services */
            public function __construct(private readonly array $services)
            {
            }

            public function has(string $id): bool
            {
                return array_key_exists($id, $this->services);
            }

            public function get(string $id): mixed
            {
                if (!$this->has($id)) {
                    throw new class ("Service '{$id}' not found") extends \RuntimeException implements
                        NotFoundExceptionInterface {
                    };
                }
                return $this->services[$id];
            }
        };
    }

    private function callPrivate(object $object, string $method, mixed ...$args): mixed
    {
        return (new \ReflectionMethod($object, $method))->invoke($object, ...$args);
    }

    private function getPrivate(object $object, string $property): mixed
    {
        return (new \ReflectionProperty($object, $property))->getValue($object);
    }

    private function setPrivate(object $object, string $property, mixed $value): void
    {
        $ref = new \ReflectionProperty($object, $property);
        $ref->setValue($object, $value);
    }
}
