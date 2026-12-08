<?php

declare(strict_types=1);

namespace Glueful\Events\Scheduler;

use Glueful\Events\Contracts\BaseEvent;

/**
 * Scheduled Job Succeeded Event
 *
 * Dispatched once per scheduled-task run (due, forced or single) that ran to completion and
 * released its lock, after the lock is released.
 */
class ScheduledJobSucceeded extends BaseEvent
{
    /**
     * @param string $id Stable task id (`db:{name}` or `mem:{key}`)
     * @param bool $ambiguous Another in-memory task shares the id
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $schedule,
        public readonly bool $ambiguous,
        public readonly \DateTimeImmutable $startedAt,
        public readonly \DateTimeImmutable $finishedAt,
        public readonly float $durationMs
    ) {
        parent::__construct();
    }
}
