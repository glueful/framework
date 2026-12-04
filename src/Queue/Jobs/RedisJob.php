<?php

namespace Glueful\Queue\Jobs;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Logging\FrameworkLogger;
use Glueful\Queue\Contracts\JobInterface;
use Glueful\Queue\Contracts\QueueDriverInterface;
use Glueful\Queue\JobHandlerResolver;
use Glueful\Queue\QueuePayloadSigner;

/**
 * Redis Job Implementation
 *
 * Represents a job stored in Redis queue.
 * Handles job execution, retry logic, and failure handling for Redis-based jobs.
 *
 * Features:
 * - Redis-optimized job payload management
 * - Efficient attempt tracking with Redis operations
 * - Fast retry and release logic
 * - Memory-efficient failure handling
 * - Batch support with Redis transactions
 *
 * @package Glueful\Queue\Jobs
 */
class RedisJob implements JobInterface
{
    /** @var QueueDriverInterface Redis queue driver instance */
    private QueueDriverInterface $driver;

    /** @var array<string, mixed> Raw job data from Redis */
    private array $rawData;

    /** @var array<string, mixed> Decoded payload data */
    private array $payload;

    /** @var array<string, mixed>|null Verified payload cache */
    private ?array $verifiedPayload = null;

    /** @var string Queue name */
    private string $queue;

    /** @var bool Whether job has been deleted */
    private bool $deleted = false;

    /** @var bool Whether job has been released */
    private bool $released = false;

    /** @var ApplicationContext|null Application context for handler resolution */
    private ?ApplicationContext $context;

    /**
     * Create new Redis job instance
     *
     * @param QueueDriverInterface $driver Redis queue driver
     * @param array<string, mixed> $rawData Raw job data from Redis
     * @param string $queue Queue name
     * @param ApplicationContext|null $context Application context for handler resolution
     */
    public function __construct(
        QueueDriverInterface $driver,
        array $rawData,
        string $queue,
        ?ApplicationContext $context = null
    ) {
        $this->driver = $driver;
        $this->rawData = $rawData;
        $this->queue = $queue;
        $this->context = $context;
        $this->payload = $rawData; // In Redis, the raw data is already the payload
    }

    /**
     * Get job UUID
     *
     * @return string Job UUID
     */
    public function getUuid(): string
    {
        return $this->rawData['uuid'];
    }

    /**
     * Get queue name
     *
     * @return string|null Queue name
     */
    public function getQueue(): ?string
    {
        return $this->queue;
    }

    /**
     * Get number of attempts
     *
     * @return int Attempt count
     */
    public function getAttempts(): int
    {
        return (int) ($this->rawData['attempts'] ?? 0);
    }

    /**
     * Get job payload
     *
     * @return array<string, mixed> Job data
     */
    public function getPayload(): array
    {
        return $this->payload;
    }

    /**
     * Get raw Redis data
     *
     * @return array<string, mixed> Raw data
     */
    public function getRawData(): array
    {
        return $this->rawData;
    }

    /**
     * Execute the job
     *
     * @return void
     * @throws \Exception On job failure
     */
    public function fire(): void
    {
        $payload = $this->verifiedPayload();
        $jobClass = $payload['job'] ?? null;

        if ($jobClass === null) {
            throw new \RuntimeException("Job payload has no job class");
        }

        // Create job instance (gated: must implement JobInterface)
        $job = $this->resolve($jobClass);

        // Execute job with data
        if (method_exists($job, 'handle')) {
            $job->handle($payload['data'] ?? []);
        } else {
            throw new \RuntimeException("Job class '{$jobClass}' must have a 'handle' method");
        }

        // A job that released itself (a scheduled retry) runs here without a driver, so its
        // release() reached no queue: carry it out on the queued job, with the delay it asked for.
        if (!$this->deleted && !$this->released && $job instanceof \Glueful\Queue\Job) {
            $delay = $job->requestedReleaseDelay();
            if ($delay !== null) {
                $this->release($delay);
            }
        }

        // Delete job after successful execution
        if (!$this->deleted && !$this->released) {
            $this->delete();
        }
    }

    /**
     * Resolve job class instance
     *
     * @param string $class Job class name
     * @return JobInterface Job instance
     */
    private function resolve(string $class): JobInterface
    {
        $payload = $this->verifiedPayload();
        return JobHandlerResolver::resolve($class, $payload['data'] ?? [], $this->context);
    }

    /**
     * Release job back to queue
     *
     * @param int $delay Delay in seconds
     * @return void
     */
    public function release(int $delay = 0): void
    {
        $this->driver->release($this, $delay);
        $this->released = true;
    }

    /**
     * Delete job from queue
     *
     * @return void
     */
    public function delete(): void
    {
        $this->driver->delete($this);
        $this->deleted = true;
    }

    /**
     * Handle job failure
     *
     * @param \Exception $exception Exception that caused failure
     * @return void
     */
    public function failed(\Exception $exception): void
    {
        // Mark job as failed in Redis
        $this->driver->failed($this, $exception);

        // Call failed method on job class if exists
        try {
            $payload = $this->verifiedPayload();
        } catch (\Throwable $e) {
            FrameworkLogger::for($this->context)->warning(
                'Skipping job failed handler for invalid payload',
                ['error' => $e->getMessage()]
            );
            return;
        }

        $jobClass = $payload['job'] ?? null;
        if ($jobClass !== null) {
            try {
                $this->resolve($jobClass)->failed($exception);
            } catch (\Throwable $e) {
                // Log but don't throw - job is already failed
                FrameworkLogger::for($this->context)->warning(
                    'Error in job failed handler',
                    ['job_class' => $jobClass, 'error' => $e->getMessage()]
                );
            }
        }
    }

