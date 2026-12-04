<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Services;

use Glueful\Cache\Drivers\ArrayCacheDriver;
use Glueful\Database\Connection;
use Glueful\Migrations\Metrics\CreateApiMetricsTables;
use Glueful\Services\ApiMetricsService;
use PHPUnit\Framework\TestCase;

/**
 * flushMetrics() clears the pending queue before inserting. A failed batch insert used to be
 * caught and logged right there, so the outer handler that puts the batch back never ran and
 * the metrics were lost. A failed insert now leaves the batch pending for the next flush.
 */
final class ApiMetricsFlushRequeueTest extends TestCase
{
    public function testAFailedInsertPutsTheBatchBackInThePendingQueue(): void
    {
        $cache = new ArrayCacheDriver();
        $db = new Connection([
            'engine' => 'sqlite',
            'sqlite' => ['primary' => ':memory:'],
            'pooling' => ['enabled' => false],
        ]);
        // The real schema, minus the raw table: the batch insert fails while the daily
        // aggregates (which used to fail too, and so masked the bug) succeed.
        require_once dirname(__DIR__, 3) . '/migrations/metrics/001_CreateApiMetricsTables.php';
        (new CreateApiMetricsTables())->up($db->getSchemaBuilder());
        $db->getSchemaBuilder()->dropTableIfExists('api_metrics');
        $metric = [
            'endpoint' => '/x', 'method' => 'GET', 'response_time' => 12.5, 'status_code' => 200,
            'is_error' => false, 'timestamp' => time(), 'ip' => '127.0.0.1',
        ];
        $cache->set('api_metrics_pending', [$metric]);

        $previous = ini_set('error_log', '/dev/null');
        try {
            (new ApiMetricsService($cache, $db))->flushMetrics();
        } finally {
            ini_set('error_log', (string) $previous);
        }

        self::assertSame([$metric], $cache->get('api_metrics_pending'));
    }
}
