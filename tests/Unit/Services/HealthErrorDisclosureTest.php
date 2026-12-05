<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Services;

use Glueful\Cache\CacheStore;
use Glueful\Database\Connection;
use Glueful\Services\HealthService;
use PHPUnit\Framework\TestCase;

/**
 * The public health endpoints returned "_debug_env"/"_debug_config" blocks (DB host and name,
 * the server's base path) whenever the migrations table was missing, and the raw exception
 * text of a failed database or cache check, whatever app.debug was set to.
 */
final class HealthErrorDisclosureTest extends TestCase
{
    protected function setUp(): void
    {
        (new \ReflectionProperty(HealthService::class, 'healthCache'))->setValue(null, []);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(HealthService::class, 'healthCache'))->setValue(null, []);
    }

    public function testAMissingMigrationsTableReportsNoEnvironmentDetails(): void
    {
        $connection = new Connection([
            'engine' => 'sqlite',
            'sqlite' => ['primary' => ':memory:'],
            'pooling' => ['enabled' => false],
        ]);
        $service = new HealthService($this->createMock(CacheStore::class), $connection);

        $result = $this->check($service, 'performDatabaseCheck');

        self::assertSame('warning', $result['status']);
        self::assertArrayNotHasKey('_debug_env', $result);
        self::assertArrayNotHasKey('_debug_config', $result);
    }

    public function testAFailedCheckDoesNotExposeTheExceptionText(): void
    {
        $cache = $this->createMock(CacheStore::class);
        $cache->method('set')->willThrowException(
            new \RuntimeException('connect to redis://admin:s3cret@10.0.0.5:6379 failed')
        );
        $service = new HealthService($cache, $this->createMock(Connection::class));

        $result = $this->check($service, 'performCacheCheck');

        self::assertSame('error', $result['status']);
        self::assertSame('Cache error', $result['message']);
    }

    /**
     * @return array<string, mixed>
     */
    private function check(HealthService $service, string $check): array
    {
        return (new \ReflectionMethod($service, $check))->invoke($service);
    }
}
