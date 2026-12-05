<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Permissions;

use Glueful\Permissions\PermissionManager;
use PHPUnit\Framework\TestCase;

/**
 * With debug mode on, every permission check appended to a process-wide log that was never
 * trimmed, so a long-running worker grew without limit.
 */
final class PermissionDebugInfoBoundTest extends TestCase
{
    protected function tearDown(): void
    {
        (new PermissionManager())->setDebugMode(false);
    }

    public function testTheDebugLogKeepsOnlyTheMostRecentEntries(): void
    {
        $manager = new PermissionManager();
        $manager->setDebugMode(true);
        $record = new \ReflectionMethod(PermissionManager::class, 'recordDebug');

        for ($i = 1; $i <= 1005; $i++) {
            $record->invoke(null, ['action' => 'check', 'n' => $i]);
        }

        $info = $manager->getDebugInfo();
        self::assertCount(1000, $info);
        self::assertSame(6, $info[0]['n']);
        self::assertSame(1005, $info[999]['n']);
    }
}
