<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Database;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Bootstrap\ConfigurationLoader;
use Glueful\Container\Container;
use Glueful\Container\Providers\CoreProvider;
use Glueful\Container\Providers\TagCollector;
use Glueful\Database\Connection;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * A Connection opens its database on the first query, not when it is constructed. Services hold a
 * Connection from the moment the application boots, so an application whose database is not set up
 * yet could not even start the command that sets it up.
 */
final class LazyConnectionTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/glueful-lazy-' . uniqid('', true);
        mkdir($this->dir . '/config', 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/config/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir . '/config');
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testNoDatabaseIsOpenedUntilTheFirstQuery(): void
    {
        $path = $this->dir . '/a.sqlite';
        $connection = new Connection($this->sqlite($path));
        $connection->getSchemaBuilder();
        $connection->getDriver();
        self::assertFalse($connection->hasActiveTransaction());

        self::assertFileDoesNotExist($path);

        $connection->getPDO();
        self::assertFileExists($path);
    }

    public function testADatabaseThatCannotBeOpenedFailsAtTheFirstQuery(): void
    {
        $connection = new Connection($this->sqlite($this->dir)); // a folder is no database

        $this->expectException(\PDOException::class);
        $connection->getPDO();
    }

    public function testSettingsWrittenBeforeTheFirstQueryAreUsed(): void
    {
        $this->writeConfig($this->dir . '/placeholder.sqlite');
        $context = $this->context();
        $connection = Connection::fromContext($context);

        // What an installer does: write the real settings, then forget the cached ones.
        $this->writeConfig($this->dir . '/real.sqlite');
        $context->forgetConfig('database');

        $connection->getPDO();
        self::assertFileExists($this->dir . '/real.sqlite');
        self::assertFileDoesNotExist($this->dir . '/placeholder.sqlite');
    }

    public function testTheContainersConnectionUsesThoseSettingsToo(): void
    {
        $this->writeConfig($this->dir . '/placeholder.sqlite');
        $context = $this->context();
        $container = new Container((new CoreProvider(new TagCollector(), $context))->defs());
        $connection = $container->get('database');

        $this->writeConfig($this->dir . '/real.sqlite');
        $context->forgetConfig('database');

        $connection->getPDO();
        self::assertFileExists($this->dir . '/real.sqlite');
        self::assertFileDoesNotExist($this->dir . '/placeholder.sqlite');
    }

    public function testAnOpenConnectionKeepsItsDatabase(): void
    {
        $this->writeConfig($this->dir . '/first.sqlite');
        $context = $this->context();
        $connection = Connection::fromContext($context);
        $connection->getPDO();

        $this->writeConfig($this->dir . '/second.sqlite');
        $context->forgetConfig('database');
        $connection->reconnect();

        self::assertFileDoesNotExist($this->dir . '/second.sqlite');
    }

    public function testSettingsGivenToTheConstructorAreNotReplaced(): void
    {
        $this->writeConfig($this->dir . '/config.sqlite');
        $context = $this->context();
        $connection = new Connection($this->sqlite($this->dir . '/given.sqlite'), $context);

        $connection->getPDO();

        self::assertFileExists($this->dir . '/given.sqlite');
        self::assertFileDoesNotExist($this->dir . '/config.sqlite');
    }

    /** Connections of one application share a handle, so a transaction on it is every one's. */
    public function testATransactionOnTheSharedHandleIsSeenBeforeTheFirstQuery(): void
    {
        $instances = new \ReflectionProperty(Connection::class, 'instances');
        $before = $instances->getValue();
        $context = $this->context();
        $connection = new Connection([
            'engine' => 'mysql',
            'mysql' => ['host' => 'nowhere.invalid', 'db' => 'x', 'user' => 'x'],
            'pooling' => ['enabled' => false],
        ], $context);
        $shared = new PDO('sqlite::memory:');
        $key = (new \ReflectionMethod(Connection::class, 'connectionKey'))->invoke($connection);

        try {
            $instances->setValue(null, [$key => $shared]);
            self::assertFalse($connection->hasActiveTransaction());
            $shared->beginTransaction();
            self::assertTrue($connection->hasActiveTransaction());
        } finally {
            $instances->setValue(null, $before);
        }
    }

    private function context(): ApplicationContext
    {
        $context = new ApplicationContext($this->dir, 'testing', [$this->dir . '/config']);
        $context->setConfigLoader(new ConfigurationLoader($this->dir, 'testing'));

        return $context;
    }

    private function writeConfig(string $path): void
    {
        file_put_contents(
            $this->dir . '/config/database.php',
            '<?php return ' . var_export($this->sqlite($path), true) . ';'
        );
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($this->dir . '/config/database.php', true);
        }
    }

    /** @return array<string, mixed> */
    private function sqlite(string $path): array
    {
        return ['engine' => 'sqlite', 'sqlite' => ['primary' => $path], 'pooling' => ['enabled' => false]];
    }
}
