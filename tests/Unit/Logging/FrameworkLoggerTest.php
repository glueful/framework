<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Logging;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Logging\ErrorLogLogger;
use Glueful\Logging\FrameworkLogger;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class FrameworkLoggerTest extends TestCase
{
    private string $logFile = '';
    private string $previousErrorLog = '';

    protected function setUp(): void
    {
        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'fwlog-');
        $this->previousErrorLog = (string) ini_get('error_log');
        ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousErrorLog);
        @unlink($this->logFile);
    }

    public function testItReturnsTheContainersLogger(): void
    {
        $logger = new NullLogger();

        self::assertSame($logger, FrameworkLogger::for($this->contextWith($logger)));
    }

    public function testItFallsBackToErrorLogWithoutAContext(): void
    {
        self::assertInstanceOf(ErrorLogLogger::class, FrameworkLogger::for(null));
    }

    public function testItFallsBackWhenTheLoggerCannotBeBuilt(): void
    {
        $context = $this->contextWith(new \RuntimeException('logger boom'));

        self::assertInstanceOf(ErrorLogLogger::class, FrameworkLogger::for($context));
    }

    public function testTheFallbackWritesLevelMessageAndContext(): void
    {
        (new ErrorLogLogger())->warning('Cache delete failed for {key}', [
            'key' => 'users:1',
            'error' => new \RuntimeException('timeout'),
        ]);

        $written = (string) file_get_contents($this->logFile);
        self::assertStringContainsString('[glueful.warning] Cache delete failed for users:1', $written);
        self::assertStringContainsString('"error":"timeout"', $written);
    }

    private function contextWith(LoggerInterface|\Throwable $logger): ApplicationContext
    {
        $context = ApplicationContext::forTesting(dirname(__DIR__, 3));
        $context->setContainer(new class ($logger) implements ContainerInterface {
            public function __construct(private readonly LoggerInterface|\Throwable $logger)
            {
            }

            public function get(string $id): mixed
            {
                if ($this->logger instanceof \Throwable) {
                    throw $this->logger;
                }

                return $this->logger;
            }

            public function has(string $id): bool
            {
                return $id === LoggerInterface::class;
            }
        });

        return $context;
    }
}
