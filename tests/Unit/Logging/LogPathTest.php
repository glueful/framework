<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Logging;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Bootstrap\ConfigurationLoader;
use Glueful\Logging\LogManager;
use Glueful\Logging\LogPath;
use PHPUnit\Framework\TestCase;

/** A relative log path resolves from the project root, never from the working directory. */
final class LogPathTest extends TestCase
{
    private string $base;
    private string $cwd;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/log_path_' . uniqid();
        mkdir($this->base . '/config', 0755, true);
        mkdir($this->base . '/public', 0755, true);
        file_put_contents($this->base . '/config/app.php', "<?php return ['env' => 'testing'];");
        $this->cwd = (string) getcwd();
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        LogManager::setDefaultContext(null);
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    public function testARelativePathResolvesAgainstTheRoot(): void
    {
        self::assertSame('/app' . DIRECTORY_SEPARATOR . 'storage/logs/', LogPath::resolve('storage/logs/', '/app/'));
    }

    public function testAbsolutePathsAndStreamsAreUnchanged(): void
    {
        self::assertSame('/var/log/app', LogPath::resolve('/var/log/app', '/app'));
        self::assertSame('C:\\logs', LogPath::resolve('C:\\logs', '/app'));
        self::assertSame('php://stderr', LogPath::resolve('php://stderr', '/app'));
        self::assertSame('', LogPath::resolve('', '/app'));
    }

    /** The 1 Dec 2026 case: LOG_FILE_PATH=storage/logs under PHP-FPM, whose working directory is public/. */
    public function testARelativeLogDirectoryIsNotWrittenUnderTheWorkingDirectory(): void
    {
        file_put_contents(
            $this->base . '/config/logging.php',
            "<?php return ['paths' => ['log_directory' => 'storage/logs/'],"
            . " 'application' => ['log_to_file' => true, 'log_to_db' => false, 'level' => 'debug']];"
        );
        chdir($this->base . '/public');

        $context = new ApplicationContext(basePath: $this->base, environment: 'testing');
        $context->setConfigLoader(new ConfigurationLoader($this->base, 'testing', $this->base . '/config'));
        $logger = new LogManager('', 30, 'app', $context);
        $logger->error('logged-from-public');

        self::assertDirectoryDoesNotExist($this->base . '/public/storage');
        self::assertDirectoryExists($this->base . '/storage/logs');
        $written = implode('', array_map('file_get_contents', $this->filesUnder($this->base . '/storage/logs')));
        self::assertStringContainsString('logged-from-public', $written);
    }

    /** @return list<string> */
    private function filesUnder(string $dir): array
    {
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $files[] = $file->getPathname();
        }
        return $files;
    }
}
