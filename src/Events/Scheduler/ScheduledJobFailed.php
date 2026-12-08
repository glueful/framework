<?php

declare(strict_types=1);

namespace Glueful\Events\Scheduler;

use Glueful\Events\Contracts\BaseEvent;

/**
 * Scheduled Job Failed Event
 *
 * Dispatched once per scheduled-task run (due, forced or single) that failed, after the lock is
 * released. `phase` says where: `acquire` (the lock couldn't be taken; the task never ran), `run`
 * (the task threw; a release failure that followed is in `releaseError`) or `release` (the task
 * succeeded but releasing its lock failed). A lock conflict (the task is already running
 * elsewhere) is a skip, not a failure, and dispatches nothing.
 */
class ScheduledJobFailed extends BaseEvent
{
    public const PHASE_ACQUIRE = 'acquire';
    public const PHASE_RUN = 'run';
    public const PHASE_RELEASE = 'release';

    /**
     * @param string $id Stable task id (`db:{name}` or `mem:{key}`)
     * @param bool $ambiguous Another in-memory task shares the id
     * @param string $phase One of the PHASE_* constants
     * @param string $error Message of the failure the phase names
     * @param string $exceptionClass Class of that failure
     * @param string|null $releaseError Message of a release failure that followed a `run` failure
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $schedule,
        public readonly bool $ambiguous,
        public readonly \DateTimeImmutable $startedAt,
        public readonly \DateTimeImmutable $finishedAt,
        public readonly float $durationMs,
        public readonly string $phase,
        public readonly string $error,
        public readonly string $exceptionClass,
        public readonly ?string $releaseError
    ) {
        parent::__construct();
    }
}
