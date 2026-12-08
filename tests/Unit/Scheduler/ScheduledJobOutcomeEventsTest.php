<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Scheduler;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Bootstrap\ConfigurationLoader;
use Glueful\Events\Scheduler\ScheduledJobFailed;
use Glueful\Events\Scheduler\ScheduledJobSucceeded;
use Glueful\Lock\LockInterface;
use Glueful\Lock\LockManagerInterface;
use Glueful\Scheduler\JobScheduler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Lock\Exception\LockConflictedException;

/**
 * Due, forced and single runs share one execution path: it takes the task's lock and dispatches
 * exactly one ScheduledJobSucceeded or ScheduledJobFailed per run, after the lock is released.
 */
final class ScheduledJobOutcomeEventsTest extends TestCase
{
    private string $base;
    private ApplicationContext $context;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/glueful-scheduler-outcome-' . uniqid('', true);
        mkdir($this->base . '/config', 0755, true);
        file_put_contents(
            $this->base . '/config/schedule.php',
            "<?php\nreturn " . var_export(['database_store' => false, 'jobs' => []], true) . ";\n"
        );
        $this->context = new ApplicationContext($this->base, 'testing');
        $this->context->setConfigLoader(new ConfigurationLoader($this->base, 'testing'));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    /** @return array<string, array{string}> */
    public static function paths(): array
    {
        return [
            'due' => ['due'],
            'due without lock manager' => ['due-nolock'],
            'forced' => ['forced'],
            'single' => ['single'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function lockedPaths(): array
    {
        return [
            'due' => ['due'],
            'forced' => ['forced'],
            'single' => ['single'],
        ];
    }

    private function recorder(): RecordingDispatcher
    {
        return new RecordingDispatcher();
    }

    private function scheduler(?LockManagerInterface $lock, ?EventDispatcherInterface $events): JobScheduler
    {
        return new OutcomeTestScheduler($lock, $this->context, $events);
    }

    /**
     * Run the scheduler along a path; returns ['ok' => bool, 'error' => ?string, 'skipped' => ?bool].
     *
     * @return array{ok: bool, error: ?string, skipped: ?bool}
     */
    private function runPath(string $path, JobScheduler $scheduler, string $name): array
    {
        if ($path === 'single') {
            try {
                $scheduler->runJob($name);
                return ['ok' => true, 'error' => null, 'skipped' => null];
            } catch (\Throwable $e) {
                return ['ok' => false, 'error' => $e->getMessage(), 'skipped' => null];
            }
        }
        $results = $path === 'forced' ? $scheduler->runAllJobs() : $scheduler->runDueJobs();
        self::assertCount(1, $results);
        return ['ok' => $results[0]['ok'], 'error' => $results[0]['error'], 'skipped' => $results[0]['skipped']];
    }

    private function lockFor(string $path, string $mode = TestLockManager::NORMAL): ?TestLockManager
    {
        return $path === 'due-nolock' ? null : new TestLockManager($mode);
    }

    #[DataProvider('paths')]
    public function testSuccessFiresOneSucceeded(string $path): void
    {
        $events = $this->recorder();
        $scheduler = $this->scheduler($this->lockFor($path), $events);
        $scheduler->register('* * * * *', static fn() => 'done', 'tidy', 'tidy-key');

        $result = $this->runPath($path, $scheduler, 'tidy');

        self::assertTrue($result['ok']);
        self::assertCount(1, $events->events);
        $event = $events->events[0];
        self::assertInstanceOf(ScheduledJobSucceeded::class, $event);
        self::assertSame('mem:tidy-key', $event->id);
        self::assertSame('tidy', $event->name);
        self::assertSame('* * * * *', $event->schedule);
        self::assertFalse($event->ambiguous);
        self::assertGreaterThanOrEqual($event->startedAt, $event->finishedAt);
        self::assertGreaterThanOrEqual(0.0, $event->durationMs);
    }

    #[DataProvider('paths')]
    public function testTaskFailureFiresOneFailedRun(string $path): void
    {
        $events = $this->recorder();
        $scheduler = $this->scheduler($this->lockFor($path), $events);
        $scheduler->register('* * * * *', static function (): never {
            throw new \RuntimeException('boom');
        }, 'tidy');

        $result = $this->runPath($path, $scheduler, 'tidy');

        self::assertFalse($result['ok']);
        self::assertSame('boom', $result['error']);
        self::assertCount(1, $events->events);
        $event = $events->events[0];
        self::assertInstanceOf(ScheduledJobFailed::class, $event);
        self::assertSame(ScheduledJobFailed::PHASE_RUN, $event->phase);
        self::assertSame('boom', $event->error);
        self::assertSame(\RuntimeException::class, $event->exceptionClass);
        self::assertNull($event->releaseError);
        self::assertSame('mem:tidy', $event->id);
    }

    #[DataProvider('lockedPaths')]
    public function testAcquireErrorFiresOneFailedAcquire(string $path): void
    {
        $events = $this->recorder();
        $scheduler = $this->scheduler(new TestLockManager(TestLockManager::ACQUIRE_ERROR), $events);
        $calls = 0;
        $scheduler->register('* * * * *', static function () use (&$calls) {
            $calls++;
        }, 'tidy');

        $result = $this->runPath($path, $scheduler, 'tidy');

        self::assertFalse($result['ok']);
        self::assertSame(0, $calls);
        self::assertCount(1, $events->events);
        $event = $events->events[0];
        self::assertInstanceOf(ScheduledJobFailed::class, $event);
        self::assertSame(ScheduledJobFailed::PHASE_ACQUIRE, $event->phase);
        self::assertSame('acquire failed', $event->error);
        self::assertNull($event->releaseError);
    }

    #[DataProvider('lockedPaths')]
    public function testReleaseFailureAfterSuccessFiresOneFailedRelease(string $path): void
    {
        $events = $this->recorder();
        $scheduler = $this->scheduler(new TestLockManager(TestLockManager::RELEASE_ERROR), $events);
        $calls = 0;
        $scheduler->register('* * * * *', static function () use (&$calls) {
            $calls++;
        }, 'tidy');

        $result = $this->runPath($path, $scheduler, 'tidy');

        self::assertFalse($result['ok']);
        self::assertSame(1, $calls);
        self::assertCount(1, $events->events);
        $event = $events->events[0];
        self::assertInstanceOf(ScheduledJobFailed::class, $event);
        self::assertSame(ScheduledJobFailed::PHASE_RELEASE, $event->phase);
        self::assertSame('release failed', $event->error);
        self::assertNull($event->releaseError);
    }

    #[DataProvider('lockedPaths')]
    public function testTaskFailureThenReleaseFailureFiresOneFailedRunWithReleaseError(string $path): void
    {
        $events = $this->recorder();
        $scheduler = $this->scheduler(new TestLockManager(TestLockManager::RELEASE_ERROR), $events);
        $scheduler->register('* * * * *', static function (): never {
            throw new \RuntimeException('boom');
        }, 'tidy');

        $result = $this->runPath($path, $scheduler, 'tidy');

        self::assertFalse($result['ok']);
        self::assertCount(1, $events->events);
        $event = $events->events[0];
        self::assertInstanceOf(ScheduledJobFailed::class, $event);
        self::assertSame(ScheduledJobFailed::PHASE_RUN, $event->phase);
        self::assertSame('boom', $event->error);
        self::assertSame(\RuntimeException::class, $event->exceptionClass);
        self::assertSame('release failed', $event->releaseError);
    }

    #[DataProvider('lockedPaths')]
    public function testLockConflictFiresNothing(string $path): void
    {
        $events = $this->recorder();
        $scheduler = $this->scheduler(new TestLockManager(TestLockManager::CONFLICT), $events);
        $calls = 0;
        $scheduler->register('* * * * *', static function () use (&$calls) {
            $calls++;
            return 'ran';
        }, 'tidy');

        if ($path === 'single') {
            self::assertNull($scheduler->runJob('tidy'));
            $outcome = $scheduler->runOnePublic($scheduler->getJobs()[0]);
            self::assertTrue($outcome['skipped']);
            self::assertTrue($outcome['ok']);
            self::assertNull($outcome['error']);
        } else {
            $result = $this->runPath($path, $scheduler, 'tidy');
            self::assertTrue($result['skipped']);
            self::assertTrue($result['ok']);
            self::assertNull($result['error']);
        }

        self::assertSame(0, $calls);
        self::assertSame([], $events->events);
    }

    public function testForcedRunSkipsTaskAlreadyRunningAndRunsTheRest(): void
    {
        $events = $this->recorder();
        $lock = new TestLockManager(TestLockManager::NORMAL, ['scheduler:job:first']);
        $scheduler = $this->scheduler($lock, $events);
        $ran = [];
        $scheduler->register('0 0 1 1 *', static function () use (&$ran) {
            $ran[] = 'first';
        }, 'first');
        $scheduler->register('0 0 1 1 *', static function () use (&$ran) {
            $ran[] = 'second';
        }, 'second');

        $results = $scheduler->runAllJobs();

        self::assertSame(
            [
                ['job' => 'first', 'ok' => true, 'error' => null, 'skipped' => true],
                ['job' => 'second', 'ok' => true, 'error' => null, 'skipped' => false],
            ],
            $results
        );
        self::assertSame(['second'], $ran);
        self::assertCount(1, $events->events);
        self::assertInstanceOf(ScheduledJobSucceeded::class, $events->events[0]);
        self::assertSame('second', $events->events[0]->name);
    }

    public function testThrowingListenerLeavesResultsAndOtherJobsAlone(): void
    {
        $events = new class implements EventDispatcherInterface {
            public int $calls = 0;

            public function dispatch(object $event): object
            {
                $this->calls++;
                throw new \LogicException('listener broke');
            }
        };
        $scheduler = $this->scheduler(new TestLockManager(), $events);
        $ran = [];
        $scheduler->register('* * * * *', static function () use (&$ran): never {
            $ran[] = 'fails';
            throw new \RuntimeException('boom');
        }, 'fails');
        $scheduler->register('* * * * *', static function () use (&$ran) {
            $ran[] = 'works';
        }, 'works');

        $results = $scheduler->runDueJobs();

        self::assertSame([false, true], array_column($results, 'ok'));
        self::assertSame('boom', $results[0]['error']);
        self::assertSame(['fails', 'works'], $ran);
        self::assertSame(2, $events->calls);
    }

    public function testNoDispatcherBoundStillRuns(): void
    {
        $scheduler = new JobScheduler(null, $this->context);
        $calls = 0;
        $scheduler->register('* * * * *', static function () use (&$calls) {
            $calls++;
        }, 'tidy');

        $results = $scheduler->runDueJobs();

        self::assertSame(1, $calls);
        self::assertSame([['job' => 'tidy', 'ok' => true, 'error' => null, 'skipped' => false]], $results);
    }

    public function testAmbiguousFlagIsCarried(): void
    {
        $events = $this->recorder();
        $scheduler = $this->scheduler(new TestLockManager(), $events);
        $scheduler->register('* * * * *', static fn() => null, 'x');
        $scheduler->register('* * * * *', static fn() => null, 'x');

        $scheduler->runDueJobs();

        self::assertCount(2, $events->events);
        foreach ($events->events as $event) {
            self::assertInstanceOf(ScheduledJobSucceeded::class, $event);
            self::assertTrue($event->ambiguous);
            self::assertSame('mem:x', $event->id);
        }
    }

    public function testRunJobRethrowsTheTasksOwnThrowable(): void
    {
        $e = new \DomainException('boom');
        $task = static function () use ($e): never {
            throw $e;
        };

        $plain = $this->scheduler(null, $this->recorder());
        $plain->register('* * * * *', $task, 'tidy');
        try {
            $plain->runJob('tidy');
            self::fail('runJob() did not rethrow');
        } catch (\Throwable $caught) {
            self::assertSame($e, $caught);
        }

        $events = $this->recorder();
        $locked = $this->scheduler(new TestLockManager(TestLockManager::RELEASE_ERROR), $events);
        $locked->register('* * * * *', $task, 'tidy');
        try {
            $locked->runJob('tidy');
            self::fail('runJob() did not rethrow');
        } catch (\Throwable $caught) {
            self::assertSame($e, $caught);
        }
        self::assertCount(1, $events->events);
        self::assertInstanceOf(ScheduledJobFailed::class, $events->events[0]);
        self::assertSame(\DomainException::class, $events->events[0]->exceptionClass);
        self::assertSame('release failed', $events->events[0]->releaseError);
    }
}

/**
 * Exposes runOne() and keeps the container from supplying a lock manager when none is passed.
 */
final class OutcomeTestScheduler extends JobScheduler
{
    public function __construct(
        ?LockManagerInterface $lockManager,
        ApplicationContext $context,
        ?EventDispatcherInterface $events
    ) {
        parent::__construct($lockManager, $context, $events);
        $this->lockManager = $lockManager;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    public function runOnePublic(array $job): array
    {
        return $this->runOne($job);
    }
}

final class RecordingDispatcher implements EventDispatcherInterface
{
    /** @var list<object> */
    public array $events = [];

    public function dispatch(object $event): object
    {
        $this->events[] = $event;
        return $event;
    }
}

/**
 * executeWithLock() double: runs normally, fails to acquire, conflicts, or fails on release.
 */
final class TestLockManager implements LockManagerInterface
{
    public const NORMAL = 'normal';
    public const ACQUIRE_ERROR = 'acquire';
    public const CONFLICT = 'conflict';
    public const RELEASE_ERROR = 'release';

    /**
     * @param list<string> $conflicts Resources that always conflict
     */
    public function __construct(
        private readonly string $mode = self::NORMAL,
        private readonly array $conflicts = []
    ) {
    }

    public function executeWithLock(string $resource, callable $callback, ?float $ttl = null): mixed
    {
        if ($this->mode === self::CONFLICT || in_array($resource, $this->conflicts, true)) {
            throw new LockConflictedException('held elsewhere');
        }
        if ($this->mode === self::ACQUIRE_ERROR) {
            throw new \RuntimeException('acquire failed');
        }
        if ($this->mode === self::RELEASE_ERROR) {
            try {
                $callback();
            } catch (\Throwable $task) {
                throw new \RuntimeException('release failed', 0, $task);
            }
            throw new \RuntimeException('release failed');
        }

        return $callback();
    }

    public function createLock(string $resource, ?float $ttl = null, ?bool $autoRelease = true): LockInterface
    {
        throw new \LogicException('not used');
    }

    public function acquireLock(string $resource, ?float $ttl = null): bool
    {
        throw new \LogicException('not used');
    }

    public function releaseLock(string $resource): bool
    {
        throw new \LogicException('not used');
    }

    public function isLocked(string $resource): bool
    {
        throw new \LogicException('not used');
    }

    public function waitAndExecute(
        string $resource,
        callable $callback,
        float $maxWait = 10.0,
        ?float $ttl = null
    ): mixed {
        throw new \LogicException('not used');
    }
}
