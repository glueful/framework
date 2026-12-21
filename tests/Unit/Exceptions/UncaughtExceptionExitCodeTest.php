<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Exceptions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A command whose application cannot start has to fail for the script that ran it (`&&`, Composer, a
 * deploy). PHP ends with 0 once an exception handler has returned, so the handler has to say it.
 */
final class UncaughtExceptionExitCodeTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function failures(): array
    {
        return [
            'before the Handler exists' => [''],
            'with the Handler' => [
                '\Glueful\Exceptions\ExceptionHandler::setHandler('
                    . 'new \Glueful\Http\Exceptions\Handler(new \Psr\Log\NullLogger()));',
            ],
        ];
    }

    #[DataProvider('failures')]
    public function testAnUncaughtExceptionFailsTheCommand(string $before): void
    {
        [$exit, $said] = $this->runScript($before . "throw new \\RuntimeException('boom');");

        self::assertSame(255, $exit, $said);
        self::assertStringContainsString('"success":false', $said);
        self::assertStringContainsString('shutdown ran', $said);
    }

    public function testAScriptThatEndsWellStillSucceeds(): void
    {
        [$exit, $said] = $this->runScript("echo 'fine ';");

        self::assertSame(0, $exit, $said);
        self::assertStringContainsString('fine shutdown ran', $said);
    }

    /**
     * As a file: PHP answers `php -r` with 255 whatever the handler does.
     *
     * @return array{int, string}
     */
    private function runScript(string $code): array
    {
        $file = tempnam(sys_get_temp_dir(), 'glueful-exit-');
        self::assertIsString($file);
        file_put_contents($file, '<?php require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . "ini_set('error_log', " . var_export($file . '.log', true) . ');'
            . '\Glueful\Exceptions\ExceptionHandler::register();'
            . "register_shutdown_function(static function (): void { echo 'shutdown ran'; });"
            . $code);
        try {
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1', $said, $exit);
        } finally {
            @unlink($file);
            @unlink($file . '.log');
        }
        return [$exit, implode("\n", $said)];
    }
}
