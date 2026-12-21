<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Cache;

use Glueful\Cache\Drivers\FileCacheDriver;
use Glueful\Services\FileFinder;
use Glueful\Storage\PathGuard;
use Glueful\Storage\StorageManager;
use PHPUnit\Framework\TestCase;

final class FileCachePurgeExpiredTest extends TestCase
{
    private string $dir;
    private FileCacheDriver $cache;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/file_cache_purge_' . uniqid();
        $disk = ['driver' => 'local', 'root' => $this->dir, 'visibility' => 'private'];
        $storage = new StorageManager(['default' => 'cache', 'disks' => ['cache' => $disk]], new PathGuard());
        $this->cache = new FileCacheDriver($this->dir, $storage, new FileFinder());
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return iterable<string, array{bool}> */
    public static function layouts(): iterable
    {
        yield 'flat' => [false];
        yield 'sharded' => [true];
    }

    /** @dataProvider layouts */
    public function testExpiredEntriesAreDeletedWithEveryFileTheyHave(bool $sharded): void
    {
        $this->cache->setShardDirectories($sharded);
        $this->cache->set('live', 'a', 3600);
        $this->cache->zadd('live-set', ['m' => 1]);
        $kept = $this->files();
        $this->cache->set('over', 'b', 3600);
        $this->cache->expire('over', -10);
        $this->cache->zadd('over-set', ['m' => 1]);
        $this->cache->expire('over-set', -10);

        self::assertSame(2, $this->cache->purgeExpired());
        self::assertSame($kept, $this->files());
        self::assertSame(0, $this->cache->purgeExpired());
    }

    public function testFilesThatAreNotItsOwnAreLeftAlone(): void
    {
        $this->cache->set('over', 'b', 3600);
        $this->cache->expire('over', -10);
        $expired = (string) file_get_contents($this->dir . '/' . md5('over') . '.meta');
        mkdir($this->dir . '/container/deep', 0755, true);
        $foreign = ['CompiledContainer.php.meta', 'container/services.meta', 'container/deep/' . md5('x') . '.meta'];
        foreach ($foreign as $path) {
            file_put_contents($this->dir . '/' . $path, $expired);
        }
        // Read while another process is writing it.
        file_put_contents($this->dir . '/' . md5('partial') . '.meta', '');

        self::assertSame(1, $this->cache->purgeExpired());
        self::assertSame([...$foreign, md5('partial') . '.meta'], array_values(array_filter(
            [...$foreign, md5('partial') . '.meta'],
            fn(string $path): bool => is_file($this->dir . '/' . $path)
        )));
    }

    public function testTagsStillInvalidateTheEntriesThatRemain(): void
    {
        $this->cache->set('live', 'a', 3600);
        $this->cache->set('over', 'b', 3600);
        $this->cache->addTags('live', ['t']);
        $this->cache->addTags('over', ['t']);
        $this->cache->expire('over', -10);

        self::assertSame(1, $this->cache->purgeExpired());
        self::assertTrue($this->cache->invalidateTags(['t']));
        self::assertNull($this->cache->get('live'));
    }

    /** @return list<string> */
    private function files(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            $files[] = $file->getPathname();
        }
        sort($files);

        return $files;
    }
}
