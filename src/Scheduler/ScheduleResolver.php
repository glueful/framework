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
     * Whether a `schedule.jobs` entry is switched on: an array not marked `enabled => false`.
     * An entry that isn't is skipped without a warning.
     *
     * @phpstan-assert-if-true array<string, mixed> $entry
     */
    public static function isActiveEntry(mixed $entry): bool
    {
        return is_array($entry) && !(isset($entry['enabled']) && (bool) $entry['enabled'] === false);
    }

    /**
     * @param array<string, mixed> $entry
     */
    public static function hasRequiredFields(array $entry): bool
    {
        return isset($entry['name'], $entry['schedule'], $entry['handler_class']);
    }

    /**
     * @param array<string, mixed> $entry An entry with the required fields
     */
    public static function handlerExists(array $entry): bool
    {
        return class_exists((string) $entry['handler_class']);
    }

    /**
     * Whether a `schedule.jobs` entry becomes a task: active, complete, and its handler class exists.
     *
     * @phpstan-assert-if-true array<string, mixed> $entry
     */
    public static function isUsableEntry(mixed $entry): bool
    {
        return self::isActiveEntry($entry) && self::hasRequiredFields($entry) && self::handlerExists($entry);
    }

    /**
     * @param array<string, mixed> $entry
     */
    public static function isPersistentEntry(array $entry): bool
    {
        return (bool) ($entry['persistence'] ?? false);
    }

    /**
     * The first stored row for each name (rows are read oldest first): the one a persistent
     * entry updates and whose `is_enabled` decides whether it runs.
     *
     * @param list<array<string, mixed>>|null $storedRows
     * @return array<string, array<string, mixed>>
     */
    public static function firstRowsByName(?array $storedRows): array
    {
        $first = [];
        foreach ($storedRows ?? [] as $row) {
            $first[(string) $row['name']] ??= $row;
        }

        return $first;
    }

    /**
     * Whether the first stored row for `$name` exists and is disabled.
     *
     * @param array<string, array<string, mixed>> $firstRows From {@see firstRowsByName()}
     */
    public static function isDisabledByRow(array $firstRows, string $name): bool
    {
        return isset($firstRows[$name]) && !(bool) $firstRows[$name]['is_enabled'];
    }

    /**
     * @param list<array<string, mixed>>|null $storedRows All scheduled_jobs rows (enabled or not),
     *        oldest first per name; null when the database store is off
     * @param array<int, mixed> $configEntries The `schedule.jobs` entries
     * @return list<ResolvedJob>
     */
    public static function resolve(?array $storedRows, array $configEntries): array
    {
        $firstRow = self::firstRowsByName($storedRows);

        /** @var array<string, true> $claimed names a non-skipped persistent entry owns */
        $claimed = [];
        /** @var list<ResolvedJob> $fromConfig */
        $fromConfig = [];

        foreach ($configEntries as $index => $entry) {
            if (!self::isUsableEntry($entry)) {
                continue;
            }

            $name = (string) $entry['name'];
            $schedule = (string) $entry['schedule'];

            if ($storedRows !== null && self::isPersistentEntry($entry)) {
                $claimed[$name] = true;
                // A persistent entry replaces anything registered under its name before it.
                $fromConfig = array_values(array_filter(
                    $fromConfig,
                    static fn (ResolvedJob $job): bool => $job->name !== $name
                ));
                if (self::isDisabledByRow($firstRow, $name)) {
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
                    $firstRow[$name] ?? null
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
                null,
                $key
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
     * Mark every task whose id another task shares: two in-memory tasks with one key, or two
     * enabled stored rows with one name and no persistent entry to collapse them.
     *
     * @param list<ResolvedJob> $jobs
     * @return list<ResolvedJob>
     */
    private static function markAmbiguous(array $jobs): array
    {
        $counts = [];
        foreach ($jobs as $job) {
            $counts[$job->id] = ($counts[$job->id] ?? 0) + 1;
        }

        return array_map(
            static fn (ResolvedJob $job): ResolvedJob => $counts[$job->id] > 1
                ? new ResolvedJob(
                    $job->id,
                    $job->name,
                    $job->schedule,
                    $job->source,
                    true,
                    $job->persist,
                    $job->configIndex,
                    $job->config,
                    $job->row,
                    $job->key
                )
                : $job,
            $jobs
        );
    }
}
