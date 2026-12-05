<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Bootstrap;

use Glueful\Database\Connection;
use Glueful\Database\Execution\QueryExecutor;
use Glueful\Framework;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A second boot in one process (test suites, an app rebooting with other config) loaded no route
 * files: they were latched once per process, so the new router had no routes. Query hooks stay
 * until resetStatics() is called, since an earlier app may still be in use.
 */
final class RepeatedBootTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        Connection::clearTableHooks();
        QueryExecutor::clearQueryInterceptors();
        foreach ($this->paths as $path) {
            exec('rm -rf ' . escapeshellarg($path));
        }
    }

    public function testASecondBootRegistersRoutesAgain(): void
    {
        $first = Framework::create($this->appPath())->boot(allowReboot: true);
        self::assertNotSame(404, $first->handle(Request::create('/health'))->getStatusCode());

        $second = Framework::create($this->appPath())->boot(allowReboot: true);

        self::assertNotSame(404, $second->handle(Request::create('/health'))->getStatusCode());
    }

    public function testASecondBootKeepsQueryHooksAnEarlierAppMayStillUse(): void
    {
        Framework::create($this->appPath())->boot(allowReboot: true);
        // What an extension's boot() registers, bound to that boot's services.
        Connection::addTableHook(static function (): void {
        });

        Framework::create($this->appPath())->boot(allowReboot: true);

        self::assertCount(1, (new \ReflectionProperty(Connection::class, 'tableHooks'))->getValue());
    }

    public function testResetStaticsClearsTheQueryHooksForTheNextBoot(): void
    {
        Connection::addTableHook(static function (): void {
        });
        QueryExecutor::addQueryInterceptorCallback(static function (): void {
        });

        Framework::resetStatics();

        self::assertSame([], (new \ReflectionProperty(Connection::class, 'tableHooks'))->getValue());
        self::assertSame([], (new \ReflectionProperty(QueryExecutor::class, 'interceptors'))->getValue());
    }

    private function appPath(): string
    {
        $path = sys_get_temp_dir() . '/glueful-reboot-' . uniqid('', true);
        mkdir($path . '/config', 0755, true);
        file_put_contents($path . '/config/app.php', "<?php return ['name' => 'T', 'env' => 'testing', 'debug' => false, 'key' => str_repeat('k', 32)];");
        file_put_contents($path . '/config/database.php', "<?php return ['engine' => 'sqlite', 'sqlite' => ['primary' => ':memory:'], 'pooling' => ['enabled' => false]];");
        file_put_contents($path . '/config/cache.php', "<?php return ['enabled' => true, 'default' => 'array', 'stores' => ['array' => ['driver' => 'array']]];");
        $this->paths[] = $path;

        return $path;
    }
}
