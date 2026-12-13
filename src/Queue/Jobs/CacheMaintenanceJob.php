<?php

declare(strict_types=1);

namespace Glueful\Queue\Jobs;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Queue\Job;
use Glueful\Tasks\CacheMaintenanceTask;
use Glueful\Logging\LogManager;
use Throwable;

/**
 * Cache Maintenance Queue Job
 *
 * Queue wrapper for cache maintenance tasks. Provides reliable execution
 * with retry mechanisms, monitoring, and error handling for cache cleanup operations.
 *
 * Runs the whole of CacheMaintenanceTask: deletes the file cache's expired entries and nothing
 * else in its folder. The operations `clearExpiredKeys`, `optimizeCache` and `fullCleanup` are
 * accepted and all do the same.
 *
 * Usage:
 * ```php
 * app($context, \Glueful\Queue\QueueManager::class)->push(
 *     CacheMaintenanceJob::class,
 *     ['operation' => 'fullCleanup'],
 *     'maintenance'
 * );
 * ```
 */
class CacheMaintenanceJob extends Job
{
    use ResolvesJobLogger;

    public function __construct(array $data = [], ?ApplicationContext $context = null)
    {
        parent::__construct($data, $context);

        // Set job configuration
        $this->queue = 'maintenance';
    }

    /**
     * Execute the cache maintenance job
     *
     * @throws \InvalidArgumentException If operation is not supported
     */
    public function handle(): void
    {
        $data = $this->getData();
        $operation = $data['operation'] ?? 'clearExpiredKeys';

        if (!in_array($operation, ['clearExpiredKeys', 'optimizeCache', 'fullCleanup'], true)) {
            throw new \InvalidArgumentException("Unknown operation: {$operation}");
        }

        $result = (new CacheMaintenanceTask($this->context))->handle();

        $logger = $this->jobLogger();
        $logger->info('Cache maintenance job completed', [
            'operation' => $operation,
            'result' => $result
        ]);
    }


    /**
     * Handle job failure
     */
    #[\Override]
    public function failed(Throwable $exception): void
    {
        $data = $this->getData();
        $operation = $data['operation'] ?? 'clearExpiredKeys';
        $options = $data['options'] ?? [];

        $logger = $this->jobLogger();
        $logger->error('Cache maintenance job failed', [
            'operation' => $operation,
            'options' => $options,
            'error' => $exception->getMessage()
        ]);
    }
}