    /**
     * Get maximum attempts allowed
     *
     * @return int Max attempts
     */
    public function getMaxAttempts(): int
    {
        try {
            $payload = $this->verifiedPayload();
        } catch (\Throwable) {
            return 1;
        }

        // A maxAttempts pushed with the data wins. Otherwise the handler's getMaxAttempts()
        // decides: the payload's default of 3 was written at push time without asking it.
        $data = $payload['data'] ?? null;
        if (is_array($data) && isset($data['maxAttempts']) && is_numeric($data['maxAttempts'])) {
            return (int) $data['maxAttempts'];
        }

        $jobClass = $payload['job'] ?? null;
        if (is_string($jobClass)) {
            try {
                return $this->resolve($jobClass)->getMaxAttempts();
            } catch (\Throwable) {
                // An unresolvable handler fails in fire(); fall back to the stored value.
            }
        }

        return (int) ($payload['maxAttempts'] ?? 3);
    }

    /**
     * Get job timeout
     *
     * @return int Timeout in seconds
     */
    public function getTimeout(): int
    {
        try {
            $payload = $this->verifiedPayload();
        } catch (\Throwable) {
            $payload = $this->payload;
        }

        return (int) ($payload['timeout'] ?? 60);
    }

    /**
     * Get batch UUID if part of batch
     *
     * @return string|null Batch UUID
     */
    public function getBatchUuid(): ?string
    {
        return $this->rawData['batchUuid'] ?? null;
    }

    /**
     * Check if job should be retried
     *
     * @return bool True if should retry
     */
    public function shouldRetry(): bool
    {
        return $this->getAttempts() < $this->getMaxAttempts();
    }

    /**
     * Get job priority
     *
     * @return int Priority level
     */
    public function getPriority(): int
    {
        return (int) ($this->rawData['priority'] ?? 0);
    }

    /**
     * Get job name for display
     *
     * @return string Display name
     */
    public function getName(): string
    {
        try {
            $payload = $this->verifiedPayload();
        } catch (\Throwable) {
            $payload = $this->payload;
        }

        return $payload['displayName'] ?? $payload['job'] ?? 'Unknown';
    }

    /**
     * Check if job has been deleted
     *
     * @return bool True if deleted
     */
    public function isDeleted(): bool
    {
        return $this->deleted;
    }

    /**
     * Check if job has been released
     *
     * @return bool True if released
     */
    public function isReleased(): bool
    {
        return $this->released;
    }

    /**
     * Get job creation timestamp
     *
     * @return int Unix timestamp
     */
    public function getCreatedAt(): int
    {
        return (int) ($this->rawData['pushedAt'] ?? time());
    }

    /**
     * Get when job was pushed
     *
     * @return int Unix timestamp
     */
    public function getPushedAt(): int
    {
        try {
            $payload = $this->verifiedPayload();
        } catch (\Throwable) {
            $payload = $this->payload;
        }

        return (int) ($payload['pushedAt'] ?? $this->getCreatedAt());
    }

    /**
     * Get when job becomes available
     *
     * @return int Unix timestamp
     */
    public function getAvailableAt(): int
    {
        return (int) ($this->rawData['availableAt'] ?? time());
    }

    /**
     * Get when job was reserved
     *
     * @return int|null Unix timestamp or null if not reserved
     */
    public function getReservedAt(): ?int
    {
        $reservedAt = $this->rawData['reservedAt'] ?? null;
        return $reservedAt !== null ? (int) $reservedAt : null;
    }

    /**
     * Check if job is delayed
     *
     * @return bool True if job is delayed
     */
    public function isDelayed(): bool
    {
        return $this->getAvailableAt() > time();
    }

    /**
     * Check if job is reserved
     *
     * @return bool True if job is reserved
     */
    public function isReserved(): bool
    {
        return $this->getReservedAt() !== null;
    }

    /**
     * Get job age in seconds
     *
     * @return int Age in seconds
     */
    public function getAge(): int
    {
        return time() - $this->getCreatedAt();
    }

    /**
     * Get time until job becomes available
     *
     * @return int Seconds until available (0 if already available)
     */
    public function getDelayRemaining(): int
    {
        return max(0, $this->getAvailableAt() - time());
    }

    /**
     * Set number of attempts
     *
     * @param int $attempts Number of attempts
     * @return void
     */
    public function setAttempts(int $attempts): void
    {
        $this->rawData['attempts'] = $attempts;
    }

    /**
     * Get job description
     *
     * @return string Job description
     */
    public function getDescription(): string
    {
        try {
            $payload = $this->verifiedPayload();
        } catch (\Throwable) {
            $payload = $this->payload;
        }

        return $payload['description'] ?? $this->getName();
    }

    /**
     * Get queue driver
     *
     * @return QueueDriverInterface|null Queue driver instance
     */
    public function getDriver(): ?QueueDriverInterface
    {
        return $this->driver;
    }

    /**
     * Set queue driver
     *
     * @param QueueDriverInterface $driver Queue driver instance
     * @return void
     */
    public function setDriver(QueueDriverInterface $driver): void
    {
        $this->driver = $driver;
    }

    /**
     * @return array<string, mixed>
     */
    private function verifiedPayload(): array
    {
        if ($this->verifiedPayload === null) {
            $this->verifiedPayload = (new QueuePayloadSigner($this->context))->verify($this->payload);
        }

        return $this->verifiedPayload;
    }
}
