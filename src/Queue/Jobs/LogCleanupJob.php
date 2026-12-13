<?php

declare(strict_types=1);

namespace Glueful\Queue\Jobs;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Queue\Job;
use Glueful\Tasks\LogCleanupTask;
use Glueful\Logging\LogManager;
use Throwable;

/**
 * Log Cleanup Queue Job
 *
 * Queue wrapper for log cleanup operations. Provides reliable execution
 * with retry mechanisms, monitoring, and error handling for log management.
 *
 * Supported Cleanup Types:
 * - filesystem: Clean file system log files
 * - database: Clean database log records (simple age-based)
 * - channel: Clean database logs using channel-specific retention
 * - all: Complete log cleanup (filesystem + channel-based database)
 *
 * Usage:
 * ```php
 * // Queue filesystem log cleanup
 * app(\Glueful\Queue\QueueManager::class)->push(
 *     LogCleanupJob::class,
 *     ['cleanupType' => 'filesystem', 'options' => ['retention_days' => 30]],
 *     'maintenance'
 * );
 *
 * // Queue database log cleanup with channel retention
 * app(\Glueful\Queue\QueueManager::class)->push(
 *     LogCleanupJob::class,
 *     ['cleanupType' => 'channel'],
 *     'maintenance'
 * );
 *
 * // Queue full log cleanup
 * app(\Glueful\Queue\QueueManager::class)->push(
 *     LogCleanupJob::class,
 *     ['cleanupType' => 'all', 'options' => ['retention_days' => 30]],
 *     'maintenance'
 * );
 * ```
 */
class LogCleanupJob extends Job
{
    use ResolvesJobLogger;

    public function __construct(array $data = [], ?ApplicationContext $context = null)
    {
        parent::__construct($data, $context);

        // Set job configuration
        $this->queue = 'maintenance';
    }

    /**
     * Execute the log cleanup job
     *
     * @throws \InvalidArgumentException If cleanup type is not supported
     */
    public function handle(): void
    {
        $data = $this->getData();
        $cleanupType = $data['cleanupType'] ?? 'all';
        $options = $data['options'] ?? [];

        if (!in_array($cleanupType, ['filesystem', 'database', 'channel', 'all'], true)) {
            throw new \InvalidArgumentException("Unknown cleanup type: {$cleanupType}");
        }

        $task = new LogCleanupTask($this->context);
        $retentionDays = (int) ($options['retention_days'] ?? 30);

        if ($cleanupType === 'filesystem' || $cleanupType === 'all') {
            $task->cleanFileSystemLogs($retentionDays);
        }
        if ($cleanupType === 'database') {
            $task->cleanDatabaseLogs($retentionDays);
        }
        if ($cleanupType === 'channel' || $cleanupType === 'all') {
            $task->cleanDatabaseLogsByChannel();
        }
        $task->logResults();

        $logger = $this->jobLogger();
        $logger->info('Log cleanup completed', ['cleanup_type' => $cleanupType] + $task->getStats());
    }


    /**
     * Handle job failure
     */
    #[\Override]
    public function failed(Throwable $exception): void
    {
        $data = $this->getData();
        $cleanupType = $data['cleanupType'] ?? 'all';
        $options = $data['options'] ?? [];

        $logger = $this->jobLogger();
        $logger->error('Log cleanup job failed', [
            'cleanup_type' => $cleanupType,
            'options' => $options,
            'error' => $exception->getMessage()
        ]);
    }
}
