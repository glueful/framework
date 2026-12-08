<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Scheduler;

use Glueful\Scheduler\ResolvedJob;
use Glueful\Scheduler\ScheduleResolver;
use PHPUnit\Framework\TestCase;

final class ScheduleResolverTest extends TestCase
{
    /** @return array<string, mixed> */
    private function entry(string $name, array $extra = []): array
    {
        return array_merge([
            'name' => $name,
            'schedule' => '* * * * *',
            'handler_class' => \stdClass::class,
        ], $extra);
    }

    /** @return array<string, mixed> */
    private function row(string $name, bool $enabled = true, string $schedule = '0 3 * * *'): array
    {
        return [
            'uuid' => 'u-' . $name,
            'name' => $name,
            'schedule' => $schedule,
            'handler_class' => \stdClass::class,
            'is_enabled' => $enabled ? 1 : 0,
            'next_run' => '2026-01-01 03:00:00',
        ];
    }

    /**
     * @param list<ResolvedJob> $jobs
     * @return list<string>
     */
    private function ids(array $jobs): array
    {
        return array_map(static fn (ResolvedJob $j): string => $j->id, $jobs);
    }

    public function testStoredAndMemoryNamespacesNeverCollide(): void
    {
        $jobs = ScheduleResolver::resolve([$this->row('backup')], [$this->entry('backup')]);

        self::assertSame(['db:backup', 'mem:backup'], $this->ids($jobs));
        self::assertFalse($jobs[0]->ambiguous);
        self::assertFalse($jobs[1]->ambiguous);
    }

    public function testExplicitIdIsUsed(): void
    {
        $jobs = ScheduleResolver::resolve([], [$this->entry('backup', ['id' => 'nightly'])]);

        self::assertSame(['mem:nightly'], $this->ids($jobs));
    }

    public function testRemovingOneExplicitlyIdedDuplicateKeepsTheOthersId(): void
    {
        $a = $this->entry('x', ['id' => 'a']);
        $b = $this->entry('x', ['id' => 'b']);

        self::assertSame(['mem:a', 'mem:b'], $this->ids(ScheduleResolver::resolve([], [$a, $b])));
        self::assertSame(['mem:b'], $this->ids(ScheduleResolver::resolve([], [$b])));
    }

    public function testDuplicateKeysAreBothKeptAndMarkedAmbiguous(): void
    {
        $jobs = ScheduleResolver::resolve([], [$this->entry('x'), $this->entry('x')]);

        self::assertSame(['mem:x', 'mem:x'], $this->ids($jobs));
        self::assertTrue($jobs[0]->ambiguous);
        self::assertTrue($jobs[1]->ambiguous);
    }

    public function testDuplicateStoredRowsWithoutAConfigEntryAreAmbiguous(): void
    {
        $jobs = ScheduleResolver::resolve([$this->row('dup'), $this->row('dup'), $this->row('one')], []);

        self::assertSame(['db:dup', 'db:dup', 'db:one'], $this->ids($jobs));
        self::assertTrue($jobs[0]->ambiguous);
        self::assertTrue($jobs[1]->ambiguous);
        self::assertFalse($jobs[2]->ambiguous);
    }

    public function testMemoryEntryCarriesItsKeyAndStoredEntriesNone(): void
    {
        $jobs = ScheduleResolver::resolve(
            [$this->row('stored')],
            [$this->entry('named', ['id' => 'nightly']), $this->entry('plain'), $this->entry('p', ['persistence' => true])]
        );

        self::assertSame(['db:stored', 'mem:nightly', 'mem:plain', 'db:p'], $this->ids($jobs));
        self::assertSame([null, 'nightly', 'plain', null], array_map(static fn (ResolvedJob $j) => $j->key, $jobs));
    }

    public function testPersistentEntryWithEnabledRow(): void
    {
        $jobs = ScheduleResolver::resolve(
            [$this->row('p')],
            [$this->entry('p', ['persistence' => true, 'schedule' => '5 * * * *'])]
        );

        self::assertCount(1, $jobs);
        self::assertSame('db:p', $jobs[0]->id);
        self::assertSame('5 * * * *', $jobs[0]->schedule);
        self::assertTrue($jobs[0]->persist);
        self::assertSame('2026-01-01 03:00:00', $jobs[0]->row['next_run']);
        self::assertSame(0, $jobs[0]->configIndex);
    }

    public function testPersistentEntryWithDisabledRowIsExcluded(): void
    {
        $jobs = ScheduleResolver::resolve(
            [$this->row('p', false)],
            [$this->entry('p', ['persistence' => true])]
        );

        self::assertSame([], $jobs);
    }

    public function testPersistentEntryWithNoRowYetIsIncluded(): void
    {
        $jobs = ScheduleResolver::resolve([], [$this->entry('p', ['persistence' => true])]);

        self::assertSame(['db:p'], $this->ids($jobs));
        self::assertTrue($jobs[0]->persist);
        self::assertNull($jobs[0]->row);
    }

    public function testSkippedPersistentEntryLeavesItsRowAlone(): void
    {
        $jobs = ScheduleResolver::resolve(
            [$this->row('p')],
            [$this->entry('p', ['persistence' => true, 'enabled' => false])]
        );

        self::assertSame(['db:p'], $this->ids($jobs));
        self::assertSame('database', $jobs[0]->source);
        self::assertFalse($jobs[0]->persist);
        self::assertSame('0 3 * * *', $jobs[0]->schedule);
    }

    public function testStoredRowWithoutConfigEntryIsIncluded(): void
    {
        $jobs = ScheduleResolver::resolve([$this->row('orphan'), $this->row('off', false)], []);

        self::assertSame(['db:orphan'], $this->ids($jobs));
        self::assertSame('database', $jobs[0]->source);
        self::assertNull($jobs[0]->configIndex);
        self::assertNull($jobs[0]->config);
    }

    public function testPersistentEntryReplacesEarlierInMemoryEntryOfSameName(): void
    {
        $jobs = ScheduleResolver::resolve(
            [],
            [$this->entry('p'), $this->entry('p', ['persistence' => true])]
        );

        self::assertSame(['db:p'], $this->ids($jobs));
    }

    public function testStoreOffSkipsStoredRows(): void
    {
        $jobs = ScheduleResolver::resolve(null, [$this->entry('a')]);

        self::assertSame(['mem:a'], $this->ids($jobs));
    }

    public function testStoreOffResolvesPersistentEntryInMemory(): void
    {
        $jobs = ScheduleResolver::resolve(null, [$this->entry('prune', ['persistence' => true])]);

        self::assertCount(1, $jobs);
        self::assertSame('mem:prune', $jobs[0]->id);
        self::assertFalse($jobs[0]->persist);
        self::assertSame('config', $jobs[0]->source);
    }

    public function testLiteralNameThatLooksLikeAnIdDoesNotCollide(): void
    {
        $jobs = ScheduleResolver::resolve([], [$this->entry('mem:x'), $this->entry('x')]);

        self::assertSame(['mem:mem:x', 'mem:x'], $this->ids($jobs));
        self::assertFalse($jobs[0]->ambiguous);
    }

    public function testInvalidEntriesAreSkipped(): void
    {
        $jobs = ScheduleResolver::resolve(null, [
            $this->entry('off', ['enabled' => false]),
            ['name' => 'nohandler', 'schedule' => '* * * * *'],
            $this->entry('ghost', ['handler_class' => 'No\\Such\\Class']),
            $this->entry('ok'),
        ]);

        self::assertSame(['mem:ok'], $this->ids($jobs));
        self::assertSame(3, $jobs[0]->configIndex);
    }
}
