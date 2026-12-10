<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Http;

use Glueful\Application;
use Glueful\Auth\AuthenticationGuard;
use Glueful\Auth\SessionStore;
use Glueful\Auth\TokenManager;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Bootstrap\RequestLifecycle;
use Glueful\Container\Container;
use Glueful\Container\Definition\FactoryDefinition;
use Glueful\Framework;
use Glueful\Http\RequestContext;
use Glueful\Http\RequestId;
use Glueful\Http\RequestUserContext;
use Glueful\Http\ServerRequestFactory;
use Glueful\Routing\RouteCache;
use Glueful\Routing\Router;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;

/**
 * The per-request resets only touch services this process has already built. They used to call
 * has() then get() on each one, which constructed the session store, token manager, auth guard,
 * request context and PSR-7 request (and the database and cache behind them) on every request,
 * including public ones that never authenticate.
 */
final class LazyRequestResetsTest extends TestCase
{
    /** @var array<string, int> */
    private array $built = [];

    /** @var array<string, int> */
    private array $resets = [];

    protected function tearDown(): void
    {
        RequestUserContext::resetRequestState();
        RequestId::reset();
    }

    public function testARequestThatNeverAsksForThemBuildsNone(): void
    {
        [, , $lifecycle] = $this->boot();

        $lifecycle->beginRequest();
        $lifecycle->endRequest();

        self::assertSame([], $this->built);
    }

    public function testAServiceAlreadyBuiltIsStillResetAtEachRequestBoundary(): void
    {
        [$container, , $lifecycle] = $this->boot();
        $container->get(SessionStore::class);
        $container->get(AuthenticationGuard::class);

        $lifecycle->beginRequest();
        $lifecycle->endRequest();

        self::assertSame(2, $this->resets[SessionStore::class] ?? 0);
        self::assertSame(2, $this->resets[AuthenticationGuard::class] ?? 0);
        self::assertArrayNotHasKey(TokenManager::class, $this->built, 'unbuilt: left alone');
        self::assertSame([SessionStore::class => 1, AuthenticationGuard::class => 1], $this->built);
    }

    public function testARequestContextFirstBuiltMidRequestFollowsEveryLaterRequest(): void
    {
        // Not resolved during boot: the first request builds it, and the later ones must still
        // see their own request, not the first one's.
        $root = sys_get_temp_dir() . '/lazy_resets_' . bin2hex(random_bytes(4));
        $context = new ApplicationContext($root);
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
        $this->registerHooks($container, $context);

        $router = new Router($container);
        $router->get('/{name}', static function () use ($container): array {
            return ['token' => $container->get(RequestContext::class)->getBearerToken()];
        });
        $container->load([Router::class => $router]);
        $app = new Application($context);

        $tokens = [];
        foreach (['first', 'second', 'third'] as $name) {
            $request = Request::create('/' . $name, server: ['HTTP_AUTHORIZATION' => 'Bearer token-' . $name]);
            $response = $app->handle($request);
            $app->terminate($request, $response);
            $payload = json_decode((string) $response->getContent(), true);
            $tokens[] = ($payload['data'] ?? $payload)['token'] ?? null;
        }

        self::assertSame(['token-first', 'token-second', 'token-third'], $tokens);
    }

    /**
     * @return array{0: Container, 1: ApplicationContext, 2: RequestLifecycle}
     */
    private function boot(): array
    {
        $container = new Container([LoggerInterface::class => new NullLogger()]);
        foreach ([SessionStore::class, TokenManager::class] as $id) {
            $container->load([$id => new FactoryDefinition($id, fn() => $this->fake($id, 'resetRequestCache'))]);
        }
        foreach ([AuthenticationGuard::class, RequestContext::class] as $id) {
            $container->load([$id => new FactoryDefinition($id, fn() => $this->fake($id, 'reset'))]);
        }
        $container->load([ServerRequestInterface::class => new FactoryDefinition(
            ServerRequestInterface::class,
            function (): ServerRequestInterface {
                $this->built[ServerRequestInterface::class] = ($this->built[ServerRequestInterface::class] ?? 0) + 1;
                return ServerRequestFactory::fromGlobals();
            }
        )]);

        $context = ApplicationContext::forTesting(dirname(__DIR__, 3));
        $context->setContainer($container);
        $this->registerHooks($container, $context);
        $lifecycle = $container->get(RequestLifecycle::class);
        self::assertInstanceOf(RequestLifecycle::class, $lifecycle);

        return [$container, $context, $lifecycle];
    }

    private function registerHooks(Container $container, ApplicationContext $context): void
    {
        $framework = (new \ReflectionClass(Framework::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($framework, 'container'))->setValue($framework, $container);
        (new \ReflectionMethod($framework, 'registerContextServices'))->invoke($framework, $context);
        (new \ReflectionMethod($framework, 'registerRequestLifecycleHooks'))->invoke($framework, $context);
    }

    private function fake(string $id, string $resetMethod): object
    {
        $this->built[$id] = ($this->built[$id] ?? 0) + 1;
        $onReset = function () use ($id): void {
            $this->resets[$id] = ($this->resets[$id] ?? 0) + 1;
        };

        return $resetMethod === 'reset'
            ? new class ($onReset) {
                public function __construct(private \Closure $onReset)
                {
                }

                public function reset(): void
                {
                    ($this->onReset)();
                }
            }
            : new class ($onReset) {
                public function __construct(private \Closure $onReset)
                {
                }

                public function resetRequestCache(): void
                {
                    ($this->onReset)();
                }
            };
    }
}
