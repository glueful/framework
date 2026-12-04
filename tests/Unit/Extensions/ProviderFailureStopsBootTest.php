<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Extensions;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\ExtensionManager;
use Glueful\Extensions\ServiceProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * A provider that fails to register or boot stops the app in every environment. In production
 * the failure used to be logged and skipped, and the framework swallowed the rethrow elsewhere,
 * so every later provider silently went unbooted (missing routes, menus, listeners).
 */
final class ProviderFailureStopsBootTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/glueful-ext-failure-' . uniqid('', true);
        mkdir($this->base . '/bootstrap/cache', 0755, true);
        FailingBootProvider::$failIn = '';
        FailingBootProvider::$booted = false;
        LaterProvider::$booted = false;
    }

    protected function tearDown(): void
    {
        @unlink($this->base . '/bootstrap/cache/extensions.php');
        @rmdir($this->base . '/bootstrap/cache');
        @rmdir($this->base . '/bootstrap');
        @rmdir($this->base);
    }

    public function testABootFailureInProductionStopsTheBootAndNamesTheProvider(): void
    {
        FailingBootProvider::$failIn = 'boot';
        $manager = $this->manager('production');
        $manager->discover();

        try {
            $manager->boot();
            self::fail('a provider boot failure must propagate');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString(FailingBootProvider::class, $e->getMessage());
            self::assertStringContainsString('boot()', $e->getMessage());
            self::assertInstanceOf(\RuntimeException::class, $e->getPrevious());
            self::assertSame('boot boom', $e->getPrevious()->getMessage());
        }
        self::assertFalse(LaterProvider::$booted, 'the boot stops at the failing provider');
    }

    public function testARegisterFailureInProductionStopsTheBoot(): void
    {
        FailingBootProvider::$failIn = 'register';
        $manager = $this->manager('production');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(FailingBootProvider::class . ' failed during register()');
        $manager->discover();
    }

    public function testHealthyProvidersStillBoot(): void
    {
        $manager = $this->manager('production');
        $manager->discover();
        $manager->boot();

        self::assertTrue(FailingBootProvider::$booted);
        self::assertTrue(LaterProvider::$booted);
    }

    private function manager(string $environment): ExtensionManager
    {
        file_put_contents(
            $this->base . '/bootstrap/cache/extensions.php',
            "<?php\nreturn " . var_export([FailingBootProvider::class, LaterProvider::class], true) . ";\n",
        );
        $context = new ApplicationContext($this->base, $environment);
        $container = new class ($context) implements ContainerInterface {
            public function __construct(private readonly ApplicationContext $context)
            {
            }

            public function get(string $id): mixed
            {
                if ($id === ApplicationContext::class) {
                    return $this->context;
                }
                throw new \LogicException("unexpected service {$id}");
            }

            public function has(string $id): bool
            {
                return $id === ApplicationContext::class;
            }
        };

        return new ExtensionManager($container);
    }
}

final class FailingBootProvider extends ServiceProvider
{
    public static string $failIn = '';
    public static bool $booted = false;

    public function register(ApplicationContext $context): void
    {
        if (self::$failIn === 'register') {
            throw new \RuntimeException('register boom');
        }
    }

    public function boot(ApplicationContext $context): void
    {
        if (self::$failIn === 'boot') {
            throw new \RuntimeException('boot boom');
        }
        self::$booted = true;
    }
}

final class LaterProvider extends ServiceProvider
{
    public static bool $booted = false;

    public function boot(ApplicationContext $context): void
    {
        self::$booted = true;
    }
}
