<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Scheduler;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Database\Execution\QueryExecutor;
use Glueful\Framework;
use Glueful\Queue\Job;
use Glueful\Routing\RouteManifest;
use Glueful\Scheduler\JobScheduler;
use PHPUnit\Framework\TestCase;

final class JobSchedulerInventoryTest extends TestCase
{
    private string $appPath;
    private ApplicationContext $context;
    /** @var list<string> */
    private array $captured = [];

    protected function setUp(): void
    {
        RouteManifest::reset();
        InventoryLoggingScheduler::$logs = [];
        InventoryRecordingJob::$runs = [];
        $this->appPath = sys_get_temp_dir() . '/glueful-sched-inventory-' . uniqid('', true);
        mkdir($this->appPath . '/config', 0755, true);
    }

    protected function tearDown(): void
    {
        QueryExecutor::clearQueryInterceptors();
        exec('rm -rf ' . escapeshellarg($this->appPath));
    }

    /**
     * @param list<array<string, mixed>> $jobs
     */
    private function boot(array $jobs, bool $store = true, bool $migrate = true): void
    {
        $files = [
            'app' => "['name' => 'T', 'version_full' => '1.0.0', 'env' => 'testing', 'debug' => true, "
                . "'key' => 'test-scheduler-signing-key']",
            'database' => "['engine' => 'sqlite', 'sqlite' => ['primary' => '" . $this->appPath . "/s.sqlite'], "
                . "'pooling' => ['enabled' => false]]",
            'cache' => "['enabled' => true, 'default' => 'array', 'stores' => ['array' => ['driver' => 'array']]]",
            'security' => "['csrf' => ['enabled' => false]]",
            'session' => "['jwt_key' => 'test']",
            'schedule' => var_export(['database_store' => $store, 'jobs' => $jobs], true),
        ];
        foreach ($files as $name => $body) {
            file_put_contents("{$this->appPath}/config/{$name}.php", "<?php\nreturn {$body};\n");
        }
        $this->context = Framework::create($this->appPath)->boot(allowReboot: true)->getContext();

        if ($migrate) {
            require_once dirname(__DIR__, 3) . '/migrations/scheduler/001_CreateScheduledJobsTables.php';
            (new \Glueful\Migrations\Scheduler\CreateScheduledJobsTables())
                ->up(Connection::fromContext($this->context)->getSchemaBuilder());
        }
    }

    /** @return array<string, mixed> */
    private function entry(string $name, array $extra = []): array
    {
        return array_merge([
            'name' => $name,
            'schedule' => '* * * * *',
            'handler_class' => InventoryRecordingJob::class,
        ], $extra);
    }

