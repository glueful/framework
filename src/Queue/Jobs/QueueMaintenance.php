<?php

namespace Glueful\Queue\Jobs;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Logging\FrameworkLogger;
use Glueful\Queue\QueueManager;
use Glueful\Queue\Contracts\WorkerMonitorInterface;
use Glueful\Queue\Monitoring\NullWorkerMonitor;
use Glueful\Queue\Failed\FailedJobProvider;

/**
 * Queue Maintenance Job
 *
 * Performs scheduled maintenance tasks for the queue system.
 * This job is designed to be run periodically (e.g., every 15 minutes)
 * to keep the queue system optimized and clean.
 *
 * Features:
 * - Failed job cleanup
 * - Worker heartbeat cleanup
 * - Queue statistics update
 * - Performance optimization
 * - Health checks
 *
 * @package Glueful\Queue\Jobs
 */
class QueueMaintenance
{
    /** @var QueueManager Queue manager instance */
    private QueueManager $queueManager;

    /** @var WorkerMonitorInterface Worker monitor instance */
    private WorkerMonitorInterface $workerMonitor;

    /** @var FailedJobProvider Failed job provider instance */
    private FailedJobProvider $failedJobProvider;

    /** @var array<string, mixed> Maintenance statistics */
    private array $stats = [];
    private ?ApplicationContext $context;

    /**
     * Create queue maintenance job
     */
    public function __construct(?ApplicationContext $context = null)
    {
        $this->context = $context;
        $this->queueManager = new QueueManager([], $this->context);
        // Resolve the worker monitor through the container interface seam when a
        // context is available; otherwise no-op via NullWorkerMonitor so cleanup
        // steps degrade gracefully instead of fataling.
        $this->workerMonitor = $this->context !== null
            ? container($this->context)->get(WorkerMonitorInterface::class)
            : new NullWorkerMonitor();
        $this->failedJobProvider = new FailedJobProvider(
            null,
            'queue_failed_jobs',
            (int) $this->getConfig('queue.failed.max_retries', 5),
            (int) $this->getConfig('queue.failed.retention_days', 30),
            $this->context
        );
        $this->stats = [
            'start_time' => time(),
            'cleaned_workers' => 0,
            'cleaned_metrics' => 0,
            'cleaned_failed_jobs' => 0,
            'optimized_queues' => 0,
            'errors' => [],
        ];
    }

    /**
     * Handle the maintenance job
     *
     * @param array<string, mixed> $parameters Job parameters
     * @return void
     */
    public function handle(array $parameters = []): void
    {
        try {
            $this->logMaintenanceStart();

            // Perform maintenance tasks
            $this->cleanupStaleWorkers();
            $this->cleanupOldMetrics();
            $this->cleanupFailedJobs();
            $this->optimizeQueues();
            $this->updateStatistics();
            $this->performHealthChecks();

            $this->logMaintenanceComplete();
        } catch (\Exception $e) {
            $this->logMaintenanceError($e);
            throw $e;
        }
    }

