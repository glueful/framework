<?php

namespace Glueful\Scheduler;

use Cron\CronExpression;
use DateTime;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Events\Scheduler\ScheduledJobFailed;
use Glueful\Events\Scheduler\ScheduledJobSucceeded;
use Glueful\Helpers\Utils;
use Glueful\Lock\LockManagerInterface;
use Glueful\Logging\FrameworkLogger;
use Glueful\Queue\JobHandlerResolver;
use Glueful\Queue\QueuePayloadSigner;
use Psr\EventDispatcher\EventDispatcherInterface;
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

    /** PSR-14 dispatcher for run outcome events; null dispatches nothing */
    private ?EventDispatcherInterface $events;

    /** @var list<array<string, mixed>> Rows loadJobsFromDatabase() read (all, enabled or not) */
    private array $storedRows = [];

    /**
     * Constructor
     */
    public function __construct(
        ?LockManagerInterface $lockManager = null,
        ?ApplicationContext $context = null,
        ?EventDispatcherInterface $events = null
    ) {
        $this->context = $context;
        $this->db = Connection::fromContext($this->context);
        $this->events = $events ?? $this->getEventDispatcherFromContainer();

        // Get lock manager from container if not provided
        if ($lockManager !== null) {
            $this->lockManager = $lockManager;
        } else {
            $this->lockManager = $this->getLockManagerFromContainer();
        }

        // Schema is owned by the core 'glueful/framework:scheduler' migration (always registered).
        // No lazy runtime DDL — run `php glueful migrate:run`. schedule.database_store only controls
        // whether the scheduler reads and writes the table.
        $this->loadJobsFromDatabase();
        $this->loadCoreJobsFromConfig();
        $this->warnSharedStoredIds();
    }

    /**
     * Whether the database store is on. Only an explicit false turns it off.
     */
    private static function storeEnabled(?ApplicationContext $context): bool
    {
        return $context === null || config($context, 'schedule.database_store', true) !== false;
    }

    /**
     * Every scheduled_jobs row (enabled or not), oldest first within a name.
     *
     * @return list<array<string, mixed>>
     * @throws \Throwable when the rows can't be read
     */
    private static function readStoredRows(Connection $db): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $db->table('scheduled_jobs')
            ->select(['*'])
            ->orderBy('name', 'ASC')
            ->orderBy('id', 'ASC')
            ->get();

        return $rows;
    }

    /**
     * The `schedule.jobs` entries from the app's schedule config file.
     *
     * @param \Closure(string, array<string, mixed>): void|null $warn Told about a malformed file
     * @return array<int, mixed>
     */
    private static function readConfigEntries(?ApplicationContext $context, ?\Closure $warn = null): array
    {
        $configFile = $context !== null
            ? config_path($context, 'schedule.php')
            : 'config/schedule.php';
        if (!file_exists($configFile)) {
            return [];
        }

        $coreJobs = require $configFile;
        if (!is_array($coreJobs) || !isset($coreJobs['jobs']) || !is_array($coreJobs['jobs'])) {
            if ($warn !== null) {
                $warn('Invalid schedule configuration format', ['file' => $configFile]);
            }
            return [];
        }

        return $coreJobs['jobs'];
    }

    /**
     * Every task the scheduler would run, with its stable id, without running or writing anything.
     *
     * Runs the same resolution as the constructor but never calls registerInDatabase(): only
     * SELECTs reach the database.
     *
     * Static, so it reflects the framework's own loading: a subclass's override of
     * {@see loadJobsFromDatabase()} does not change what it lists.
     *
     * @return list<ResolvedJob>
     * @throws \RuntimeException when the store is on but its rows can't be read
     */
    public static function inventory(ApplicationContext $context): array
    {
        $rows = null;
        if (self::storeEnabled($context)) {
            try {
                $rows = self::readStoredRows(Connection::fromContext($context));
            } catch (\Throwable $e) {
                throw new \RuntimeException('Failed to read scheduled jobs: ' . $e->getMessage(), 0, $e);
            }
        }

        return ScheduleResolver::resolve($rows, self::readConfigEntries($context));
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

    private function getEventDispatcherFromContainer(): ?EventDispatcherInterface
    {
        if ($this->context === null || !function_exists('container')) {
            return null;
        }

        try {
            $container = container($this->context);
            if (!$container->has(EventDispatcherInterface::class)) {
                return null;
            }
            $dispatcher = $container->get(EventDispatcherInterface::class);
            return $dispatcher instanceof EventDispatcherInterface ? $dispatcher : null;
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
     * @param string|null $id     Stable id key; the task id is `mem:{id}`, defaulting to the name
     */
    public function register(string $schedule, callable $callback, string $name = '', ?string $id = null): void
    {
        $jobName = $name !== '' ? $name : 'job_' . count($this->jobs);
        $taskId = ScheduleResolver::memoryId($id !== null && $id !== '' ? $id : $jobName);

        $this->jobs[] = [
            'id' => $taskId,
            'ambiguous' => false,
            'name' => $jobName,
            'schedule' => $schedule,
            'callback' => $callback,
        ];

        $this->refreshAmbiguity($taskId, true);
    }

    /**
     * Set `ambiguous` on every loaded job with this task id (`mem:` or `db:`, the latter from
     * duplicate stored rows): true when more than one has it.
     * With `$warn`, a shared id logs a `Scheduled jobs share an id` warning.
     */
    private function refreshAmbiguity(string $taskId, bool $warn): void
    {
        $sharing = [];
        foreach ($this->jobs as $job) {
            if (($job['id'] ?? null) === $taskId) {
                $sharing[] = (string) $job['name'];
            }
        }
        $repeated = count($sharing) > 1;
        foreach ($this->jobs as $i => $job) {
            if (($job['id'] ?? null) === $taskId) {
                $this->jobs[$i]['ambiguous'] = $repeated;
            }
        }
        if ($repeated && $warn) {
            $this->log('Scheduled jobs share an id', 'warning', ['id' => $taskId, 'names' => $sharing]);
        }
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
        [$uuid, $enabled, $nextRunTime, $encoded] = $this->upsertRow($name, $schedule, $handlerClass, $parameters);

        // Replace whatever loadJobsFromDatabase() put in memory for this name (the row and any
        // duplicates) with the one current registration.
        $this->removeJobsNamed($name);
        if ($enabled) {
            $this->jobs[] = [
                'id' => ScheduleResolver::storedId($name),
                'ambiguous' => false,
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
     * Drop every in-memory job with this name; with `$storedOnly`, only the ones loaded from
     * stored rows (`from_database`). A removed job may have shared its id with one that stays:
     * that one's `ambiguous` flag is recomputed.
     */
    private function removeJobsNamed(string $name, bool $storedOnly = false): void
    {
        $removedIds = [];
        $kept = [];
        foreach ($this->jobs as $job) {
            if (
                ($job['name'] ?? null) === $name
                && (!$storedOnly || ($job['from_database'] ?? false) === true)
            ) {
                $removedIds[(string) ($job['id'] ?? '')] = true;
                continue;
            }
            $kept[] = $job;
        }
        $this->jobs = $kept;
        foreach (array_keys($removedIds) as $removedId) {
            $this->refreshAmbiguity((string) $removedId, false);
        }
    }

    /**
     * Write the row for a persistent job (insert, or update in place) and collapse duplicate rows.
     * Touches no in-memory state.
     *
     * @param array<string, mixed> $parameters
     * @return array{0: string, 1: bool, 2: string, 3: string} uuid, is_enabled, next_run, encoded parameters
     */
    private function upsertRow(string $name, string $schedule, string $handlerClass, array $parameters): array
    {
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

        return [$uuid, $enabled, $nextRunTime, $encoded];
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
     * Load the stored rows: remember them for resolution and put the enabled ones in memory.
     * Does nothing when `schedule.database_store` is off.
     *
     * Enabled rows that share a name (duplicates an earlier release inserted, with no persistent
     * config entry to collapse them) share the id `db:{name}`: each is marked `ambiguous`, and once
     * the config is loaded the constructor logs a `Scheduled jobs share an id` warning for each id
     * still shared, as {@see register()} does for in-memory ids.
     *
     * A subclass may override this to control which stored tasks are loaded. Every job it pushes
     * onto `$this->jobs` must carry `id` (`db:{name}`) and `ambiguous`. {@see inventory()} is static
     * and does not see such an override: it reflects the framework's own loading.
     */
    protected function loadJobsFromDatabase(): void
    {
        if (!self::storeEnabled($this->context)) {
            return;
        }

        try {
            $this->storedRows = self::readStoredRows($this->db);
        } catch (\Exception $e) {
            FrameworkLogger::for($this->context)->warning(
                'Failed to load scheduled jobs from database',
                ['error' => $e->getMessage()]
            );
            return;
        }

        foreach ($this->storedRows as $job) {
            if (!(bool) $job['is_enabled']) {
                continue;
            }
            $this->jobs[] = [
                'id' => ScheduleResolver::storedId((string) $job['name']),
                'ambiguous' => false,
                'uuid' => $job['uuid'],
                'name' => $job['name'],
                'schedule' => $job['schedule'],
                'callback' => $this->databaseJobCallback($job),
                'next_run' => $job['next_run'],
                'from_database' => true
            ];
        }

        $storedIds = [];
        foreach ($this->jobs as $job) {
            if (($job['from_database'] ?? false) === true) {
                $storedIds[(string) $job['id']] = true;
            }
        }
        foreach (array_keys($storedIds) as $storedId) {
            // No warning yet: a persistent config entry may still collapse the duplicates
            // (registerInDatabase()); the constructor warns about the ids still shared after it.
            $this->refreshAmbiguity((string) $storedId, false);
        }
    }

    /**
     * Warn once per stored id that more than one loaded task still shares.
     */
    private function warnSharedStoredIds(): void
    {
        $sharing = [];
        foreach ($this->jobs as $job) {
            $id = (string) ($job['id'] ?? '');
            if (str_starts_with($id, 'db:') && ($job['ambiguous'] ?? false) === true) {
                $sharing[$id][] = (string) $job['name'];
            }
        }
        foreach ($sharing as $id => $names) {
            $this->log('Scheduled jobs share an id', 'warning', ['id' => $id, 'names' => $names]);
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
     * @return list<array{job: string, ok: bool, error: string|null, skipped: bool,
     *     reason?: 'already_running'|'not_run'}> One
     *     entry per due job. A skipped job keeps ok true; its `reason` is `already_running` (a
     *     lock conflict) or `not_run` (the lock manager returned without running it). Entries
     *     that were not skipped have no `reason`.
     */
    public function runDueJobs(): array
    {
        $now = new DateTime();

        $results = [];
        foreach ($this->jobs as $job) {
            if (!(new CronExpression($job['schedule']))->isDue($now)) {
                continue;
            }
            $results[] = $this->resultEntry($job, $this->runOne($job));
        }

        return $results;
    }

    /**
     * Run a job with distributed locking to prevent concurrent executions.
     *
     * @param array<string, mixed> $job Job configuration array
     * @return mixed Job execution result or null if lock cannot be acquired
     * @throws \Throwable the run's failure (the task's own throwable when the task failed)
     */
    protected function runJobWithLock(array $job): mixed
    {
        $outcome = $this->runOne($job);
        if ($outcome['throwable'] !== null) {
            throw $outcome['throwable'];
        }

        return $outcome['result'];
    }

    /**
     * The one execution path for due, forced and single runs.
     *
     * Takes the task's lock (when a lock manager is available), runs it through executeJob(), and
     * once the lock is released dispatches exactly one ScheduledJobSucceeded or ScheduledJobFailed.
     * A lock conflict before the task started is a skip and dispatches nothing, as is a lock
     * manager that returns without running the task (logged as a warning).
     *
     * `Lock error for scheduled job` and its "Lock error: ..." job_executions row mean the lock
     * itself failed (acquire or release); a task that throws is logged and recorded once, by
     * executeJob().
     *
     * `throwable` is the original object: for a `run` failure the task's own throwable (never a
     * release exception that replaced it), for `acquire` and `release` the caught throwable.
     *
     * A skip carries `reason`: `already_running` or `not_run`.
     *
     * @param array<string, mixed> $job Job configuration array
     * @return array{ok: bool, error: string|null, skipped: bool, result: mixed,
     *     throwable: \Throwable|null, reason?: string}
     */
    protected function runOne(array $job): array
    {
        $jobName = $job['name'] ?? 'unknown';
        // Set inside the lock callback: whether the task started, and its own throwable if any.
        $run = new class {
            public bool $started = false;
            public ?\Throwable $taskError = null;
        };
        $task = function () use ($job, $run): mixed {
            $run->started = true;
            try {
                return $this->executeJob($job);
            } catch (\Throwable $e) {
                $run->taskError = $e;
                throw $e;
            }
        };

        $startedAt = new \DateTimeImmutable();
        $clock = hrtime(true);
        $result = null;
        $caught = null;

        if ($this->lockManager === null) {
            $this->log(
                'No lock manager available, running scheduled job without locking',
                'warning',
                ['job' => $jobName]
            );
            try {
                $result = $task();
            } catch (\Throwable $e) {
                $caught = $e;
            }
        } else {
            try {
                $result = $this->lockManager->executeWithLock(
                    "scheduler:job:{$jobName}",
                    function () use ($task, $jobName): mixed {
                        $this->log('Acquired lock for scheduled job', 'debug', ['job' => $jobName]);
                        return $task();
                    },
                    3600.0 // 1 hour max execution time
                );
            } catch (\Throwable $e) {
                $caught = $e;
                if ($e instanceof LockConflictedException && !$run->started) {
                    $this->log(
                        'Scheduled job is already running on another process; skipping',
                        'info',
                        ['job' => $jobName]
                    );
                } elseif ($e !== $run->taskError) {
                    // The lock itself failed (acquire or release). The task's own failure is not a
                    // lock error: executeJob() has already logged and recorded it.
                    $this->log(
                        'Lock error for scheduled job',
                        'error',
                        ['job' => $jobName, 'error' => $e->getMessage()]
                    );

                    // Record the error if job has a UUID
                    if (isset($job['uuid'])) {
                        $this->recordJobExecution($job['uuid'], false, "Lock error: " . $e->getMessage());
                    }
                }
            }

            if ($caught === null && !$run->started) {
                // No conflict, no error, and the task never ran: nothing happened, so it's a skip.
                $this->log(
                    'Scheduled job did not run: the lock manager returned without running it',
                    'warning',
                    ['job' => $jobName]
                );

                return [
                    'ok' => true,
                    'error' => null,
                    'skipped' => true,
                    'result' => null,
                    'throwable' => null,
                    'reason' => 'not_run',
                ];
            }
        }

        $finishedAt = new \DateTimeImmutable();
        $durationMs = round((hrtime(true) - $clock) / 1e6, 2);
        $started = $run->started;
        $taskError = $run->taskError;

        if ($caught instanceof LockConflictedException && !$started) {
            return [
                'ok' => true,
                'error' => null,
                'skipped' => true,
                'result' => null,
                'throwable' => null,
                'reason' => 'already_running',
            ];
        }

        $phase = null;
        $failure = null;
        $releaseError = null;
        if ($taskError !== null) {
            $phase = ScheduledJobFailed::PHASE_RUN;
            $failure = $taskError;
            if ($caught !== null && $caught !== $taskError) {
                $releaseError = $caught->getMessage();
            }
        } elseif ($caught !== null) {
            $phase = $started ? ScheduledJobFailed::PHASE_RELEASE : ScheduledJobFailed::PHASE_ACQUIRE;
            $failure = $caught;
        }

        $id = (string) ($job['id'] ?? '');
        $name = (string) $jobName;
        $schedule = (string) ($job['schedule'] ?? '');
        $ambiguous = (bool) ($job['ambiguous'] ?? false);

        if ($failure === null) {
            $this->dispatchOutcome(new ScheduledJobSucceeded(
                $id,
                $name,
                $schedule,
                $ambiguous,
                $startedAt,
                $finishedAt,
                $durationMs
            ), $name);

            return ['ok' => true, 'error' => null, 'skipped' => false, 'result' => $result, 'throwable' => null];
        }

        $this->dispatchOutcome(new ScheduledJobFailed(
            $id,
            $name,
            $schedule,
            $ambiguous,
            $startedAt,
            $finishedAt,
            $durationMs,
            (string) $phase,
            $failure->getMessage(),
            $failure::class,
            $releaseError
        ), $name);

        return [
            'ok' => false,
            'error' => $failure->getMessage(),
            'skipped' => false,
            'result' => null,
            'throwable' => $failure,
        ];
    }

    /**
     * Dispatch a run's outcome event. A throwing listener is logged and never changes the run.
     */
    private function dispatchOutcome(object $event, string $jobName): void
    {
        if ($this->events === null) {
            return;
        }

        try {
            $this->events->dispatch($event);
        } catch (\Throwable $e) {
            $this->log(
                'Scheduled job outcome listener failed',
                'error',
                ['job' => $jobName, 'event' => $event::class, 'error' => $e->getMessage()]
            );
        }
    }

    /**
     * @param array<string, mixed> $job
     * @param array{ok: bool, error: string|null, skipped: bool, result: mixed,
     *     throwable: \Throwable|null, reason?: string} $outcome
     * @return array{job: string, ok: bool, error: string|null, skipped: bool,
     *     reason?: 'already_running'|'not_run'}
     */
    private function resultEntry(array $job, array $outcome): array
    {
        $entry = [
            'job' => (string) ($job['name'] ?? 'unknown'),
            'ok' => $outcome['ok'],
            'error' => $outcome['error'],
            'skipped' => $outcome['skipped'],
        ];
        if ($outcome['skipped']) {
            // A subclass's runOne() may report a skip without a reason: treat it as a conflict.
            $entry['reason'] = ($outcome['reason'] ?? null) === 'not_run' ? 'not_run' : 'already_running';
        }

        return $entry;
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
     * Run all registered jobs manually (ignoring schedule), each under its lock: a job already
     * running elsewhere is skipped rather than run twice.
     *
     * @return list<array{job: string, ok: bool, error: string|null, skipped: bool,
     *     reason?: 'already_running'|'not_run'}> One
     *     entry per job; `reason` as for {@see runDueJobs()}
     */
    public function runAllJobs(): array
    {
        $results = [];
        foreach ($this->jobs as $job) {
            $results[] = $this->resultEntry($job, $this->runOne($job));
        }

        return $results;
    }

    /**
     * Run a single job by name, UUID or task id (the first match), under its lock.
     *
     * @param string $identifier Job name, UUID or task id
     * @return mixed|null Result of job execution, or null if the job isn't found or is already running
     * @throws \Throwable the run's failure; for a task failure, the task's own throwable
     */
    public function runJob(string $identifier): mixed
    {
        // Find the job by name or UUID
        foreach ($this->jobs as $job) {
            if (
                $job['name'] === $identifier
                || ($job['uuid'] ?? '') === $identifier
                || ($job['id'] ?? '') === $identifier
            ) {
                $outcome = $this->runOne($job);
                if ($outcome['throwable'] !== null) {
                    throw $outcome['throwable']; // Re-throw for higher-level handling
                }

                return $outcome['result'];
            }
        }

        return null; // Job not found
    }

    /**
     * Find the one task whose id is `$id` without running it; the checks {@see runJobById()} makes.
     *
     * @return array<string, mixed> The task
     * @throws \InvalidArgumentException when no task has the id, or more than one does
     */
    public function resolveJobId(string $id): array
    {
        $matches = [];
        foreach ($this->jobs as $job) {
            if (($job['id'] ?? null) === $id) {
                $matches[] = $job;
            }
        }

        if ($matches === []) {
            throw new \InvalidArgumentException("No scheduled task has the id {$id}.");
        }

        if (count($matches) > 1) {
            $names = implode(
                ', ',
                array_map(static fn(array $job): string => (string) ($job['name'] ?? 'unknown'), $matches)
            );
            throw new \InvalidArgumentException(
                "Scheduled task id {$id} is shared by more than one task ({$names}). Give each an explicit id."
            );
        }

        return $matches[0];
    }

    /**
     * Run the one task whose id is `$id`, under its lock, through the same path as due and forced runs.
     *
     * Strict: `$id` is compared only with each task's `id` (`db:{name}` or `mem:{key}`), never with
     * its name or uuid. Unlike {@see runJob()}, a task failure is returned, not thrown.
     *
     * @param string $id Task id, e.g. `db:cleanup` or `mem:nightly`
     * @return array{job: string, ok: bool, error: string|null, skipped: bool,
     *     reason?: 'already_running'|'not_run'}
     *     `reason` as for {@see runDueJobs()}
     * @throws \InvalidArgumentException when no task has the id, or more than one does
     */
    public function runJobById(string $id): array
    {
        $job = $this->resolveJobId($id);

        return $this->resultEntry($job, $this->runOne($job));
    }

    /**
     * Load the scheduled tasks: the stored rows (when the database store is on) and the
     * `schedule.jobs` config entries, resolved through {@see ScheduleResolver} and registered.
     *
     * With `schedule.database_store` off no row is read and a `persistence => true` entry runs in
     * memory (one warning per entry).
     */
    public function loadCoreJobsFromConfig(): void
    {
        $storeOn = self::storeEnabled($this->context);

        $rows = $storeOn ? $this->storedRows : null;

        try {
            $entries = self::readConfigEntries(
                $this->context,
                fn (string $message, array $ctx) => $this->log($message, 'warning', $ctx)
            );
            $this->logSkippedEntries($entries);

            foreach (ScheduleResolver::resolve($rows, $entries) as $resolved) {
                $this->applyResolvedJob($resolved, $storeOn);
            }
            if ($rows !== null) {
                $this->refreshDisabledPersistentRows($rows, $entries);
            }
        } catch (\Exception $e) {
            $this->log('Failed to load scheduled jobs from config', 'error', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Log the config entries the resolver skips, as the loader always did.
     *
     * @param array<int, mixed> $entries
     */
    private function logSkippedEntries(array $entries): void
    {
        foreach ($entries as $job) {
            if (!ScheduleResolver::isActiveEntry($job)) {
                continue;
            }
            if (!ScheduleResolver::hasRequiredFields($job)) {
                $this->log(
                    'Skipping scheduled job with missing required fields',
                    'warning',
                    ['job' => $job['name'] ?? 'unnamed']
                );
            } elseif (!ScheduleResolver::handlerExists($job)) {
                $this->log(
                    'Skipping scheduled job: handler class not found',
                    'warning',
                    ['job' => $job['name'], 'handler' => $job['handler_class']]
                );
            }
        }
    }

    /**
     * A persistent entry whose row is disabled isn't runnable (the resolver excludes it), but its
     * row still follows the config: schedule, handler and parameters refresh, is_enabled stays.
     * Later duplicate rows of that name are removed (as registerInDatabase() does) and so are the
     * jobs loadJobsFromDatabase() made from them, even enabled ones: the first row decides.
     * In-memory entries of the same name are left alone.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<int, mixed> $entries
     */
    private function refreshDisabledPersistentRows(array $rows, array $entries): void
    {
        $firstRows = ScheduleResolver::firstRowsByName($rows);
        foreach ($entries as $entry) {
            if (
                !ScheduleResolver::isUsableEntry($entry)
                || !ScheduleResolver::isPersistentEntry($entry)
                || !ScheduleResolver::isDisabledByRow($firstRows, (string) $entry['name'])
            ) {
                continue;
            }
            $this->upsertRow(
                (string) $entry['name'],
                (string) $entry['schedule'],
                (string) $entry['handler_class'],
                $entry['parameters'] ?? []
            );
            // Only the stored jobs: an in-memory entry of this name declared after the persistent
            // one is still a task (the resolver keeps it), so it stays.
            $this->removeJobsNamed((string) $entry['name'], true);
        }
    }

    private function applyResolvedJob(ResolvedJob $resolved, bool $storeOn): void
    {
        $config = $resolved->config;

        if ($config === null) {
            // A stored row with no config entry: loadJobsFromDatabase() already registered it.
            return;
        }

        if ($resolved->persist) {
            $this->registerInDatabase(
                $resolved->name,
                $resolved->schedule,
                (string) $config['handler_class'],
                $config['parameters'] ?? []
            );
            return;
        }

        if (!$storeOn && (bool) ($config['persistence'] ?? false)) {
            $this->log(
                'Scheduled job persistence ignored: the database store is off',
                'warning',
                ['job' => $resolved->name]
            );
        }

        // In-memory job: resolve and run the handler exactly as a database job is run
        // (JobInterface required, the application context handed over). The parameters
        // come from the app's own config file, so no payload signature is involved.
        // Static for the same reason as databaseJobCallback(): no cycle through $this.
        $context = $this->context;
        $this->register($resolved->schedule, static function () use ($config, $context) {
            $handlerClass = (string) $config['handler_class'];
            $parameters = (array) ($config['parameters'] ?? []);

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
        }, $resolved->name, $resolved->key);
    }

    /**
     * Get all registered jobs. Each entry carries its stable `id` (`db:{name}` or `mem:{key}`) and
     * `ambiguous` (another job shares the id: in-memory jobs with one key, or duplicate stored rows
     * of one name).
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