    private function insertRow(
        string $name,
        bool $enabled = true,
        string $schedule = '* * * * *',
        ?string $uuid = null
    ): void {
        Connection::fromContext($this->context)->table('scheduled_jobs')->insert([
            'uuid' => $uuid ?? 'uuid-' . $name,
            'name' => $name,
            'schedule' => $schedule,
            'handler_class' => InventoryRecordingJob::class,
            'is_enabled' => $enabled ? 1 : 0,
            'next_run' => date('Y-m-d H:i:s'),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Capture every statement the query executor runs. The scheduler reaches the database only
     * through the query builder (no raw getPDO() use), so the executor's interceptor sees all of it.
     */
    private function startCapture(): void
    {
        $this->captured = [];
        QueryExecutor::clearQueryInterceptors();
        QueryExecutor::addQueryInterceptorCallback(function (string $sql): void {
            $this->captured[] = $sql;
        });
    }

    /** @return list<string> */
    private function captured(): array
    {
        QueryExecutor::clearQueryInterceptors();

        return $this->captured;
    }

    private function construct(): JobScheduler
    {
        ob_start();
        try {
            return new InventoryLoggingScheduler(null, $this->context);
        } finally {
            ob_end_clean();
        }
    }

    public function testInventoryAndConstructedSchedulerAgree(): void
    {
        $this->boot([
            $this->entry('replaced'),
            $this->entry('replaced', ['persistence' => true]),
            $this->entry('mem_job'),
            $this->entry('twin'),
            $this->entry('twin'),
            $this->entry('named', ['id' => 'explicit']),
            $this->entry('persist_new', ['persistence' => true]),
            $this->entry('persist_row', ['persistence' => true]),
            $this->entry('persist_off', ['persistence' => true]),
            $this->entry('skipped', ['persistence' => true, 'enabled' => false]),
        ]);
        $this->insertRow('persist_row');
        $this->insertRow('persist_off', false);
        $this->insertRow('skipped');
        $this->insertRow('orphan');
        $this->insertRow('orphan_off', false);

        $jobs = $this->assertInventoryMatchesConstruction();

        self::assertSame(
            [
                'db:orphan', 'db:persist_new', 'db:persist_row', 'db:replaced', 'db:skipped',
                'mem:explicit', 'mem:mem_job', 'mem:twin', 'mem:twin',
            ],
            $this->sorted(array_column($jobs, 'id'))
        );
        self::assertSame(2, count(array_filter($jobs, static fn ($j) => $j['ambiguous'])));
    }

    public function testInventoryAndConstructedSchedulerAgreeWithStoreOff(): void
    {
        $this->boot([
            $this->entry('replaced'),
            $this->entry('replaced', ['persistence' => true]),
            $this->entry('mem_job'),
            $this->entry('twin'),
            $this->entry('twin'),
            $this->entry('named', ['id' => 'explicit']),
            $this->entry('persist_new', ['persistence' => true]),
            $this->entry('skipped', ['persistence' => true, 'enabled' => false]),
        ], false, false);

        $jobs = $this->assertInventoryMatchesConstruction();

        self::assertSame(
            [
                'mem:explicit', 'mem:mem_job', 'mem:persist_new', 'mem:replaced', 'mem:replaced',
                'mem:twin', 'mem:twin',
            ],
            $this->sorted(array_column($jobs, 'id'))
        );
        self::assertSame(4, count(array_filter($jobs, static fn ($j) => $j['ambiguous'])));
    }

    public function testDuplicateStoredRowsWithoutAConfigEntryAreAmbiguous(): void
    {
        $this->boot([]);
        $this->insertRow('dup', true, '* * * * *', 'uuid-dup-1');
        $this->insertRow('dup', true, '* * * * *', 'uuid-dup-2');
        $this->insertRow('single');

        $jobs = $this->assertInventoryMatchesConstruction();

        self::assertSame(
            ['db:dup:true', 'db:dup:true', 'db:single:false'],
            $this->sorted(array_map(
                static fn ($j) => $j['id'] . ':' . var_export($j['ambiguous'], true),
                $jobs
            ))
        );
        $warnings = array_values(array_filter(
            InventoryLoggingScheduler::$logs,
            static fn (array $l) => $l[1] === 'Scheduled jobs share an id'
        ));
        self::assertCount(1, $warnings);
        self::assertSame('warning', $warnings[0][0]);
        self::assertSame(['id' => 'db:dup', 'names' => ['dup', 'dup']], $warnings[0][2]);
    }

    public function testPersistentEntryCollapsesDuplicateRowsToOneUnflaggedTask(): void
    {
        $this->boot([$this->entry('dup', ['persistence' => true])]);
        $this->insertRow('dup', true, '* * * * *', 'uuid-dup-1');
        $this->insertRow('dup', true, '* * * * *', 'uuid-dup-2');

        $jobs = $this->assertInventoryMatchesConstruction();

        self::assertSame(['db:dup'], array_column($jobs, 'id'));
        self::assertFalse($jobs[0]['ambiguous']);
        self::assertSame([], array_filter(
            InventoryLoggingScheduler::$logs,
            static fn (array $l) => $l[1] === 'Scheduled jobs share an id'
        ));
    }

    public function testDisabledFirstRowOfAPersistentEntryDropsItsEnabledDuplicates(): void
    {
        $this->boot([$this->entry('x', ['persistence' => true]), $this->entry('other')]);
        $this->insertRow('x', false, '* * * * *', 'uuid-x-1');
        $this->insertRow('x', true, '* * * * *', 'uuid-x-2');

        $this->startCapture();
        $inventory = JobScheduler::inventory($this->context);
        $inventorySql = implode("\n", $this->captured());
        self::assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE)\b/i', $inventorySql);

        $jobs = $this->assertInventoryMatchesConstruction();

        self::assertSame(['mem:other'], array_map(static fn ($j) => $j->id, $inventory));
        self::assertSame(['mem:other'], array_column($jobs, 'id'));
        self::assertSame([], array_filter(
            InventoryLoggingScheduler::$logs,
            static fn (array $l) => $l[1] === 'Scheduled jobs share an id'
        ));
        $rows = Connection::fromContext($this->context)->table('scheduled_jobs')
            ->select(['uuid', 'is_enabled'])->where('name', 'x')->get();
        self::assertCount(1, $rows);
        self::assertSame('uuid-x-1', $rows[0]['uuid']);
        self::assertSame(0, (int) $rows[0]['is_enabled']);
    }

    public function testDisabledPersistentEntryLeavesALaterInMemoryEntryOfTheSameName(): void
    {
        $this->boot([$this->entry('x', ['persistence' => true]), $this->entry('x')]);
        $this->insertRow('x', false);

        $jobs = $this->assertInventoryMatchesConstruction();

        self::assertSame(['mem:x'], array_column($jobs, 'id'));
        self::assertFalse($jobs[0]['ambiguous']);
    }

    public function testRegisterInDatabaseRecomputesTheAmbiguityOfRemovedTasks(): void
    {
        $this->boot([]);
        $scheduler = $this->construct();
        $scheduler->register('* * * * *', static fn () => 1, 'a', 'k');
        $scheduler->register('* * * * *', static fn () => 2, 'b', 'k');
        self::assertSame([true, true], array_column($scheduler->getJobs(), 'ambiguous'));

        $scheduler->registerInDatabase('b', '* * * * *', InventoryRecordingJob::class);

        $byName = array_column($scheduler->getJobs(), null, 'name');
        self::assertSame('mem:k', $byName['a']['id']);
        self::assertFalse($byName['a']['ambiguous']);
        self::assertSame('db:b', $byName['b']['id']);
        self::assertFalse($byName['b']['ambiguous']);
    }

    /**
     * Construct a scheduler and check its tasks match inventory(): the same ids and flags.
     *
     * @return list<array<string, mixed>> The constructed scheduler's jobs
     */
    private function assertInventoryMatchesConstruction(): array
    {
        $inventory = JobScheduler::inventory($this->context);
        $jobs = $this->construct()->getJobs();

        self::assertSame(
            $this->sorted(array_map(static fn ($j) => $j->id, $inventory)),
            $this->sorted(array_column($jobs, 'id'))
        );
        self::assertSame(
            $this->sorted(array_map(static fn ($j) => $j->id . ':' . var_export($j->ambiguous, true), $inventory)),
            $this->sorted(array_map(static fn ($j) => $j['id'] . ':' . var_export($j['ambiguous'], true), $jobs))
        );

        return $jobs;
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        sort($values);
        return $values;
    }

    public function testInventoryWritesNothing(): void
    {
        $this->boot([
            $this->entry('fresh', ['persistence' => true]),
            $this->entry('changed', ['persistence' => true, 'schedule' => '5 4 * * *']),
            $this->entry('mem_job'),
        ]);
        $this->insertRow('changed', true, '* * * * *');

        $this->startCapture();
        JobScheduler::inventory($this->context);
        $readOnly = $this->captured();

        self::assertNotSame([], $readOnly, 'the capture saw the inventory read');
        foreach ($readOnly as $sql) {
            $stripped = ltrim((string) preg_replace('~(--[^\n]*\n|/\*.*?\*/)~s', '', $sql));
            self::assertMatchesRegularExpression('/^(SELECT|PRAGMA)\b/i', $stripped, $sql);
            self::assertDoesNotMatchRegularExpression('/FOR\s+UPDATE/i', $sql);
        }

        $this->startCapture();
        $this->construct();
        $writes = implode("\n", $this->captured());
        self::assertMatchesRegularExpression('/\bINSERT\b/i', $writes, 'the capture sees writes');
        self::assertMatchesRegularExpression('/\bUPDATE\b/i', $writes, 'the capture sees writes');
    }

    public function testInventoryThrowsWhenStoredRowsCannotBeRead(): void
    {
        $this->boot([$this->entry('a')]);
        Connection::fromContext($this->context)->getPDO()->exec('DROP TABLE scheduled_jobs');

        $this->expectException(\RuntimeException::class);
        JobScheduler::inventory($this->context);
    }

    public function testInventoryWithStoreOffListsConfigJobs(): void
    {
        $this->boot([$this->entry('plain'), $this->entry('prune', ['persistence' => true])], false, false);

        $ids = array_map(static fn ($j) => $j->id, JobScheduler::inventory($this->context));

        self::assertSame(['mem:plain', 'mem:prune'], $ids);
    }

    public function testExecutionWithStoreOffRunsPersistentEntryWithoutTheTable(): void
    {
        $this->boot([$this->entry('prune', ['persistence' => true])], false, false);

        $this->startCapture();
        $scheduler = $this->construct();
        ob_start();
        try {
            $results = $scheduler->runDueJobs();
        } finally {
            ob_end_clean();
        }
        $sql = implode("\n", $this->captured());

        self::assertSame([['job' => 'prune', 'ok' => true, 'error' => null, 'skipped' => false]], $results);
        self::assertSame(['mem:prune'], array_column($scheduler->getJobs(), 'id'));
        self::assertSame(1, count(InventoryRecordingJob::$runs));
        self::assertStringNotContainsString('scheduled_jobs', $sql);
        $warnings = array_filter(
            InventoryLoggingScheduler::$logs,
            static fn (array $l) => $l[1] === 'Scheduled job persistence ignored: the database store is off'
        );
        self::assertCount(1, $warnings);
        self::assertSame(['job' => 'prune'], array_values($warnings)[0][2]);
    }

    public function testRegisterWarnsOnRepeatedKey(): void
    {
        $this->boot([]);
        $scheduler = $this->construct();
        $scheduler->register('* * * * *', static fn () => 1, 'x');
        $scheduler->register('* * * * *', static fn () => 2, 'x');

        $jobs = $scheduler->getJobs();
        self::assertCount(2, $jobs);
        self::assertTrue($jobs[0]['ambiguous']);
        self::assertTrue($jobs[1]['ambiguous']);
        $warnings = array_values(array_filter(
            InventoryLoggingScheduler::$logs,
            static fn (array $l) => $l[1] === 'Scheduled jobs share an id'
        ));
        self::assertCount(1, $warnings);
        self::assertSame('warning', $warnings[0][0]);
        self::assertSame(['id' => 'mem:x', 'names' => ['x', 'x']], $warnings[0][2]);
    }

    public function testDisabledPersistentRowIsStillRefreshedButNotRunnable(): void
    {
        $this->boot([$this->entry('off', ['persistence' => true, 'schedule' => '5 4 * * *'])]);
        $this->insertRow('off', false, '* * * * *');
        Connection::fromContext($this->context)->table('scheduled_jobs')
            ->where('name', 'off')->update(['handler_class' => 'Old\\Handler']);

        $this->startCapture();
        self::assertSame([], JobScheduler::inventory($this->context));
        $inventorySql = implode("\n", $this->captured());
        self::assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE)\b/i', $inventorySql);

        $scheduler = $this->construct();

        self::assertSame([], $scheduler->getJobs());
        $rows = Connection::fromContext($this->context)->table('scheduled_jobs')
            ->select(['schedule', 'handler_class', 'is_enabled'])->where('name', 'off')->get();
        self::assertCount(1, $rows);
        self::assertSame('5 4 * * *', $rows[0]['schedule']);
        self::assertSame(InventoryRecordingJob::class, $rows[0]['handler_class']);
        self::assertSame(0, (int) $rows[0]['is_enabled']);
    }

    public function testASubclassOverridingLoadJobsFromDatabaseControlsStoredJobs(): void
    {
        $this->boot([]);
        $this->insertRow('orphan');

        ob_start();
        try {
            $plain = new InventoryLoggingScheduler(null, $this->context);
            $silenced = new InventorySilencedScheduler(null, $this->context);
        } finally {
            ob_end_clean();
        }

        self::assertSame(['db:orphan'], array_column($plain->getJobs(), 'id'));
        self::assertSame([], $silenced->getJobs());
    }

    public function testOnlyAnExplicitFalseTurnsTheStoreOff(): void
    {
        $this->boot([]);
        file_put_contents(
            $this->appPath . '/config/schedule.php',
            "<?php\nreturn ['database_store' => null, 'jobs' => []];\n"
        );
        $this->context = Framework::create($this->appPath)->boot(allowReboot: true)->getContext();
        $this->insertRow('orphan');

        self::assertSame(['db:orphan'], array_column($this->construct()->getJobs(), 'id'));
        self::assertSame(['db:orphan'], array_map(static fn ($j) => $j->id, JobScheduler::inventory($this->context)));
    }

    public function testRunJobStillRunsFirstNameMatch(): void
    {
        $this->boot([]);
        $scheduler = $this->construct();
        $scheduler->register('* * * * *', static fn () => 'first', 'x');
        $scheduler->register('* * * * *', static fn () => 'second', 'x');

        self::assertSame('first', $scheduler->runJob('x'));
    }
}

final class InventoryLoggingScheduler extends JobScheduler
{
    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
    public static array $logs = [];

    protected function log(string $message, string $level = 'info', array $context = []): void
    {
        self::$logs[] = [$level, $message, $context];
    }
}

final class InventorySilencedScheduler extends JobScheduler
{
    protected function loadJobsFromDatabase(): void
    {
    }
}

final class InventoryRecordingJob extends Job
{
    /** @var list<array<string, mixed>> */
    public static array $runs = [];

    public function handle(): void
    {
        self::$runs[] = [];
    }
}
