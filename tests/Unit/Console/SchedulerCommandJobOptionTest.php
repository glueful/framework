<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Console;

use Glueful\Application;
use Glueful\Console\Commands\Queue\SchedulerCommand;
use Glueful\Framework;
use Glueful\Lock\LockInterface;
use Glueful\Lock\LockManagerInterface;
use Glueful\Routing\RouteManifest;
use Glueful\Scheduler\JobScheduler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\Exception\LockConflictedException;

/**
 * `queue:scheduler run --job=<id>` runs one task, matched by its id only.
 */
final class SchedulerCommandJobOptionTest extends TestCase
{
    private string $appPath;
    private Application $app;

    protected function setUp(): void
    {
        RouteManifest::reset();
        $this->appPath = sys_get_temp_dir() . '/glueful-sched-job-' . uniqid('', true);
        $cfg = $this->appPath . '/config';
        mkdir($cfg, 0755, true);
        $files = [
            'app' => "['name' => 'T', 'version_full' => '1.0.0', 'env' => 'testing', 'debug' => true]",
            'database' => "['engine' => 'sqlite', 'sqlite' => ['primary' => '" . $this->appPath . "/s.sqlite'], "
                . "'pooling' => ['enabled' => false]]",
            'cache' => "['enabled' => true, 'default' => 'array', 'stores' => ['array' => ['driver' => 'array']]]",
            'security' => "['csrf' => ['enabled' => false]]",
            'session' => "['jwt_key' => 'test']",
            'schedule' => "['database_store' => false, 'jobs' => []]",
        ];
        foreach ($files as $name => $body) {
            file_put_contents("{$cfg}/{$name}.php", "<?php\nreturn {$body};\n");
        }
        $this->app = Framework::create($this->appPath)->boot(allowReboot: true);
        JobSchedulerDouble::$ran = [];
        JobSchedulerDouble::$lockConflict = false;
        ConflictingLockManager::$resources = [];
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->appPath));
    }

    private function tester(): CommandTester
    {
        $command = new class ($this->app->getContainer(), $this->app->getContext()) extends SchedulerCommand {
            protected function createScheduler(?LockManagerInterface $lockManager): JobScheduler
            {
                return new JobSchedulerDouble($lockManager, $this->getContext());
            }
        };
        return new CommandTester($command);
    }

    public function testExitCodes(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'run', '--job' => 'mem:good']));
        self::assertContains('good', JobSchedulerDouble::$ran);
        self::assertStringContainsString('✓ good', $tester->getDisplay());

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'run', '--job' => 'mem:bad']));
        self::assertStringContainsString('✗ bad: boom', $tester->getDisplay());

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'run', '--job' => 'mem:nope']));
        self::assertStringContainsString('No scheduled task has the id mem:nope', $tester->getDisplay());

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'run', '--job' => 'mem:twin']));
        self::assertStringContainsString('is shared by more than one task', $tester->getDisplay());
        self::assertNotContains('twin', JobSchedulerDouble::$ran);
    }

    public function testJobOptionDoesNotMatchName(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'run', '--job' => 'backup']));
        self::assertNotContains('backup', JobSchedulerDouble::$ran);
        self::assertStringContainsString('No scheduled task has the id backup', $tester->getDisplay());
    }

    public function testASkippedRunPrintsAlreadyRunning(): void
    {
        JobSchedulerDouble::$lockConflict = true;
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'run', '--job' => 'mem:good']));
        self::assertStringContainsString('already running', $tester->getDisplay());
        self::assertStringNotContainsString('✓ good', $tester->getDisplay());
    }

    public function testARealLockConflictPrintsAlreadyRunning(): void
    {
        $command = new class ($this->app->getContainer(), $this->app->getContext()) extends SchedulerCommand {
            protected function createScheduler(?LockManagerInterface $lockManager): JobScheduler
            {
                return new JobSchedulerDouble(new ConflictingLockManager(), $this->getContext());
            }
        };
        $tester = new CommandTester($command);

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'run', '--job' => 'mem:good']));
        self::assertStringContainsString('good: already running', $tester->getDisplay());
        self::assertStringNotContainsString('✓ good', $tester->getDisplay());
        self::assertSame([], JobSchedulerDouble::$ran);
        self::assertSame(['scheduler:job:good'], ConflictingLockManager::$resources);
    }

    public function testALockManagerThatNeverRunsTheTaskPrintsDidNotRun(): void
    {
        $command = new class ($this->app->getContainer(), $this->app->getContext()) extends SchedulerCommand {
            protected function createScheduler(?LockManagerInterface $lockManager): JobScheduler
            {
                return new JobSchedulerDouble(new ConflictingLockManager(true), $this->getContext());
            }
        };
        $tester = new CommandTester($command);

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'run', '--job' => 'mem:good']));
        self::assertStringContainsString(
            'good: did not run (the lock manager did not run it)',
            $tester->getDisplay()
        );
        self::assertStringNotContainsString('already running', $tester->getDisplay());
        self::assertStringNotContainsString('✓ good', $tester->getDisplay());
        self::assertSame([], JobSchedulerDouble::$ran);
    }

    public function testJobAndForceTogetherAreRefused(): void
    {
        $tester = $this->tester();

        self::assertSame(
            Command::FAILURE,
            $tester->execute(['action' => 'run', '--job' => 'mem:good', '--force' => true])
        );
        self::assertStringContainsString('--job and --force cannot be used together.', $tester->getDisplay());
        self::assertSame([], JobSchedulerDouble::$ran);
    }

    public function testDryRunResolvesTheId(): void
    {
        $tester = $this->tester();

        foreach (['backup', 'mem:nope', 'mem:twin'] as $id) {
            self::assertSame(
                Command::FAILURE,
                $tester->execute(['action' => 'run', '--job' => $id, '--dry-run' => true]),
                $id
            );
            self::assertStringNotContainsString('Would run', $tester->getDisplay());
        }

        self::assertSame(
            Command::SUCCESS,
            $tester->execute(['action' => 'run', '--job' => 'mem:good', '--dry-run' => true])
        );
        self::assertStringContainsString('Would run task mem:good', $tester->getDisplay());
        self::assertSame([], JobSchedulerDouble::$ran);
    }

    public function testEmptyJobOptionIsRefused(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'run', '--job' => '']));
        self::assertStringContainsString('--job needs a task id.', $tester->getDisplay());
        self::assertSame([], JobSchedulerDouble::$ran);

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'list', '--job' => '']));
        self::assertStringContainsString('--job needs a task id.', $tester->getDisplay());
    }

    public function testListShowsTaskIds(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'list']));
        self::assertStringContainsString('mem:nightly', $tester->getDisplay());

        self::assertSame(Command::SUCCESS, $tester->execute(['action' => 'list', '--output-format' => 'plain']));
        self::assertStringContainsString('mem:nightly', $tester->getDisplay());
    }

    public function testJobOptionIsRefusedOutsideRun(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['action' => 'list', '--job' => 'mem:good']));
        self::assertStringContainsString('--job can only be used with the run action', $tester->getDisplay());
    }
}

