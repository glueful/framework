<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Routing;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Container\Container;
use Glueful\Container\Definition\ValueDefinition;
use Glueful\Routing\RouteCache;
use PHPUnit\Framework\TestCase;

/**
 * The compiled route table's signature covers the framework's own route and config files, which
 * live at the package root (`routes/`, `config/`), not under `src/`. A framework upgrade that
 * changes one of them must invalidate a table compiled before it.
 */
final class RouteCacheSourceFilesTest extends TestCase
{
    /** @var list<string> */
    private array $roots = [];

    protected function tearDown(): void
    {
        unset($_ENV['ROUTE_CACHE_CONFIG_WHITELIST']);
        foreach ($this->roots as $root) {
            @rmdir($root . '/storage/cache');
            @rmdir($root . '/storage');
            @rmdir($root . '/routes');
            @rmdir($root);
        }
        parent::tearDown();
    }

    public function testTheFrameworksRouteFilesAreSources(): void
    {
        $files = $this->cache()->getSourceFiles();

        foreach (['auth.php', 'health.php', 'webhooks.php'] as $name) {
            self::assertContains(self::packageRoot() . '/routes/' . $name, $files);
        }
    }

    public function testTheFrameworksConfigFilesAreSources(): void
    {
        $files = $this->cache()->getSourceFiles();

        self::assertContains(self::packageRoot() . '/config/api.php', $files);
        self::assertContains(self::packageRoot() . '/config/app.php', $files);
    }

    public function testAConfigWhitelistNamesTheFrameworksCopyToo(): void
    {
        $_ENV['ROUTE_CACHE_CONFIG_WHITELIST'] = 'api.php';

        $cache = $this->cache();
        $files = $cache->getSourceFiles();

        self::assertContains(self::packageRoot() . '/config/api.php', $files);
        self::assertNotContains(self::packageRoot() . '/config/app.php', $files);
    }

    public function testEverySourceDirectoryTheSignatureNamesExists(): void
    {
        // A wrong directory is silent: glob() returns nothing and the files drop out of the signature.
        $dirs = [];
        foreach ($this->cache()->getSourceFiles() as $file) {
            if (str_starts_with($file, self::packageRoot() . '/')) {
                $dirs[dirname($file)] = true;
            }
        }

        self::assertArrayHasKey(self::packageRoot() . '/routes', $dirs);
        self::assertArrayHasKey(self::packageRoot() . '/config', $dirs);
        self::assertArrayHasKey(self::packageRoot() . '/src/Controllers', $dirs);
        foreach (array_keys($dirs) as $dir) {
            self::assertDirectoryExists($dir);
        }
    }

    private static function packageRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    private function cache(): RouteCache
    {
        $root = sys_get_temp_dir() . '/route_sources_' . bin2hex(random_bytes(4));
        mkdir($root . '/routes', 0755, true);
        mkdir($root . '/storage/cache', 0755, true);
        $this->roots[] = $root;

        $context = new ApplicationContext($root, environment: 'development');
        $container = new Container();
        $container->load([ApplicationContext::class => new ValueDefinition(ApplicationContext::class, $context)]);
        $context->setContainer($container);

        return new RouteCache($context);
    }
}
