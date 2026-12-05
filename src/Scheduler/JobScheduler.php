<?php

namespace Glueful\Scheduler;

use Cron\CronExpression;
use DateTime;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Helpers\Utils;
use Glueful\Lock\LockManagerInterface;
use Glueful\Logging\FrameworkLogger;
use Glueful\Queue\JobHandlerResolver;
use Glueful\Queue\QueuePayloadSigner;
use Symfony\Component\Lock\Exception\LockConflictedException;

/**
 * Job Scheduler
 *
 * Manages scheduled tasks and their execution based on cron expressions.
 * Provides a flexible system for scheduling and running periodic tasks
 * with proper error handling and logging.
 *
 * Features:
 * - Cron expression based scheduling
 * - Named jobs for tracking
 * - Error handling and logging
 * - Manual and automatic execution modes
 * - Database persistence for jobs
 *
 * Example Usage:
 * ```php
 * $scheduler = new JobScheduler();
 *
 * // Schedule a daily backup
 * $scheduler->register('@daily', function() {
 *     // Backup logic here
 * }, 'daily-backup');
 *
 * // Schedule hourly cleanup
 * $scheduler->register('0 * * * *', function() {
 *     // Cleanup logic here
 * }, 'hourly-cleanup');
 *
 * // Run due jobs
 * $scheduler->runDueJobs();
 * ```
 *
 * Cron Expression Format:
 * ```
 * * * * * *
 * │ │ │ │ │
 * │ │ │ │ └── Day of Week   (0-6) (Sunday=0)
 * │ │ │ └──── Month         (1-12)
 * │ │ └────── Day of Month  (1-31)
 * │ └──────── Hour          (0-23)
 * └────────── Minute        (0-59)
 * ```
 *
 * Special expressions:
 * - @yearly   - Once a year (0 0 1 1 *)
 * - @monthly  - Once a month (0 0 1 * *)
 * - @weekly   - Once a week (0 0 * * 0)
 * - @daily    - Once a day (0 0 * * *)
 * - @hourly   - Once an hour (0 * * * *)
 *
 * @package Glueful\Scheduler
 */
class JobScheduler
{
    /** @var list<array<string, mixed>> List of registered jobs and their schedules */
    protected array $jobs = [];

    /** @var Connection Database connection */
    protected Connection $db;

    /** @var LockManagerInterface|null Lock manager for preventing concurrent executions */
    protected ?LockManagerInterface $lockManager;

    private ?ApplicationContext $context;

    /**
     * Constructor
     */
    public function __construct(?LockManagerInterface $lockManager = null, ?ApplicationContext $context = null)
    {
        $this->context = $context;
        $this->db = Connection::fromContext($this->context);

        // Get lock manager from container if not provided
        if ($lockManager !== null) {
            $this->lockManager = $lockManager;
        } else {
            $this->lockManager = $this->getLockManagerFromContainer();
        }

        // Schema is owned by the core 'glueful/framework:scheduler' migration (registered when
        // schedule.database_store is true). No lazy runtime DDL — run `php glueful migrate:run`.
        $this->loadJobsFromDatabase();

         // Register core jobs from config file
         $this->loadCoreJobsFromConfig();
    }

