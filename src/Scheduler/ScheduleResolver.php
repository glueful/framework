<?php

declare(strict_types=1);

namespace Glueful\Scheduler;

/**
 * Decides which tasks exist and what each is called, from the stored rows and the `schedule.jobs`
 * config entries. Pure: no database, no logging, no side effects. The scheduler's constructor and
 * {@see JobScheduler::inventory()} both call it, so they cannot disagree.
 */
final class ScheduleResolver
{
    public static function memoryId(string $key): string
    {
        return 'mem:' . $key;
    }

    public static function storedId(string $name): string
    {
        return 'db:' . $name;
    }

    /**
     * @param list<array<string, mixed>>|null $storedRows All scheduled_jobs rows (enabled or not),
     *        oldest first per name; null when the database store is off
     * @param array<int, mixed> $configEntries The `schedule.jobs` entries
     * @return list<ResolvedJob>
     */
    public static function resolve(?array $storedRows, array $configEntries): array
    {
        $firstRow = [];
        foreach ($storedRows ?? [] as $row) {
            $firstRow[(string) $row['name']] ??= $row;
        }

        /** @var array<string, true> $claimed names a non-skipped persistent entry owns */
        $claimed = [];
        /** @var list<ResolvedJob> $fromConfig */
        $fromConfig = [];

        foreach ($configEntries as $index => $entry) {
            if (!is_array($entry) || (isset($entry['enabled']) && (bool) $entry['enabled'] === false)) {
                continue;
            }
            if (!isset($entry['name'], $entry['schedule'], $entry['handler_class'])) {
                continue;
            }
            if (!class_exists((string) $entry['handler_class'])) {
                continue;
            }

            $name = (string) $entry['name'];
            $schedule = (string) $entry['schedule'];

            if ($storedRows !== null && (bool) ($entry['persistence'] ?? false)) {
                $claimed[$name] = true;
                // A persistent entry replaces anything registered under its name before it.
                $fromConfig = array_values(array_filter(
                    $fromConfig,
                    static fn (ResolvedJob $job): bool => $job->name !== $name
                ));
                $row = $firstRow[$name] ?? null;
                if ($row !== null && !(bool) $row['is_enabled']) {
                    continue;
                }
                $fromConfig[] = new ResolvedJob(
                    self::storedId($name),
                    $name,
                    $schedule,
                    'config',
                    false,
                    true,
                    (int) $index,
                    $entry,
                    $row
                );
                continue;
            }

            $key = isset($entry['id']) && (string) $entry['id'] !== '' ? (string) $entry['id'] : $name;
            $fromConfig[] = new ResolvedJob(
                self::memoryId($key),
                $name,
                $schedule,
                'config',
                false,
                false,
                (int) $index,
                $entry,
                null
            );
        }

        $jobs = [];
        foreach ($storedRows ?? [] as $row) {
            $name = (string) $row['name'];
            if (isset($claimed[$name]) || !(bool) $row['is_enabled']) {
                continue;
            }
            $jobs[] = new ResolvedJob(
                self::storedId($name),
                $name,
                (string) $row['schedule'],
                'database',
                false,
                false,
                null,
                null,
                $row
            );
        }
        array_push($jobs, ...$fromConfig);

        return self::markAmbiguous($jobs);
    }

    /**
     * @param list<ResolvedJob> $jobs
     * @return list<ResolvedJob>
     */
    private static function markAmbiguous(array $jobs): array
    {
        $counts = [];
        foreach ($jobs as $job) {
            if (str_starts_with($job->id, 'mem:')) {
                $counts[$job->id] = ($counts[$job->id] ?? 0) + 1;
            }
        }

        return array_map(
            static fn (ResolvedJob $job): ResolvedJob => ($counts[$job->id] ?? 0) > 1
                ? new ResolvedJob(
                    $job->id,
                    $job->name,
                    $job->schedule,
                    $job->source,
                    true,
                    $job->persist,
                    $job->configIndex,
                    $job->config,
                    $job->row
                )
                : $job,
            $jobs
        );
    }
}
