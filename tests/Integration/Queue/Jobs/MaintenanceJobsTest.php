<?php

declare(strict_types=1);

namespace Glueful\Tests\Integration\Queue\Jobs;

use Glueful\Application;
use Glueful\Cache\CacheFactory;
use Glueful\Cache\CacheStore;
use Glueful\Database\Connection;
use Glueful\Framework;
use Glueful\Queue\JobHandlerResolver;
use Glueful\Queue\Jobs\CacheMaintenanceJob;
use Glueful\Queue\Jobs\LogCleanupJob;
use Glueful\Tasks\CacheMaintenanceTask;
use PHPUnit\Framework\TestCase;

/**
 * LogCleanupJob and CacheMaintenanceJob built their tasks without the application context, so
 * they worked on whatever folder the worker was started from, with none of the application's
 * settings. Every test here runs from another folder than the application's.
 */
final class MaintenanceJobsTest extends TestCase
{
    private const DAY = 86400;

    private string $root;
    private string $appPath;
    private string $startedFrom;
    private Application $app;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/glueful-maintenance-' . uniqid('', true);
        $this->appPath = $this->root . '/app';
        mkdir($this->appPath . '/config', 0755, true);
        mkdir($this->appPath . '/logs', 0755, true);
        mkdir($this->root . '/elsewhere/storage/logs', 0755, true);
        mkdir($this->root . '/elsewhere/storage/cache', 0755, true);

        $this->writeConfig('app', [
            'name' => 'T',
            'version_full' => '1.0.0',
            'env' => 'testing',
            'debug' => true,
            'paths' => ['logs' => $this->appPath . '/logs/'],
        ]);
        $this->writeConfig('database', [
            'engine' => 'sqlite',
            'sqlite' => ['primary' => $this->appPath . '/test.sqlite'],
            'pooling' => ['enabled' => false],
        ]);
        $this->writeConfig('cache', [
            'enabled' => true,
            'default' => 'file',
            'stores' => ['file' => ['driver' => 'file']],
        ]);
        $this->writeConfig('logging', [
            'retention' => ['default' => 20, 'channels' => ['debug' => 5, 'auth' => 100]],
        ]);

