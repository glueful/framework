<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Routing;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Container\Container;
use Glueful\Container\Definition\FactoryDefinition;
use Glueful\Container\Definition\ValueDefinition;
use Glueful\Extensions\ServiceProvider;
use Glueful\Routing\AttributeRouteLoader;
use Glueful\Routing\Attributes\Controller;
use Glueful\Routing\Attributes\Get;
use Glueful\Routing\Attributes\WhenEnabled;
use Glueful\Routing\RouteCache;
use Glueful\Routing\Router;
use Glueful\Routing\RouteSwitches;
use PHPUnit\Framework\TestCase;

/**
 * Route switches: boolean config keys that turn route groups on or off. The framework, or a
 * provider in register(), declares a switch; a routes file registers the group behind it with
 * Router::whenEnabled(). Each switch's value is resolved when the Router is built and folded into
 * the compiled route table's signature, so a table compiled with a switch on is not served once
 * it is off (the case a plain `if (config(...))` in a routes file gets wrong under ROUTE_CACHE).
 */
final class RouteSwitchesTest extends TestCase
{
    /** @var list<string> */
    private array $roots = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            self::removeTree($root);
        }
        parent::tearDown();
    }

    public function testADeclaredSwitchUsesItsDefaultUntilConfigured(): void
    {
        $switches = new RouteSwitches($this->context());
        $switches->declare('shop.on_by_default', true);
        $switches->declare('shop.off_by_default', false);

        self::assertTrue($switches->enabled('shop.on_by_default'));
        self::assertFalse($switches->enabled('shop.off_by_default'));
    }

    /** @return iterable<string, array{mixed, bool}> */
    public static function configuredValues(): iterable
    {
        yield 'bool false' => [false, false];
        yield 'bool true' => [true, true];
        yield 'env string false' => ['false', false];
        yield 'env string 0' => ['0', false];
        yield 'env string off' => ['off', false];
        yield 'env string true' => ['true', true];
        yield 'int 1' => [1, true];
        yield 'unparseable keeps the default' => ['maybe', true];
    }

    /** @dataProvider configuredValues */
    public function testAConfiguredValueWins(mixed $configured, bool $expected): void
    {
        $context = $this->context();
        $context->overrideConfig('shop.storefront', $configured);
        $switches = new RouteSwitches($context);
        $switches->declare('shop.storefront', true);

        self::assertSame($expected, $switches->enabled('shop.storefront'));
    }

    public function testAnUndeclaredSwitchIsRefused(): void
    {
        $switches = new RouteSwitches($this->context());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage("'shop.storefront' is not declared");
        $switches->enabled('shop.storefront');
    }

    public function testDeclaringAfterTheRouterWasBuiltIsRefused(): void
    {
        $switches = new RouteSwitches($this->context());
        $switches->declare('shop.storefront', true);
        $switches->freeze();

        $switches->declare('shop.storefront', true); // the same declaration again is a no-op

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('declared after the router was built');
        $switches->declare('shop.admin', true);
    }

    public function testAConflictingDefaultIsRefused(): void
    {
        $switches = new RouteSwitches($this->context());
        $switches->declare('shop.storefront', true);

        $this->expectException(\LogicException::class);
        $switches->declare('shop.storefront', false);
    }

    public function testFreezingAddsEverySwitchToTheRouteSignature(): void
    {
        $context = $this->context();
        $context->overrideConfig('shop.storefront', false);
        $switches = new RouteSwitches($context);
        $switches->declare('shop.storefront', true);
        $switches->declare('shop.admin', true);

        $switches->freeze();

        self::assertSame(
            ['route_switch:shop.admin' => '1', 'route_switch:shop.storefront' => '0'],
            $context->routeSignatureInputs()
        );
    }

    public function testTheFrameworkDeclaresItsOwnSwitches(): void
    {
        $switches = RouteSwitches::forContext($this->context());

        self::assertSame(
            [
                'resource.routes.enabled' => true,
                'resource.security.bulk_operations' => false,
                'auth.session_cookie.enabled' => false,
                'uploads.enabled' => true,
                'api.webhooks.routes.enabled' => true,
            ],
            $switches->all()
        );
    }

    public function testTheApplicationDeclaresSwitchesInConfig(): void
    {
        $context = $this->context();
        $context->overrideConfig('api.route_switches', ['reports.public_api' => false, 'reports.admin' => true]);
        $context->overrideConfig('reports.admin', 'false');
        $router = $this->router($context);

        self::assertFalse($router->routeSwitchEnabled('reports.public_api'));
        self::assertFalse($router->routeSwitchEnabled('reports.admin'), 'configured value wins over the default');
        self::assertArrayHasKey('route_switch:reports.public_api', $context->routeSignatureInputs());
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidAppSwitches(): iterable
    {
        yield 'not an array' => ['reports.public_api'];
        yield 'list entry, no default' => [['reports.public_api']];
        yield 'non-bool default' => [['reports.public_api' => 'yes']];
        yield 'redeclares a framework switch with another default' => [['uploads.enabled' => false]];
    }

    /** @dataProvider invalidAppSwitches */
    public function testAnInvalidAppSwitchFailsBootOutsideProduction(mixed $configured): void
    {
        $context = $this->context();
        $context->overrideConfig('api.route_switches', $configured);

        $this->expectException(\InvalidArgumentException::class);
        RouteSwitches::forContext($context);
    }

    public function testAnInvalidAppSwitchIsSkippedInProduction(): void
    {
        $root = sys_get_temp_dir() . '/route_switches_' . bin2hex(random_bytes(4));
        mkdir($root, 0755, true);
        $this->roots[] = $root;
        $context = new ApplicationContext($root, environment: 'production');
        $context->overrideConfig('api.route_switches', ['reports.broken' => 'yes', 'reports.ok' => true]);

        $log = ini_set('error_log', $root . '/php_errors.log');
        try {
            $switches = RouteSwitches::forContext($context);
        } finally {
            ini_set('error_log', (string) $log);
        }

        self::assertFalse($switches->isDeclared('reports.broken'));
        self::assertTrue($switches->enabled('reports.ok'));
    }

    public function testWhenEnabledRegistersTheGroupOnlyWhenTheSwitchIsOn(): void
    {
        $context = $this->context();
        $context->overrideConfig('shop.admin', false);
        $router = $this->router($context, static function (RouteSwitches $switches): void {
            $switches->declare('shop.storefront', true);
            $switches->declare('shop.admin', true);
        });

        $router->whenEnabled('shop.storefront', static function (Router $r): void {
            $r->get('/products', [RouteSwitchesTestController::class, 'index']);
        });
        $router->whenEnabled('shop.admin', static function (Router $r): void {
            $r->get('/admin/products', [RouteSwitchesTestController::class, 'index']);
        });

        self::assertSame(['/products'], array_column($router->getAllRoutes(), 'path'));
        self::assertTrue($router->routeSwitchEnabled('shop.storefront'));
        self::assertFalse($router->routeSwitchEnabled('shop.admin'));
    }

    public function testAProviderDeclaresItsSwitchInRegister(): void
    {
        $context = $this->context();
        $container = $this->container($context);
        $provider = new RouteSwitchesTestProvider($container);

        $provider->register($context);
        $router = $container->get(Router::class);

        self::assertTrue($router->routeSwitchEnabled('shop.storefront'));
    }

    /**
     * The point of the registry: a route table compiled with a switch on is rejected by a boot
     * that has it off, so the switched-off routes are not served from the cache.
     */
    public function testACachedTableCompiledWithASwitchOnIsNotServedOnceItIsOff(): void
    {
        $declare = static fn (RouteSwitches $s) => $s->declare('shop.storefront', true);
        $register = static function (Router $router): void {
            $router->whenEnabled('shop.storefront', static function (Router $r): void {
                $r->get('/products', [RouteSwitchesTestController::class, 'index']);
            });
            $router->get('/health-check', [RouteSwitchesTestController::class, 'index']);
        };

        $on = $this->context();
        $routerOn = $this->router($on, $declare);
        $register($routerOn);
        self::assertTrue((new RouteCache($on))->save($routerOn));

        $off = $this->context($on->getBasePath());
        $off->overrideConfig('shop.storefront', false);
        $routerOff = $this->router($off, $declare);
        self::assertFalse($routerOff->wasLoadedFromCache(), 'the table compiled with the switch on is rejected');
        $register($routerOff);
        self::assertSame(['/health-check'], array_column($routerOff->getAllRoutes(), 'path'));

        $onAgain = $this->context($on->getBasePath());
        $this->router($onAgain, $declare);
        self::assertNull(
            (new RouteCache($onAgain))->load(),
            'nothing was saved under "off", and the "on" table was discarded'
        );
    }

    public function testTheResourceRoutesFollowTheirSwitches(): void
    {
        $paths = function (array $config): array {
            $context = $this->context();
            foreach ($config as $key => $value) {
                $context->overrideConfig($key, $value);
            }
            $router = $this->router($context);
            (static function (Router $router, ApplicationContext $context): void {
                require dirname(__DIR__, 3) . '/routes/resource.php';
            })($router, $context);
            $paths = array_values(array_unique(array_column($router->getAllRoutes(), 'path')));
            sort($paths);

            return $paths;
        };

        self::assertSame(['/data/{table}', '/data/{table}/{uuid}'], $paths([]));
        self::assertSame([], $paths(['resource.routes.enabled' => false]));
        self::assertSame(
            ['/data/{table}', '/data/{table}/bulk', '/data/{table}/{uuid}'],
            $paths(['resource.security.bulk_operations' => true])
        );
        self::assertSame(
            [],
            $paths(['resource.routes.enabled' => false, 'resource.security.bulk_operations' => true]),
            'turning the resource routes off also removes the bulk routes'
        );
    }

    public function testTheCookieSessionRoutesFollowTheirSwitch(): void
    {
        $sessionRoutes = function (bool $enabled): array {
            $context = $this->context();
            $context->overrideConfig('auth.session_cookie.enabled', $enabled);
            $router = $this->router($context);
            (static function (Router $router): void {
                require dirname(__DIR__, 3) . '/routes/auth.php';
            })($router);

            return array_values(array_filter(
                array_column($router->getAllRoutes(), 'path'),
                static fn (string $path): bool => str_contains($path, '/session/')
            ));
        };

        self::assertSame([], $sessionRoutes(false));
        $on = $sessionRoutes(true);
        sort($on);
        self::assertSame(['/auth/session/logout', '/auth/session/refresh'], $on);
    }

    public function testTheBlobRoutesFollowTheirSwitch(): void
    {
        $blobRoutes = function (bool $enabled): int {
            $context = $this->context();
            $context->overrideConfig('uploads.enabled', $enabled);
            $router = $this->router($context);
            (static function (Router $router, ApplicationContext $context): void {
                require dirname(__DIR__, 3) . '/routes/blobs.php';
            })($router, $context);

            return count($router->getAllRoutes());
        };

        self::assertSame(0, $blobRoutes(false));
        self::assertGreaterThan(0, $blobRoutes(true));
    }

    public function testTheWebhookManagementRoutesFollowTheirSwitch(): void
    {
        $webhookRoutes = function (?bool $enabled): int {
            $context = $this->context();
            if ($enabled !== null) {
                $context->overrideConfig('api.webhooks.routes.enabled', $enabled);
            }
            $router = $this->router($context);
            (static function (Router $router): void {
                require dirname(__DIR__, 3) . '/routes/webhooks.php';
            })($router);

            return count($router->getAllRoutes());
        };

        self::assertSame(0, $webhookRoutes(false));
        self::assertSame(11, $webhookRoutes(true));
        self::assertSame(11, $webhookRoutes(null), 'on by default');
    }

    public function testWhenEnabledOnAnAttributeRoutedControllerOrAction(): void
    {
        $paths = function (array $config): array {
            $context = $this->context();
            $context->overrideConfig('api.route_switches', ['reports.public_api' => true, 'reports.export' => true]);
            foreach ($config as $key => $value) {
                $context->overrideConfig($key, $value);
            }
            $router = $this->router($context);
            $loader = new AttributeRouteLoader($router);
            $loader->processClass(RouteSwitchesTestReportController::class);
            $loader->processClass(RouteSwitchesTestAlwaysController::class);
            $paths = array_column($router->getAllRoutes(), 'path');
            sort($paths);

            return $paths;
        };

        self::assertSame(['/always', '/reports', '/reports/export'], $paths([]));
        self::assertSame(['/always'], $paths(['reports.public_api' => false]), 'class-level switch drops every action');
        self::assertSame(['/always', '/reports'], $paths(['reports.export' => false]), 'method-level switch drops one');
    }

    public function testWhenEnabledWithAnUndeclaredSwitchIsRefused(): void
    {
        $loader = new AttributeRouteLoader($this->router($this->context()));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage("'reports.public_api' is not declared");
        $loader->processClass(RouteSwitchesTestReportController::class);
    }

    public function testARouterOnABareContainerStillKnowsTheFrameworkSwitches(): void
    {
        $context = $this->context();
        $container = new Container();
        $container->load([ApplicationContext::class => new ValueDefinition(ApplicationContext::class, $context)]);
        $context->setContainer($container);

        $router = new Router($container);

        self::assertTrue($router->routeSwitchEnabled('resource.routes.enabled'));
        $this->expectException(\LogicException::class);
        $router->routeSwitchEnabled('shop.storefront');
    }

    // -----------------------------------------------------------------
    // Harness
    // -----------------------------------------------------------------

    private function context(?string $root = null): ApplicationContext
    {
        if ($root === null) {
            $root = sys_get_temp_dir() . '/route_switches_' . bin2hex(random_bytes(4));
            mkdir($root . '/routes', 0755, true);
            mkdir($root . '/storage/cache', 0755, true);
            $this->roots[] = $root;
        }

        return new ApplicationContext($root, environment: 'development');
    }

    /** A container wired like the application's: the Router factory freezes the registry first. */
    private function container(ApplicationContext $context, ?callable $declare = null): Container
    {
        $container = new Container();
        $container->load([
            ApplicationContext::class => new ValueDefinition(ApplicationContext::class, $context),
            RouteSwitches::class => new FactoryDefinition(
                RouteSwitches::class,
                static function () use ($context, $declare): RouteSwitches {
                    $switches = RouteSwitches::forContext($context);
                    if ($declare !== null) {
                        $declare($switches);
                    }

                    return $switches;
                }
            ),
            Router::class => new FactoryDefinition(
                Router::class,
                static function (Container $c): Router {
                    $c->get(RouteSwitches::class)->freeze();

                    return new Router($c);
                }
            ),
        ]);
        $context->setContainer($container);

        return $container;
    }

    private function router(ApplicationContext $context, ?callable $declare = null): Router
    {
        return $this->container($context, $declare)->get(Router::class);
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}

final class RouteSwitchesTestController
{
    public function index(): void
    {
    }
}

final class RouteSwitchesTestProvider extends ServiceProvider
{
    public function register(ApplicationContext $context): void
    {
        $this->declareRouteSwitch('shop.storefront', true);
    }
}

#[Controller(prefix: '/reports')]
#[WhenEnabled('reports.public_api')]
final class RouteSwitchesTestReportController
{
    #[Get('')]
    public function index(): void
    {
    }

    #[Get('/export')]
    #[WhenEnabled('reports.export')]
    public function export(): void
    {
    }
}

final class RouteSwitchesTestAlwaysController
{
    #[Get('/always')]
    public function index(): void
    {
    }
}
