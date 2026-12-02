<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Logging;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Bootstrap\ConfigurationLoader;
use Glueful\Container\Container;
use Glueful\Container\Providers\CoreProvider;
use Glueful\Container\Providers\TagCollector;
use Glueful\Logging\LogManager;
use Glueful\Logging\LogRotation;
use PHPUnit\Framework\TestCase;

/** Every log file rotates by logging.rotation.strategy and is pruned after logging.rotation.days. */
final class LogRotationTest extends TestCase
{
    private string $base;
    private string $cwd;
    /** @var array{env: mixed, server: mixed, getenv: string|false} */
    private array $appEnv;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/log_rotation_' . uniqid();
        mkdir($this->base . '/config', 0755, true);
        file_put_contents($this->base . '/config/app.php', "<?php return ['env' => 'testing'];");
        $this->cwd = (string) getcwd();
        $this->appEnv = [
            'env' => $_ENV['APP_ENV'] ?? null,
            'server' => $_SERVER['APP_ENV'] ?? null,
            'getenv' => getenv('APP_ENV'),
        ];
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        LogManager::setDefaultContext(null);
        $this->restoreAppEnv();
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    public function testStrategyAndDaysAreNormalized(): void
    {
        self::assertSame('monthly', LogRotation::of('Monthly', 30)->strategy);
        self::assertSame('daily', LogRotation::of('weekly', 30)->strategy);
        self::assertSame('daily', LogRotation::of('size', 30)->strategy);
        self::assertSame('daily', LogRotation::of(null, 30)->strategy);
        self::assertSame(14, LogRotation::of('daily', '14')->days);
        self::assertSame(30, LogRotation::of('daily', -1)->days);
        self::assertSame(30, LogRotation::of('daily', 'lots')->days);
    }

    public function testFilesKeptCoverTheConfiguredDays(): void
    {
        self::assertSame(30, LogRotation::of('daily', 30)->maxFiles());
        self::assertSame(0, LogRotation::of('daily', 0)->maxFiles());
        // 30 days reaches back into last month: this month's file plus the previous one.
        self::assertSame(2, LogRotation::of('monthly', 30)->maxFiles());
        self::assertSame(4, LogRotation::of('monthly', 90)->maxFiles());
    }

    public function testTheStrategySettingIsRead(): void
    {
        $this->writeLoggingConfig("'rotation' => ['days' => 30, 'strategy' => 'monthly']");
        $logger = new LogManager('', 30, 'app', $this->context());
        $logger->info('monthly-entry');

        self::assertFileExists($this->base . '/storage/logs/app-' . date('Y-m') . '.log');
        self::assertFileDoesNotExist($this->base . '/storage/logs/app-' . date('Y-m-d') . '.log');
    }

    public function testConfigureRotationReplacesTheFileHandlers(): void
    {
        $this->writeLoggingConfig("'rotation' => ['days' => 30, 'strategy' => 'daily']");
        $logger = new LogManager('', 30, 'app', $this->context());
        $logger->configureRotation('monthly');
        $logger->info('after-reconfigure');

        $written = (string) file_get_contents($this->base . '/storage/logs/app-' . date('Y-m') . '.log');
        self::assertStringContainsString('after-reconfigure', $written);
    }

    /** The 1 Dec 2026 case: framework.log, where exceptions go, grew forever. */
    public function testTheFrameworkChannelRotatesAndPrunes(): void
    {
        $this->writeLoggingConfig(
            "'rotation' => ['days' => 30, 'strategy' => 'daily'],"
            . " 'framework' => ['enabled' => true, 'level' => 'info', 'channel' => 'framework'],"
            . " 'channels' => ['framework' => ['driver' => 'daily', 'path' => 'storage/logs/framework.log',"
            . " 'days' => 2]]"
        );
        mkdir($this->base . '/storage/logs', 0755, true);
        $dated = fn (int $daysAgo): string => $this->base . '/storage/logs/framework-'
            . date('Y-m-d', strtotime("-{$daysAgo} days")) . '.log';
        foreach ([10, 11, 12] as $daysAgo) {
            file_put_contents($dated($daysAgo), "old\n");
        }

        $logger = $this->frameworkLogger();
        $logger->error('framework-entry');
        $logger->close(); // Monolog prunes when the handler closes (end of request)

        $today = $this->base . '/storage/logs/framework-' . date('Y-m-d') . '.log';
        self::assertStringContainsString('framework-entry', (string) file_get_contents($today));
        self::assertFileDoesNotExist($this->base . '/storage/logs/framework.log');
        // Monolog keeps the newest `days` files: today's and the -10 one.
        self::assertFileExists($dated(10));
        self::assertFileDoesNotExist($dated(11));
        self::assertFileDoesNotExist($dated(12));
    }

    public function testASingleDriverKeepsOneFile(): void
    {
        $this->writeLoggingConfig(
            "'framework' => ['enabled' => true, 'level' => 'info'],"
            . " 'channels' => ['framework' => ['driver' => 'single', 'path' => 'storage/logs/framework.log']]"
        );
        mkdir($this->base . '/storage/logs', 0755, true);

        $this->frameworkLogger()->error('single-entry');

        self::assertStringContainsString(
            'single-entry',
            (string) file_get_contents($this->base . '/storage/logs/framework.log')
        );
    }

    private function frameworkLogger(): \Monolog\Logger
    {
        // The factory returns a NullLogger under APP_ENV=testing.
        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'local';
        putenv('APP_ENV=local');

        $provider = new CoreProvider(new TagCollector(), $this->context());
        $logger = (new Container($provider->defs()))->get('logger');
        self::assertInstanceOf(\Monolog\Logger::class, $logger);

        return $logger;
    }

    private function restoreAppEnv(): void
    {
        if ($this->appEnv['env'] === null) {
            unset($_ENV['APP_ENV']);
        } else {
            $_ENV['APP_ENV'] = $this->appEnv['env'];
        }
        if ($this->appEnv['server'] === null) {
            unset($_SERVER['APP_ENV']);
        } else {
            $_SERVER['APP_ENV'] = $this->appEnv['server'];
        }
        putenv($this->appEnv['getenv'] === false ? 'APP_ENV' : 'APP_ENV=' . $this->appEnv['getenv']);
    }

    private function writeLoggingConfig(string $entries): void
    {
        file_put_contents(
            $this->base . '/config/logging.php',
            "<?php return ['paths' => ['log_directory' => 'storage/logs/'],"
            . " 'application' => ['log_to_file' => true, 'log_to_db' => false, 'level' => 'debug'], {$entries}];"
        );
    }

    private function context(): ApplicationContext
    {
        $context = new ApplicationContext(basePath: $this->base, environment: 'testing');
        $context->setConfigLoader(new ConfigurationLoader($this->base, 'testing', $this->base . '/config'));

        return $context;
    }
}