    private function getLockManagerFromContainer(): ?LockManagerInterface
    {
        if ($this->context === null || !function_exists('container')) {
            return null;
        }

        try {
            $container = container($this->context);
            $manager = $container->get(LockManagerInterface::class);
            return $manager instanceof LockManagerInterface ? $manager : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Register a new job with a schedule.
     *
     * @param string   $schedule  Cron expression (e.g., '* * * * *', '@daily')
     * @param callable $callback  Function to execute
     * @param string   $name      Job name
     */
    public function register(string $schedule, callable $callback, string $name = ''): void
    {
        $jobName = $name !== '' ? $name : 'job_' . count($this->jobs);

        $this->jobs[] = [
            'name' => $jobName,
            'schedule' => $schedule,
            'callback' => $callback,
        ];
    }

    /**
     * Register a job in the database for persistence.
     *
     * Idempotent by job name: a config job declared `persistence => true` is registered on every
     * scheduler load, so an existing row is updated in place (schedule, handler, parameters)
     * rather than duplicated, keeping its uuid, run history and `is_enabled` flag. Duplicate rows
     * an earlier release inserted for the same name are removed.
     *
     * @param string $name Job name
     * @param string $schedule Cron expression for job scheduling
     * @param string $handlerClass Class that will handle job execution
     * @param array<string, mixed> $parameters Optional parameters for the job
     * @return string UUID of the job row
     */
    public function registerInDatabase(
        string $name,
        string $schedule,
        string $handlerClass,
        array $parameters = []
    ): string {
        $now = date('Y-m-d H:i:s');
        $nextRunTime = (new CronExpression($schedule))->getNextRunDate()->format('Y-m-d H:i:s');
        $encoded = (new QueuePayloadSigner($this->context))
            ->encodeScheduledParameters($handlerClass, $parameters, $name, $schedule);

        $existing = $this->db->table('scheduled_jobs')
            ->select(['uuid', 'schedule', 'next_run', 'is_enabled'])
            ->where('name', $name)
            ->orderBy('id', 'ASC')
            ->get();

        if ($existing !== []) {
            $row = $existing[0];
            $uuid = (string) $row['uuid'];
            $enabled = (bool) $row['is_enabled'];
            $update = [
                'schedule' => $schedule,
                'handler_class' => $handlerClass,
                'parameters' => $encoded,
                'updated_at' => $now,
            ];
            if ((string) $row['schedule'] !== $schedule || $row['next_run'] === null) {
                $update['next_run'] = $nextRunTime;
            } else {
                $nextRunTime = (string) $row['next_run'];
            }
            $this->db->table('scheduled_jobs')->where('uuid', $uuid)->update($update);

            if (count($existing) > 1) {
                $this->db->table('scheduled_jobs')
                    ->where('name', $name)
                    ->where('uuid', '!=', $uuid)
                    ->delete();
            }
        } else {
            $uuid = Utils::generateNanoID();
            $enabled = true;
            $this->db->table('scheduled_jobs')->insert([
                'uuid' => $uuid,
                'name' => $name,
                'schedule' => $schedule,
                'handler_class' => $handlerClass,
                'parameters' => $encoded,
                'is_enabled' => 1,
                'next_run' => $nextRunTime,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // Replace whatever loadJobsFromDatabase() put in memory for this name (the row and any
        // duplicates) with the one current registration.
        $this->jobs = array_values(array_filter(
            $this->jobs,
            static fn (array $job): bool => ($job['name'] ?? null) !== $name
        ));
        if ($enabled) {
            $this->jobs[] = [
                'uuid' => $uuid,
                'name' => $name,
                'schedule' => $schedule,
                'callback' => $this->databaseJobCallback([
                    'name' => $name,
                    'schedule' => $schedule,
                    'handler_class' => $handlerClass,
                    'parameters' => $encoded,
                ]),
                'next_run' => $nextRunTime,
                'from_database' => true,
            ];
        }

        return $uuid;
    }

    /**
     * The callback that runs a stored job row: verify its signed parameters, resolve the handler
     * through JobHandlerResolver and call handle().
     *
     * @param array<string, mixed> $job A scheduled_jobs row (handler_class, parameters, name, schedule)
     */
    private function databaseJobCallback(array $job): \Closure
    {
        // Static, capturing only the context: a closure bound to $this and stored in $this->jobs
        // is a reference cycle, which kept the scheduler (and its pooled connection) alive after
        // the last reference went away, until the cycle collector ran.
        $context = $this->context;

        return static function () use ($job, $context) {
            $handlerClass = (string) $job['handler_class'];

            try {
                $parameters = (new QueuePayloadSigner($context))
                    ->decodeScheduledParameters(
                        $handlerClass,
                        $job['parameters'] ?? null,
                        isset($job['name']) ? (string) $job['name'] : null,
                        isset($job['schedule']) ? (string) $job['schedule'] : null
                    );
            } catch (\Throwable $e) {
                // Refusing a handler is a failed run, not a successful one: throw so the run is
                // recorded as failed and next_run is not advanced as if the job had done its work.
                throw new \RuntimeException(
                    "Refusing to run scheduled job handler {$handlerClass}: {$e->getMessage()}",
                    0,
                    $e
                );
            }

            // The handler class name comes from a stored row — gate it through the resolver
            // (JobInterface required) instead of instantiating whatever the table names.
            try {
                $handler = JobHandlerResolver::resolve($handlerClass, $parameters, $context);
            } catch (\Throwable $e) {
                // Refusing a handler is a failed run, not a successful one: throw so the run is
                // recorded as failed and next_run is not advanced as if the job had done its work.
                throw new \RuntimeException(
                    "Refusing to run scheduled job handler {$handlerClass}: {$e->getMessage()}",
                    0,
                    $e
                );
            }

            if (method_exists($handler, 'handle')) {
                return $handler->handle($parameters);
            }

            throw new \RuntimeException("Scheduled job handler {$handlerClass} has no handle() method");
        };
    }

    /**
     * Load jobs from database into memory
     */
    protected function loadJobsFromDatabase(): void
    {
        try {
            $dbJobs = $this->db->table('scheduled_jobs')
                ->select(['*'])
                ->where('is_enabled', 1)
                ->orderBy('name', 'ASC')
                ->get();

            foreach ($dbJobs as $job) {
                $this->jobs[] = [
                    'uuid' => $job['uuid'],
                    'name' => $job['name'],
                    'schedule' => $job['schedule'],
                    'callback' => $this->databaseJobCallback($job),
                    'next_run' => $job['next_run'],
                    'from_database' => true
                ];
            }
        } catch (\Exception $e) {
            FrameworkLogger::for($this->context)->warning(
                'Failed to load scheduled jobs from database',
                ['error' => $e->getMessage()]
            );
        }
    }

    /**
     * Update job in database after execution
     *
     * @param string $jobUuid Job UUID
     * @param bool $success Whether execution succeeded
     * @param mixed $result Result data from execution
     */
    protected function recordJobExecution(string $jobUuid, bool $success, $result = null): void
    {
        try {
            $now = date('Y-m-d H:i:s');

            // Insert execution record
            $executionId = Utils::generateNanoID();
            $this->db->table('job_executions')->insert([
                'uuid' => $executionId,
                'job_uuid' => $jobUuid,
                'status' => $success ? 'success' : 'failure',
                'started_at' => $now,
                'completed_at' => $now,
                'result' => is_string($result) ? $result : json_encode($result),
                'created_at' => $now
            ]);

            // Update job's last_run and next_run
            $jobs = $this->db->table('scheduled_jobs')
                ->select(['schedule'])
                ->where('uuid', $jobUuid)
                ->limit(1)
                ->get();

            if ($jobs !== []) {
                $job = $jobs[0];
                $cronExpression = new CronExpression($job['schedule']);
                $nextRunTime = $cronExpression->getNextRunDate()->format('Y-m-d H:i:s');

                $this->db->table('scheduled_jobs')
                    ->where('uuid', $jobUuid)
                    ->update([
                        'last_run' => $now,
                        'next_run' => $nextRunTime,
                        'updated_at' => $now
                    ]);
            }
        } catch (\Exception $e) {
            FrameworkLogger::for($this->context)->warning(
                'Failed to record scheduled job execution',
                ['job' => $jobUuid, 'error' => $e->getMessage()]
            );
        }
    }

    /**
     * Run all jobs that are due at the current time.
     *
     * A failing job does not stop the others: each failure is logged and recorded against the
     * job (executeJob() does both), and the tick moves on to the next due job.
     *
     * @return list<array{job: string, ok: bool, error: string|null}> One entry per due job
     */
    public function runDueJobs(): array
    {
        $now = new DateTime();

        $results = [];
        foreach ($this->jobs as $job) {
            if (!(new CronExpression($job['schedule']))->isDue($now)) {
                continue;
            }
            $name = (string) ($job['name'] ?? 'unknown');
            try {
                $this->runJobWithLock($job);
                $results[] = ['job' => $name, 'ok' => true, 'error' => null];
            } catch (\Throwable $e) {
                $results[] = ['job' => $name, 'ok' => false, 'error' => $e->getMessage()];
            }
        }

        return $results;
    }

    /**
     * Run a job with distributed locking to prevent concurrent executions
     *
     * @param array<string, mixed> $job Job configuration array
     * @return mixed Job execution result or null if lock cannot be acquired
     */
    protected function runJobWithLock(array $job): mixed
    {
        $jobName = $job['name'] ?? 'unknown';
        $lockResource = "scheduler:job:{$jobName}";
        $lockTtl = 3600.0; // 1 hour max execution time

        // Skip if no lock manager available
        if ($this->lockManager === null) {
            $this->log(
                'No lock manager available, running scheduled job without locking',
                'warning',
                ['job' => $jobName]
            );
            return $this->executeJob($job);
        }

        try {
            return $this->lockManager->executeWithLock($lockResource, function () use ($job, $jobName) {
                $this->log('Acquired lock for scheduled job', 'debug', ['job' => $jobName]);
                return $this->executeJob($job);
            }, $lockTtl);
        } catch (LockConflictedException $e) {
            $this->log(
                'Scheduled job is already running on another process; skipping',
                'info',
                ['job' => $jobName]
            );
            return null;
        } catch (\Throwable $e) {
            $this->log('Lock error for scheduled job', 'error', ['job' => $jobName, 'error' => $e->getMessage()]);

            // Record the error if job has a UUID
            if (isset($job['uuid'])) {
                $this->recordJobExecution($job['uuid'], false, "Lock error: " . $e->getMessage());
            }

            throw $e;
        }
    }

    /**
     * Execute a job without locking (internal method)
     *
     * @param array<string, mixed> $job Job configuration array
     * @return mixed Job execution result
     */
    protected function executeJob(array $job): mixed
    {
        $jobName = $job['name'] ?? 'unknown';

        try {
            $startTime = microtime(true);
            $result = call_user_func($job['callback']);
            $executionTime = round((microtime(true) - $startTime) * 1000, 2);

            $this->log('Executed scheduled job', 'info', ['job' => $jobName, 'duration_ms' => $executionTime]);

            // Record successful execution in database if job has an ID
            if (isset($job['uuid'])) {
                $this->recordJobExecution($job['uuid'], true, $result);
            }

            return $result;
        } catch (\Throwable $e) {
            $this->log('Error in scheduled job', 'error', ['job' => $jobName, 'error' => $e->getMessage()]);

            // Record execution error in database if job has an ID
            if (isset($job['uuid'])) {
                $this->recordJobExecution($job['uuid'], false, $e->getMessage());
            }

            throw $e;
        }
    }

    /**
     * Run all registered jobs manually (ignoring schedule).
     *
     * @return list<array{job: string, ok: bool, error: string|null}> One entry per job
     */
    public function runAllJobs(): array
    {
        $results = [];
        foreach ($this->jobs as $job) {
            $name = (string) ($job['name'] ?? 'unknown');
            try {
                $result = call_user_func($job['callback']);
                $this->log('Executed scheduled job', 'info', ['job' => $name]);

                // Record execution in database if job has an ID
                if (isset($job['uuid'])) {
                    $this->recordJobExecution($job['uuid'], true, $result);
                }
                $results[] = ['job' => $name, 'ok' => true, 'error' => null];
            } catch (\Throwable $e) {
                $this->log('Error in scheduled job', 'error', ['job' => $name, 'error' => $e->getMessage()]);

                // Record execution error in database
                if (isset($job['uuid'])) {
                    $this->recordJobExecution($job['uuid'], false, $e->getMessage());
                }
                $results[] = ['job' => $name, 'ok' => false, 'error' => $e->getMessage()];
            }
        }

        return $results;
    }

    /**
     * Run a single job by name or UUID
     *
     * @param string $identifier Job name or UUID
     * @return mixed|null Result of job execution or null if job not found
     */
    public function runJob(string $identifier): mixed
    {
        // Find the job by name or UUID
        foreach ($this->jobs as $job) {
            if ($job['name'] === $identifier || ($job['uuid'] ?? '') === $identifier) {
                try {
                    $result = call_user_func($job['callback']);

                    // Record execution in database if job has a UUID
                    if (isset($job['uuid'])) {
                        $this->recordJobExecution($job['uuid'], true, $result);
                    }

                    return $result;
                } catch (\Throwable $e) {
                    $this->log(
                        'Error in scheduled job',
                        'error',
                        ['job' => $job['name'], 'error' => $e->getMessage()]
                    );

                    // Record execution error in database if job has a UUID
                    if (isset($job['uuid'])) {
                        $this->recordJobExecution($job['uuid'], false, $e->getMessage());
                    }

                    throw $e; // Re-throw for higher-level handling
                }
            }
        }

        return null; // Job not found
    }

    public function loadCoreJobsFromConfig(): void
    {
        $configFile = $this->context !== null
            ? config_path($this->context, 'schedule.php')
            : 'config/schedule.php';
        if (!file_exists($configFile)) {
            return;
        }

        try {
            $coreJobs = require $configFile;
            if (!isset($coreJobs['jobs']) || !is_array($coreJobs['jobs'])) {
                $this->log('Invalid schedule configuration format', 'warning', ['file' => $configFile]);
                return;
            }
            // error_log('Core jobs: ' . json_encode($coreJobs['jobs']));
            foreach ($coreJobs['jobs'] as $job) {
                // A job declared `enabled => false` (typically an env switch) never runs.
                if (isset($job['enabled']) && (bool) $job['enabled'] === false) {
                    continue;
                }

                // Skip jobs with missing required fields
                if (!isset($job['name']) || !isset($job['schedule']) || !isset($job['handler_class'])) {
                    $this->log(
                        'Skipping scheduled job with missing required fields',
                        'warning',
                        ['job' => $job['name'] ?? 'unnamed']
                    );
                    continue;
                }

                // Validate handler class existence
                if (!class_exists($job['handler_class'])) {
                    $this->log(
                        'Skipping scheduled job: handler class not found',
                        'warning',
                        ['job' => $job['name'], 'handler' => $job['handler_class']]
                    );
                    continue;
                }

                // Register based on persistence flag
                $isPersistent = (bool) ($job['persistence'] ?? false);
                if ($isPersistent) {
                    $this->registerInDatabase(
                        $job['name'],
                        $job['schedule'],
                        $job['handler_class'],
                        $job['parameters'] ?? []
                    );
                    // $this->log("Registered persistent job: {$job['name']}", 'info');
                } else {
                    // In-memory job: resolve and run the handler exactly as a database job is run
                    // (JobInterface required, the application context handed over). The parameters
                    // come from the app's own config file, so no payload signature is involved.
                    // Static for the same reason as databaseJobCallback(): no cycle through $this.
                    $context = $this->context;
                    $this->register($job['schedule'], static function () use ($job, $context) {
                        $handlerClass = (string) $job['handler_class'];
                        $parameters = (array) ($job['parameters'] ?? []);

                        try {
                            $handler = JobHandlerResolver::resolve($handlerClass, $parameters, $context);
                        } catch (\Throwable $e) {
                            throw new \RuntimeException(
                                "Refusing to run scheduled job handler {$handlerClass}: {$e->getMessage()}",
                                0,
                                $e
                            );
                        }

                        if (method_exists($handler, 'handle')) {
                            return $handler->handle($parameters);
                        }

                        throw new \RuntimeException("Scheduled job handler {$handlerClass} has no handle() method");
                    }, $job['name']);
                }
            }
            // error_log('Core jobs loaded successfully:'.json_encode($coreJobs['jobs']));
        } catch (\Exception $e) {
            $this->log('Failed to load scheduled jobs from config', 'error', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Get all registered jobs.
     *
     * @return list<array<string, mixed>> List of jobs
     */
    public function getJobs(): array
    {
        return $this->jobs;
    }

    /**
     * Get all due jobs from database
     *
     * @return array<array<string, mixed>> List of jobs that should be executed now
     */
    public function getDueJobs(): array
    {
        $now = date('Y-m-d H:i:s');

        return $this->db->table('scheduled_jobs')
            ->select(['*'])
            ->where('is_enabled', 1)
            ->where('next_run', '<=', $now)
            ->get();
    }

    /**
     * Log scheduler activity through the application's PSR-3 logger (never stdout).
     *
     * @param string $message Log message (static text; dynamic values go in $context)
     * @param string $level   PSR-3 log level
     * @param array<string, mixed> $context Log context
     */
    protected function log(string $message, string $level = 'info', array $context = []): void
    {
        FrameworkLogger::for($this->context)->log($level, $message, $context);
    }

    public static function getInstance(): JobScheduler
    {
        static $instance = null;
        if ($instance === null) {
            $instance = new JobScheduler();
        }
        return $instance;
    }
}
