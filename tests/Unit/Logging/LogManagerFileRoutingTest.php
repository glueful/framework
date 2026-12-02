<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Logging;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Bootstrap\ConfigurationLoader;
use Glueful\Logging\LogManager;
use PHPUnit\Framework\TestCase;

/** Each record is written to exactly one file: debug.log, app.log (INFO–WARNING) or error.log. */
final class LogManagerFileRoutingTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/log_routing_' . uniqid();
        mkdir($this->base . '/config', 0755, true);
        file_put_contents($this->base . '/config/app.php', "<?php return ['env' => 'testing'];");
        file_put_contents(
            $this->base . '/config/logging.php',
            "<?php return ['paths' => ['log_directory' => 'storage/logs/'],"
            . " 'application' => ['log_to_file' => true, 'log_to_db' => false, 'level' => 'debug']];"
        );
    }

    protected function tearDown(): void
    {
        LogManager::setDefaultContext(null);
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    /** The 1 Dec 2026 case: app.log stopped errors, so error.log was never written. */
    public function testEachLevelGoesToItsOwnFile(): void
    {
        $logger = $this->logger();
        $logger->debug('debug-msg');
        $logger->info('info-msg');
        $logger->warning('warning-msg');
        $logger->error('error-msg');
        $logger->critical('critical-msg');

        $debug = $this->read('debug');
        $app = $this->read('app');
        $error = $this->read('error');

        self::assertStringContainsString('debug-msg', $debug);
        self::assertStringContainsString('info-msg', $app);
        self::assertStringContainsString('warning-msg', $app);
        self::assertStringContainsString('error-msg', $error);
        self::assertStringContainsString('critical-msg', $error);

        self::assertStringNotContainsString('error-msg', $app);
        self::assertStringNotContainsString('info-msg', $debug);
        self::assertStringNotContainsString('warning-msg', $error);
    }

    public function testRoutingSurvivesConfigureRotation(): void
    {
        $logger = $this->logger();
        $logger->configureRotation('monthly');
        $logger->info('info-msg');
        $logger->error('error-msg');

        $month = date('Y-m');
        $app = (string) file_get_contents($this->base . "/storage/logs/app-{$month}.log");
        $error = (string) file_get_contents($this->base . "/storage/logs/error-{$month}.log");

        self::assertStringContainsString('info-msg', $app);
        self::assertStringNotContainsString('error-msg', $app);
        self::assertStringContainsString('error-msg', $error);
    }

    private function read(string $name): string
    {
        $path = $this->base . '/storage/logs/' . $name . '-' . date('Y-m-d') . '.log';

        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    private function logger(): LogManager
    {
        $context = new ApplicationContext(basePath: $this->base, environment: 'testing');
        $context->setConfigLoader(new ConfigurationLoader($this->base, 'testing', $this->base . '/config'));

        return new LogManager('', 30, 'app', $context);
    }
}
