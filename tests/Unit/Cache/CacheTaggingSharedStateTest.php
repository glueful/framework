<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Cache;

use Glueful\Cache\CacheTaggingService;
use Glueful\Cache\Drivers\ArrayCacheDriver;
use PHPUnit\Framework\TestCase;

/**
 * The tag mappings live in the shared cache and are written back whole. They were read once per
 * process, so a long-running worker kept a stale copy: it missed keys other processes tagged
 * and, on its next write, erased their tags.
 */
final class CacheTaggingSharedStateTest extends TestCase
{
    private ArrayCacheDriver $cache;

    protected function setUp(): void
    {
        $this->cache = new ArrayCacheDriver();
        $this->setStatic('cache', $this->cache);
        $this->setStatic('tagMappings', []);
        $this->setStatic('keyTags', []);
        CacheTaggingService::enable();
    }

    protected function tearDown(): void
    {
        $this->setStatic('cache', null);
        $this->setStatic('tagMappings', []);
        $this->setStatic('keyTags', []);
    }

    public function testInvalidationSeesKeysAnotherProcessTagged(): void
    {
        $this->cache->set('mine', 'a');
        CacheTaggingService::tagCache('mine', ['users']);
        CacheTaggingService::getTaggedKeys('users'); // this worker has read the mappings

        $this->anotherProcessTags('theirs', ['users']);

        $result = CacheTaggingService::invalidateByTag('users');

        self::assertEqualsCanonicalizing(['mine', 'theirs'], $result['invalidated'] ?? null);
        self::assertNull($this->cache->get('theirs'));
    }

    public function testTaggingKeepsTagsAnotherProcessRecorded(): void
    {
        CacheTaggingService::tagCache('mine', ['users']);
        $this->anotherProcessTags('theirs', ['posts']);

        CacheTaggingService::tagCache('mine-too', ['users']);

        self::assertSame(['theirs'], CacheTaggingService::getTaggedKeys('posts'));
    }

    /**
     * Another worker tags a key: it updates the shared mappings in the cache, not this
     * process's copy.
     *
     * @param list<string> $tags
     */
    private function anotherProcessTags(string $key, array $tags): void
    {
        $this->cache->set($key, 'b');
        $mappings = $this->cache->get('_cache_tag_mappings') ?? [];
        $keyTags = $this->cache->get('_cache_key_tags') ?? [];
        foreach ($tags as $tag) {
            $mappings[$tag][] = $key;
        }
        $keyTags[$key] = $tags;
        $this->cache->set('_cache_tag_mappings', $mappings);
        $this->cache->set('_cache_key_tags', $keyTags);
    }

    private function setStatic(string $property, mixed $value): void
    {
        (new \ReflectionProperty(CacheTaggingService::class, $property))->setValue(null, $value);
    }
}