final class JobSchedulerDouble extends JobScheduler
{
    /** @var list<string> */
    public static array $ran = [];
    public static bool $lockConflict = false;

    public function __construct(?LockManagerInterface $lockManager, ?\Glueful\Bootstrap\ApplicationContext $context)
    {
        parent::__construct($lockManager, $context);
        $this->jobs = [];
        $this->register('* * * * *', static function () {
            JobSchedulerDouble::$ran[] = 'good';
        }, 'good');
        $this->register('* * * * *', static function (): never {
            throw new \RuntimeException('boom');
        }, 'bad');
        $this->register('* * * * *', static function () {
            JobSchedulerDouble::$ran[] = 'twin';
        }, 'twin');
        $this->register('* * * * *', static function () {
            JobSchedulerDouble::$ran[] = 'twin';
        }, 'twin');
        $this->register('* * * * *', static function () {
            JobSchedulerDouble::$ran[] = 'backup';
        }, 'backup', 'nightly');
    }

    protected function runOne(array $job): array
    {
        if (self::$lockConflict) {
            return ['ok' => true, 'error' => null, 'skipped' => true, 'result' => null, 'throwable' => null];
        }
        return parent::runOne($job);
    }
}

/**
 * A lock manager whose every lock is held elsewhere: executeWithLock() conflicts without running,
 * or (`$returnsWithoutRunning`) returns without running and without throwing.
 */
final class ConflictingLockManager implements LockManagerInterface
{
    /** @var list<string> */
    public static array $resources = [];

    public function __construct(private readonly bool $returnsWithoutRunning = false)
    {
    }

    public function executeWithLock(string $resource, callable $callback, ?float $ttl = null): mixed
    {
        self::$resources[] = $resource;
        if ($this->returnsWithoutRunning) {
            return null;
        }
        throw new LockConflictedException('held elsewhere');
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
