<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Scheduler;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Bootstrap\ConfigurationLoader;
use Glueful\Scheduler\JobScheduler;
use PHPUnit\Framework\TestCase;

/**
 * runJobById() compares the given id with each task's id and nothing else: never its name, never
 * its uuid. An unknown id and an ambiguous id both throw, and nothing runs.
 */
final class RunJobByIdTest extends TestCase
{
    private string $base;
    private ApplicationContext $context;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/glueful-run-by-id-' . uniqid('', true);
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

    public function testRunsTheTaskWithThatId(): void
    {
        $scheduler = new JobScheduler(null, $this->context);
        $ran = 0;
        $scheduler->register('* * * * *', static function () use (&$ran) {
            $ran++;
        }, 'backup', 'nightly');

        $result = $scheduler->runJobById('mem:nightly');

        self::assertSame(1, $ran);
        self::assertSame(['job' => 'backup', 'ok' => true, 'error' => null, 'skipped' => false], $result);
    }

    public function testReportsAFailingTask(): void
    {
        $scheduler = new JobScheduler(null, $this->context);
        $scheduler->register('* * * * *', static function (): never {
            throw new \RuntimeException('boom');
        }, 'backup');

        $result = $scheduler->runJobById('mem:backup');

        self::assertFalse($result['ok']);
        self::assertSame('boom', $result['error']);
    }

    public function testNeverFallsBackToName(): void
    {
        $scheduler = new JobScheduler(null, $this->context);
        $ran = [];
        $scheduler->register('* * * * *', static function () use (&$ran) {
            $ran[] = 'A';
        }, 'beta', 'alpha');
        $scheduler->register('* * * * *', static function () use (&$ran) {
            $ran[] = 'B';
        }, 'mem:alpha');

        $scheduler->runJobById('mem:alpha');
        self::assertSame(['A'], $ran);

        foreach (['beta', 'mem:beta'] as $id) {
            try {
                $scheduler->runJobById($id);
                self::fail("{$id} should not match");
            } catch (\InvalidArgumentException $e) {
                self::assertSame("No scheduled task has the id {$id}.", $e->getMessage());
            }
        }
        self::assertSame(['A'], $ran);
    }

    public function testUuidIsNotAnId(): void
    {
        $scheduler = new StoredJobScheduler(null, $this->context);
        $ran = 0;
        $scheduler->addStored('cleanup', 'uuid-123', static function () use (&$ran) {
            $ran++;
        });

        try {
            $scheduler->runJobById('uuid-123');
            self::fail('a uuid is not an id');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('No scheduled task has the id uuid-123.', $e->getMessage());
        }
        self::assertSame(0, $ran);

        $result = $scheduler->runJobById('db:cleanup');
        self::assertSame(1, $ran);
        self::assertTrue($result['ok']);
    }

    public function testResolveJobIdChecksWithoutRunning(): void
    {
        $scheduler = new JobScheduler(null, $this->context);
        $ran = 0;
        $scheduler->register('* * * * *', static function () use (&$ran) {
            $ran++;
        }, 'backup', 'nightly');

        $scheduler->resolveJobId('mem:nightly');
        self::assertSame(0, $ran);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('No scheduled task has the id backup.');
        $scheduler->resolveJobId('backup');
    }

    public function testRunJobAlsoAcceptsATaskId(): void
    {
        $scheduler = new JobScheduler(null, $this->context);
        $ran = 0;
        $scheduler->register('* * * * *', static function () use (&$ran) {
            $ran++;
        }, 'backup', 'nightly');

        $scheduler->runJob('mem:nightly');
        self::assertSame(1, $ran);
        $scheduler->runJob('backup');
        self::assertSame(2, $ran);
    }

    public function testAmbiguousIdIsRefused(): void
    {
        $scheduler = new JobScheduler(null, $this->context);
        $ran = 0;
        $scheduler->register('* * * * *', static function () use (&$ran) {
            $ran++;
        }, 'x');
        $scheduler->register('* * * * *', static function () use (&$ran) {
            $ran++;
        }, 'x');

        try {
            $scheduler->runJobById('mem:x');
            self::fail('an ambiguous id must be refused');
        } catch (\InvalidArgumentException $e) {
            self::assertSame(
                'Scheduled task id mem:x is shared by more than one task (x, x). Give each an explicit id.',
                $e->getMessage()
            );
        }
        self::assertSame(0, $ran);
    }
}

final class StoredJobScheduler extends JobScheduler
{
    public function addStored(string $name, string $uuid, callable $callback): void
    {
        $this->jobs[] = [
            'id' => 'db:' . $name,
            'ambiguous' => false,
            'uuid' => $uuid,
            'name' => $name,
            'schedule' => '* * * * *',
            'callback' => $callback,
        ];
    }
}
