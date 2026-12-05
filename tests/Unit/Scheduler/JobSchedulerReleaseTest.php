<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Scheduler;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Bootstrap\ConfigurationLoader;
use Glueful\Scheduler\JobScheduler;
use PHPUnit\Framework\TestCase;

/**
 * The job closures JobScheduler stores in $this->jobs were bound to $this, a reference cycle: a
 * dropped scheduler stayed alive until the cycle collector ran, and so did its Connection and the
 * pooled handle it holds. With SQLite's one-connection pool the next scheduler waited out the full
 * 30-second acquisition timeout. The closures are static now, so the scheduler is freed at once.
 */
final class JobSchedulerReleaseTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/glueful-scheduler-release-' . uniqid('', true);
        mkdir($this->base . '/config', 0755, true);
        file_put_contents($this->base . '/config/schedule.php', "<?php\nreturn " . var_export([
            'jobs' => [
                [
                    'name' => 'in_memory',
                    'schedule' => '* * * * *',
                    // Any existing class: the job is registered (its closure stored), never run.
                    'handler_class' => \stdClass::class,
                    'parameters' => [],
                ],
            ],
        ], true) . ";\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->base . '/config/schedule.php');
        @rmdir($this->base . '/config');
        @rmdir($this->base);
    }

    public function testADroppedSchedulerIsFreedWithoutTheCycleCollector(): void
    {
        $context = new ApplicationContext($this->base, 'testing');
        $context->setConfigLoader(new ConfigurationLoader($this->base, 'testing'));

        $scheduler = new JobScheduler(null, $context);
        $scheduler->register('* * * * *', static fn() => null, 'manual');
        $reference = \WeakReference::create($scheduler);

        $gcWasEnabled = gc_enabled();
        gc_disable();
        try {
            unset($scheduler);
            self::assertNull($reference->get(), 'JobScheduler is kept alive by a reference cycle');
        } finally {
            if ($gcWasEnabled) {
                gc_enable();
            }
        }
    }
}
