<?php

declare(strict_types=1);

namespace Glueful\Scheduler;

/**
 * One scheduled task as the scheduler sees it: the result of {@see ScheduleResolver::resolve()}.
 */
final class ResolvedJob
{
    /**
     * @param string $id Stable task id: `db:{name}` for a stored task, `mem:{key}` for an in-memory one
     * @param string $source `database` or `config`
     * @param bool $ambiguous True when another task shares this id
     * @param bool $persist True when running the scheduler must write this task to the store
     * @param int|null $configIndex Position in `schedule.jobs`; null for a stored row with no config entry
     * @param array<string, mixed>|null $config The `schedule.jobs` entry
     * @param array<string, mixed>|null $row The stored `scheduled_jobs` row
     * @param string|null $key The in-memory key (`mem:{key}`); null for a stored task
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $schedule,
        public readonly string $source,
        public readonly bool $ambiguous,
        public readonly bool $persist,
        public readonly ?int $configIndex,
        public readonly ?array $config,
        public readonly ?array $row,
        public readonly ?string $key = null,
    ) {
    }
}