        $this->startedFrom = (string) getcwd();
        chdir($this->root . '/elsewhere');
        $this->app = Framework::create($this->appPath)->boot(allowReboot: true);
    }

    protected function tearDown(): void
    {
        chdir($this->startedFrom);
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);

        parent::tearDown();
    }

    public function testLogCleanupDeletesTheApplicationsOldLogFiles(): void
    {
        $old = $this->file($this->appPath . '/logs/old.log', daysOld: 31);
        $recent = $this->file($this->appPath . '/logs/recent.log', daysOld: 29);
        $notOurs = $this->file($this->root . '/elsewhere/storage/logs/old.log', daysOld: 31);

        $this->runJob(LogCleanupJob::class, ['cleanupType' => 'filesystem']);

        self::assertFileDoesNotExist($old);
        self::assertFileExists($recent);
        self::assertFileExists($notOurs);
        self::assertStringContainsString('- Log files deleted: 1', $this->report('log-cleanup'));
    }

    /** @return iterable<string, array{string}> */
    public static function channelCleanups(): iterable
    {
        yield 'channel' => ['channel'];
        yield 'all' => ['all'];
    }

    /** @dataProvider channelCleanups */
    public function testLogCleanupAppliesTheConfiguredChannelRetention(string $type): void
    {
        $this->activityLogs([
            ['debug', 6], ['debug', 4],
            ['auth', 101], ['auth', 99],
            ['other', 21], ['other', 19],
        ]);

        $this->runJob(LogCleanupJob::class, ['cleanupType' => $type]);

        self::assertSame([['auth', 99], ['debug', 4], ['other', 19]], $this->remainingActivityLogs());
        self::assertStringContainsString('- Database log records deleted: 3', $this->report('log-cleanup'));
    }

    public function testLogCleanupByAgeUsesTheApplicationsDatabase(): void
    {
        $this->activityLogs([['debug', 11], ['auth', 9]]);

        $this->runJob(LogCleanupJob::class, ['cleanupType' => 'database', 'options' => ['retention_days' => 10]]);

        self::assertSame([['auth', 9]], $this->remainingActivityLogs());
    }

    /** @return iterable<string, array{string}> */
    public static function databaseCleanups(): iterable
    {
        yield 'database' => ['database'];
        yield from self::channelCleanups();
    }

    /**
     * Database logging is off by default and its table is created by the first record.
     *
     * @dataProvider databaseCleanups
     */
    public function testLogCleanupHasNothingToReportWhenNothingWasLoggedToTheDatabase(string $type): void
    {
        $this->runJob(LogCleanupJob::class, ['cleanupType' => $type]);

        $report = $this->report('log-cleanup');
        self::assertStringContainsString('- Database log records deleted: 0', $report);
        self::assertStringNotContainsString('Errors', $report);
    }

    public function testLogCleanupRefusesAnUnknownType(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->runJob(LogCleanupJob::class, ['cleanupType' => 'everything']);
    }

    /** @return iterable<string, array{string}> */
    public static function cacheOperations(): iterable
    {
        foreach (['clearExpiredKeys', 'optimizeCache', 'fullCleanup'] as $operation) {
            yield $operation => [$operation];
        }
    }

    /**
     * The task looked for an `expires_at` the file driver never writes, so it took every entry
     * for a broken one and emptied the folder, with the compiled files the framework keeps there.
     *
     * @dataProvider cacheOperations
     */
    public function testCacheMaintenanceRemovesOnlyExpiredEntries(string $operation): void
    {
        $cache = $this->fileCache();
        $cache->set('forever', 'a');
        $cache->set('live', 'b', 3600);
        $cache->set('over', 'c', 3600);
        $cache->expire('over', -10);
        $dir = $this->appPath . '/storage/cache';
        foreach ((array) glob($dir . '/*') as $file) {
            touch((string) $file, time() - 2 * self::DAY);
        }
        $routes = $this->file($dir . '/routes_prod.php', daysOld: 2);
        $container = $this->file($dir . '/container/CompiledContainer.php', daysOld: 2);

        $this->runJob(CacheMaintenanceJob::class, ['operation' => $operation]);

        self::assertSame('a', $cache->get('forever'));
        self::assertSame('b', $cache->get('live'));
        self::assertFileDoesNotExist($dir . '/' . md5('over') . '.cache');
        self::assertFileDoesNotExist($dir . '/' . md5('over') . '.meta');
        self::assertFileExists($routes);
        self::assertFileExists($container);

        $report = $this->report('cache-maintenance');
        self::assertSame(1, substr_count($report, 'Cache maintenance completed'));
        self::assertStringContainsString('- Expired keys removed: 1', $report);
        self::assertStringNotContainsString('Errors', $report);
    }

    public function testCacheMaintenanceCleansTheConfiguredCacheFolder(): void
    {
        $this->writeConfig('cache', [
            'enabled' => true,
            'default' => 'file',
            'stores' => ['file' => ['driver' => 'file', 'path' => $this->root . '/shared-cache']],
        ]);
        $this->app = Framework::create($this->appPath)->boot(allowReboot: true);
        $this->fileCache()->set('over', 'c', 3600);
        $this->fileCache()->expire('over', -10);
        self::assertFileExists($this->root . '/shared-cache/' . md5('over') . '.meta');

        $stats = (new CacheMaintenanceTask($this->app->getContext()))->handle();

        self::assertSame([], $stats['errors']);
        self::assertSame(1, $stats['expired_keys_removed']);
        self::assertFileDoesNotExist($this->root . '/shared-cache/' . md5('over') . '.meta');
    }

    public function testCacheMaintenanceRefusesAnUnknownOperation(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->runJob(CacheMaintenanceJob::class, ['operation' => 'everything']);
    }

    /**
     * @param class-string $job
     * @param array<string, mixed> $data
     */
    private function runJob(string $job, array $data): void
    {
        JobHandlerResolver::resolve($job, $data, $this->app->getContext())->handle();
    }

    private function report(string $name): string
    {
        return (string) @file_get_contents($this->appPath . '/storage/logs/' . $name . '.log');
    }

    private function file(string $path, int $daysOld): string
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, 'x');
        touch($path, time() - $daysOld * self::DAY);

        return $path;
    }

    /** @return CacheStore<mixed> */
    private function fileCache(): CacheStore
    {
        return CacheFactory::create('file', $this->app->getContext());
    }

    /** @param list<array{string, int}> $records Channel and age in days */
    private function activityLogs(array $records): void
    {
        $this->db()->getPDO()->exec(
            'CREATE TABLE activity_logs (id INTEGER PRIMARY KEY, channel TEXT, age INTEGER, created_at TEXT)'
        );
        foreach ($records as [$channel, $age]) {
            $this->db()->table('activity_logs')->insert([
                'channel' => $channel,
                'age' => $age,
                'created_at' => date('Y-m-d H:i:s', time() - $age * self::DAY),
            ]);
        }
    }

    /** @return list<array{string, int}> */
    private function remainingActivityLogs(): array
    {
        $rows = $this->db()->table('activity_logs')->select(['channel', 'age'])->orderBy('channel')->get();

        return array_map(static fn(array $row): array => [(string) $row['channel'], (int) $row['age']], $rows);
    }

    private function db(): Connection
    {
        return $this->app->getContainer()->get(Connection::class);
    }

    /** @param array<string, mixed> $config */
    private function writeConfig(string $name, array $config): void
    {
        file_put_contents(
            $this->appPath . '/config/' . $name . '.php',
            "<?php\nreturn " . var_export($config, true) . ";\n"
        );
    }
}
