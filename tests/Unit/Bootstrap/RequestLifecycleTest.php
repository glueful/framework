<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Bootstrap;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Bootstrap\RequestLifecycle;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Request-boundary cleanup must not depend on every callback behaving: one that throws can't skip
 * the others or the request-state reset, and its failure is still reported.
 */
final class RequestLifecycleTest extends TestCase
{
    public function testEndRequestRunsEveryCallbackAndResetsStateWhenOneThrows(): void
    {
        $context = new ApplicationContext(sys_get_temp_dir());
        $context->setRequestState('pinned', 'A');
        $lifecycle = new RequestLifecycle($context);
        $ran = [];
        $lifecycle->onEndRequest(static function () use (&$ran): void {
            $ran[] = 'first';
            throw new RuntimeException('first failed');
        });
        $lifecycle->onEndRequest(static function () use (&$ran): void {
            $ran[] = 'second';
            throw new RuntimeException('second failed');
        });
        $lifecycle->onEndRequest(static function () use (&$ran): void {
            $ran[] = 'third';
        });

        try {
            $lifecycle->endRequest();
            self::fail('The first failure should be rethrown');
        } catch (RuntimeException $e) {
            self::assertSame('first failed', $e->getMessage());
        }

        self::assertSame(['first', 'second', 'third'], $ran);
        self::assertNull($context->getRequestState('pinned'));
    }

    public function testBeginRequestRunsEveryCallbackWhenOneThrows(): void
    {
        $lifecycle = new RequestLifecycle(new ApplicationContext(sys_get_temp_dir()));
        $ran = [];
        $lifecycle->onBeginRequest(static function () use (&$ran): void {
            $ran[] = 'first';
            throw new RuntimeException('first failed');
        });
        $lifecycle->onBeginRequest(static function () use (&$ran): void {
            $ran[] = 'second';
        });

        try {
            $lifecycle->beginRequest();
            self::fail('The failure should be rethrown');
        } catch (RuntimeException $e) {
            self::assertSame('first failed', $e->getMessage());
        }

        self::assertSame(['first', 'second'], $ran);
    }

    public function testCallbacksReceiveTheContextAndStateIsResetOnSuccess(): void
    {
        $context = new ApplicationContext(sys_get_temp_dir());
        $context->setRequestState('key', 'value');
        $lifecycle = new RequestLifecycle($context);
        $seen = null;
        $lifecycle->onEndRequest(static function (ApplicationContext $c) use (&$seen): void {
            $seen = $c;
        });

        $lifecycle->endRequest();

        self::assertSame($context, $seen);
        self::assertNull($context->getRequestState('key'));
    }
}