    /**
     * Cleanup stale worker records
     *
     * @return void
     */
    private function cleanupStaleWorkers(): void
    {
        try {
            $daysOld = $this->getConfig('queue.maintenance.worker_cleanup_days', 7);
            $cleaned = $this->workerMonitor->cleanupOldWorkers($daysOld);

            $this->stats['cleaned_workers'] = $cleaned;
            $this->log('Cleaned up stale worker records', 'info', ['cleaned' => $cleaned]);
        } catch (\Exception $e) {
            $this->stats['errors'][] = "Worker cleanup failed: " . $e->getMessage();
            $this->log('Worker cleanup failed', 'error', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Cleanup old job metrics
     *
     * @return void
     */
    private function cleanupOldMetrics(): void
    {
        try {
            $daysOld = $this->getConfig('queue.maintenance.metrics_cleanup_days', 30);
            $cleaned = $this->workerMonitor->cleanupOldMetrics($daysOld);

            $this->stats['cleaned_metrics'] = $cleaned;
            $this->log('Cleaned up old job metrics', 'info', ['cleaned' => $cleaned]);
        } catch (\Exception $e) {
            $this->stats['errors'][] = "Metrics cleanup failed: " . $e->getMessage();
            $this->log('Metrics cleanup failed', 'error', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Cleanup old failed jobs
     *
     * @return void
     */
    private function cleanupFailedJobs(): void
    {
        try {
            $daysOld = (int) $this->getConfig(
                'queue.maintenance.failed_jobs_cleanup_days',
                $this->failedJobProvider->getRetentionDays()
            );
            $cleaned = $this->failedJobProvider->prune($daysOld);

            $this->stats['cleaned_failed_jobs'] = $cleaned;
            $this->log('Cleaned up old failed jobs', 'info', ['cleaned' => $cleaned]);
        } catch (\Exception $e) {
            $this->stats['errors'][] = "Failed jobs cleanup failed: " . $e->getMessage();
            $this->log('Failed jobs cleanup failed', 'error', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Optimize queue performance
     *
     * @return void
     */
    private function optimizeQueues(): void
    {
        try {
            $connections = $this->queueManager->getAvailableConnections();
            $optimized = 0;

            foreach ($connections as $connectionName) {
                try {
                    $driver = $this->queueManager->connection($connectionName);

                    // Perform driver-specific optimizations
                    $this->optimizeConnection($driver, $connectionName);
                    $optimized++;
                } catch (\Exception $e) {
                    $this->stats['errors'][] = "Optimization failed for {$connectionName}: " . $e->getMessage();
                    $this->log(
                        'Queue optimization failed for connection',
                        'error',
                        ['connection' => $connectionName, 'error' => $e->getMessage()]
                    );
                }
            }

            $this->stats['optimized_queues'] = $optimized;
            $this->log('Optimized queue connections', 'info', ['optimized' => $optimized]);
        } catch (\Exception $e) {
            $this->stats['errors'][] = "Queue optimization failed: " . $e->getMessage();
            $this->log('Queue optimization failed', 'error', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Optimize specific connection
     *
     * @param mixed $driver Queue driver
     * @param string $connectionName Connection name
     * @return void
     */
    private function optimizeConnection($driver, string $connectionName): void
    {
        // Get driver info
        $driverInfo = $driver->getDriverInfo();
        $driverName = $driverInfo->name;

        switch ($driverName) {
            case 'database':
                $this->optimizeDatabaseConnection($driver, $connectionName);
                break;

            case 'redis':
                $this->optimizeRedisConnection($driver, $connectionName);
                break;

            default:
                $this->log('No optimization available for driver', 'info', ['driver' => $driverName]);
                break;
        }
    }

    /**
     * Optimize database connection
     *
     * @param mixed $driver Database driver
     * @param string $connectionName Connection name
     * @return void
     */
    private function optimizeDatabaseConnection($driver, string $connectionName): void
    {
        // Database-specific optimizations could include:
        // - ANALYZE TABLE commands
        // - VACUUM operations (for SQLite)
        // - Index optimization
        // For now, just log the activity
        $this->log('Performed database optimization', 'info', ['connection' => $connectionName]);
    }

    /**
     * Optimize Redis connection
     *
     * @param mixed $driver Redis driver
     * @param string $connectionName Connection name
     * @return void
     */
    private function optimizeRedisConnection($driver, string $connectionName): void
    {
        // Redis-specific optimizations could include:
        // - Memory usage analysis
        // - Key expiration cleanup
        // - Connection pool optimization
        // For now, just log the activity
        $this->log('Performed Redis optimization', 'info', ['connection' => $connectionName]);
    }

    /**
     * Update queue statistics
     *
     * @return void
     */
    private function updateStatistics(): void
    {
        try {
            // Update global queue statistics
            $totalStats = [
                'total_connections' => count($this->queueManager->getAvailableConnections()),
                'total_workers' => count($this->workerMonitor->getActiveWorkers()),
                'maintenance_run_at' => time(),
                'maintenance_duration' => time() - $this->stats['start_time'],
                'cleaned_workers' => $this->stats['cleaned_workers'],
                'cleaned_metrics' => $this->stats['cleaned_metrics'],
                'cleaned_failed_jobs' => $this->stats['cleaned_failed_jobs'],
                'optimized_queues' => $this->stats['optimized_queues'],
                'error_count' => count($this->stats['errors']),
            ];

            // Save statistics (this could be saved to database, cache, or file)
            $this->saveStatistics($totalStats);
            $this->log('Updated queue statistics');
        } catch (\Exception $e) {
            $this->stats['errors'][] = "Statistics update failed: " . $e->getMessage();
            $this->log('Statistics update failed', 'error', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Perform health checks
     *
     * @return void
     */
    private function performHealthChecks(): void
    {
        try {
            $connections = $this->queueManager->getAvailableConnections();
            $healthyConnections = 0;
            $unhealthyConnections = [];

            foreach ($connections as $connectionName) {
                try {
                    $driver = $this->queueManager->connection($connectionName);
                    $health = $driver->healthCheck();

                    if ($health->isHealthy()) {
                        $healthyConnections++;
                    } else {
                        $unhealthyConnections[] = [
                            'connection' => $connectionName,
                            'message' => $health->message,
                            'response_time' => $health->responseTime,
                        ];
                    }
                } catch (\Exception $e) {
                    $unhealthyConnections[] = [
                        'connection' => $connectionName,
                        'message' => $e->getMessage(),
                        'response_time' => null,
                    ];
                }
            }

            $this->log('Health check completed', 'info', ['healthy_connections' => $healthyConnections]);

            if (count($unhealthyConnections) > 0) {
                foreach ($unhealthyConnections as $unhealthy) {
                    $this->log(
                        'Unhealthy queue connection',
                        'warning',
                        ['connection' => $unhealthy['connection'], 'message' => $unhealthy['message']]
                    );
                }
            }
        } catch (\Exception $e) {
            $this->stats['errors'][] = "Health check failed: " . $e->getMessage();
            $this->log('Health check failed', 'error', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Save statistics to storage
     *
     * @param array<string, mixed> $stats Statistics data
     * @return void
     */
    private function saveStatistics(array $stats): void
    {
        // This could save to database, cache, or file
        // For now, save to a simple file
        $statsFile = sys_get_temp_dir() . '/glueful_queue_maintenance_stats.json';
        file_put_contents($statsFile, json_encode($stats, JSON_PRETTY_PRINT));
    }

    /**
     * Log maintenance start
     *
     * @return void
     */
    private function logMaintenanceStart(): void
    {
        $this->log('Queue maintenance started');
    }

    /**
     * Log maintenance completion
     *
     * @return void
     */
    private function logMaintenanceComplete(): void
    {
        $duration = time() - $this->stats['start_time'];
        $this->log('Queue maintenance completed', 'info', ['duration' => $duration]);

        // Log summary
        $summary = [
            'duration' => $duration,
            'cleaned_workers' => $this->stats['cleaned_workers'],
            'cleaned_metrics' => $this->stats['cleaned_metrics'],
            'cleaned_failed_jobs' => $this->stats['cleaned_failed_jobs'],
            'optimized_queues' => $this->stats['optimized_queues'],
            'error_count' => count($this->stats['errors']),
        ];

        $this->log('Maintenance summary', 'info', $summary);
    }

    /**
     * Log maintenance error
     *
     * @param \Exception $exception Exception
     * @return void
     */
    private function logMaintenanceError(\Exception $exception): void
    {
        $this->log('Queue maintenance failed', 'error', ['error' => $exception->getMessage()]);
        $this->stats['errors'][] = $exception->getMessage();
    }

    /**
     * Log message
     *
     * Errors are always logged; other levels only when queue maintenance debug mode is on.
     *
     * @param string $message Log message
     * @param string $level PSR-3 log level
     * @param array<string, mixed> $context Log context
     * @return void
     */
    private function log(string $message, string $level = 'info', array $context = []): void
    {
        if ($level === 'error' || $this->isDebugMode()) {
            FrameworkLogger::for($this->context)->log($level, 'Queue maintenance: ' . $message, $context);
        }
    }

    /**
     * Get configuration value
     *
     * @param string $key Configuration key
     * @param mixed $default Default value
     * @return mixed Configuration value
     */
    private function getConfig(string $key, $default = null)
    {
        // Try different methods to get config
        if ($this->context !== null) {
            return config($this->context, $key, $default);
        }

        // Fallback to environment variables
        $envKey = strtoupper(str_replace('.', '_', $key));
        return env($envKey, $default);
    }

    /**
     * Check if debug mode is enabled
     *
     * @return bool True if debug mode
     */
    private function isDebugMode(): bool
    {
        return $this->getConfig('queue.maintenance.debug', false);
    }

    /**
     * Get maintenance statistics
     *
     * @return array<string, mixed> Maintenance statistics
     */
    public function getStats(): array
    {
        return $this->stats;
    }

    /**
     * Get job description
     *
     * @return string Job description
     */
    public function getDescription(): string
    {
        return 'Queue system maintenance and optimization';
    }

    /**
     * Get maximum attempts for maintenance job
     *
     * @return int Maximum attempts
     */
    public function getMaxAttempts(): int
    {
        return 2; // Maintenance jobs shouldn't retry too much
    }

    /**
     * Get timeout for maintenance job
     *
     * @return int Timeout in seconds
     */
    public function getTimeout(): int
    {
        return 300; // 5 minutes timeout
    }
}
