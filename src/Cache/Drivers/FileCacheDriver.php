<?php

declare(strict_types=1);

namespace Glueful\Cache\Drivers;

use InvalidArgumentException;
use Glueful\Security\SecureSerializer;
use Psr\SimpleCache\InvalidArgumentException as PSRInvalidArgumentException;
use Glueful\Exceptions\CacheException;
use Glueful\Cache\CacheStore;
use Glueful\Storage\StorageManager;
use Glueful\Services\FileFinder;

/**
 * File Cache Driver
 *
 * Provides file-based caching as a fallback when Redis/Memcached are unavailable.
 * Implements CacheStore with file system storage.
 *
 * @template TValue
 * @implements CacheStore<TValue>
 */
class FileCacheDriver implements CacheStore
{
    /** @var string Base directory for cache files */
    private string $directory;

    /** @var SecureSerializer Secure serialization service */
    private SecureSerializer $serializer;

    /** @var StorageManager Storage manager for I/O */
    private StorageManager $storage;

    /** @var string Disk name used for storage */
    private string $disk = 'cache';

    /** @var FileFinder File finder service */
    private FileFinder $fileFinder;

    /** @var string File extension for cache files */
    private const FILE_EXT = '.cache';

    /** @var string Extension for metadata files */
    private const META_EXT = '.meta';

    /** @var string Extension for sorted set files */
    private const ZSET_EXT = '.zset';

    /** @var string Extension for tag index files (key list per tag) */
    private const TAG_EXT = '.tag';

    /** @var string Namespace hashed in front of a tag name, so a tag never maps to a key's file */
    private const TAG_NAMESPACE = '_gf_tag:';

    /** @var bool Shard files into subdirectories based on hash */
    private bool $shardDirectories = false;

    /** @var bool Enable in-process stats cache */
    private bool $statsCacheEnabled = false;

    /** @var int|null */
    private ?int $statsTotalKeys = null;
    /** @var int|null */
    private ?int $statsExpiredKeys = null;

    /**
     * Constructor - requires FileManager and FileFinder services
     *
     * @param string $directory Cache directory path
     * @param StorageManager $storage Storage manager service
     * @param FileFinder $fileFinder File finder service
     * @throws InvalidArgumentException If directory is invalid
     */
    public function __construct(
        string $directory,
        StorageManager $storage,
        FileFinder $fileFinder,
        string $disk = 'cache'
    ) {
        $this->directory = rtrim($directory, '/') . '/';
        $this->serializer = SecureSerializer::forCache();
        $this->storage = $storage;
        $this->fileFinder = $fileFinder;
        $this->disk = $disk;

        // Ensure cache directory exists (local filesystem)
        if (
            !is_dir($this->directory) &&
            !mkdir($concurrentDirectory = $this->directory, 0755, true) &&
            !is_dir($concurrentDirectory)
        ) {
            throw new InvalidArgumentException("Cannot create cache directory: {$this->directory}");
        }

        if (!is_writable($this->directory)) {
            throw new InvalidArgumentException("Cache directory not writable: {$this->directory}");
        }
    }

    /**
     * Get cache file path
     *
     * @param string $key Cache key
     * @return string Absolute file path
     */
    private function getFilePath(string $key, string $extension = self::FILE_EXT): string
    {
        $hash = md5($key);
        if ($this->shardDirectories) {
            $dir = substr($hash, 0, 2);
            return $this->directory . $dir . '/' . substr($hash, 2) . $extension;
        }
        return $this->directory . $hash . $extension;
    }

    /** Convert an absolute path under cache root to a disk-relative path */
    private function toRelative(string $absolutePath): string
    {
        if (str_starts_with($absolutePath, $this->directory)) {
            return ltrim(substr($absolutePath, strlen($this->directory)), '/');
        }
        return ltrim($absolutePath, '/');
    }

    /** Enable/disable directory sharding (default: disabled) */
    public function setShardDirectories(bool $enabled): void
    {
        $this->shardDirectories = $enabled;
    }

    /** Enable/disable in-process stats caching (default: disabled) */
    public function setStatsCacheEnabled(bool $enabled): void
    {
        $this->statsCacheEnabled = $enabled;
        if ($enabled && $this->statsTotalKeys === null) {
            try {
                $finder = $this->fileFinder->createFinder();
                $metaFiles = $finder->files()->in($this->directory)->name('*' . self::META_EXT);
                $total = 0;
                $expired = 0;
                $now = time();
                foreach ($metaFiles as $file) {
                    $total++;
                    $meta = $this->loadFromFile($file->getPathname());
                    if ($this->isExpiredMeta(is_array($meta) ? $meta : null, $now)) {
                        $expired++;
                    }
                }
                $this->statsTotalKeys = $total;
                $this->statsExpiredKeys = $expired;
            } catch (\Exception) {
                $this->statsTotalKeys = null;
                $this->statsExpiredKeys = null;
            }
        }
    }

    /**
     * Determine if meta indicates expiration
     * @param array<mixed>|null $meta
     */
    private function isExpiredMeta(?array $meta, ?int $now = null): bool
    {
        if ($meta === null) {
            return true;
        }
        $expires = (int)($meta['expires'] ?? 0);
        if ($expires === 0) {
            return false; // no expiry
        }
        $now = $now ?? time();
        return $expires < $now;
    }

    /** Execute a callback with an exclusive per-key file lock */
    private function withLock(string $key, callable $fn): mixed
    {
        return $this->withLockFile($this->getFilePath($key) . '.lock', $fn, true);
    }

    /**
     * Execute a callback while holding an exclusive flock on $lockPath.
     *
     * @param bool $unlinkAfter Remove the lock file afterwards. Unlinking lets a waiter that opened
     *                          the old inode and a newcomer that created a fresh one both "hold" the
     *                          lock, so read-modify-write paths that must not lose updates (the tag
     *                          indexes) keep their lock file in place; clear() sweeps it.
     */
    private function withLockFile(string $lockPath, callable $fn, bool $unlinkAfter): mixed
    {
        $dir = dirname($lockPath);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return null;
        }
        $lockFile = @fopen($lockPath, 'c');
        if ($lockFile === false) {
            return null;
        }
        try {
            if (!flock($lockFile, LOCK_EX)) {
                return null;
            }
            return $fn();
        } finally {
            flock($lockFile, LOCK_UN);
            fclose($lockFile);
            if ($unlinkAfter) {
                @unlink($lockPath);
            }
        }
    }

    /**
     * Save data to file using FileManager for atomic operations
     *
     * @param string $path File path
     * @param mixed $data Data to save
     * @return bool Success
     */
    private function saveToFile(string $path, mixed $data): bool
    {
        try {
            $serialized = $this->serializer->serialize($data);
            $this->storage->disk($this->disk)->write($this->toRelative($path), $serialized);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Load data from file using FileManager
     *
     * @param string $path File path
     * @return TValue|null Loaded data or null
     */
    private function loadFromFile(string $path): mixed
    {
        try {
            $relative = $this->toRelative($path);
            if (!$this->storage->disk($this->disk)->fileExists($relative)) {
                return null;
            }

            $data = $this->storage->disk($this->disk)->read($relative);
            return $this->serializer->unserialize($data);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Get cached value (PSR-16 compatible)
     *
     * @param string $key Cache key
     * @param mixed $default Default value if key not found
     * @return TValue|null Cached value or default if not found
     * @throws PSRInvalidArgumentException If key is invalid
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $this->validateKey($key);
        $filePath = $this->getFilePath($key);
        $metaPath = $this->getFilePath($key, self::META_EXT);

        if (
            !$this->storage->disk($this->disk)->fileExists($this->toRelative($filePath))
            || !$this->storage->disk($this->disk)->fileExists($this->toRelative($metaPath))
        ) {
            return $default;
        }

        // Check if expired
        $meta = $this->loadFromFile($metaPath);
        if ($this->isExpiredMeta(is_array($meta) ? $meta : null)) {
            // Clean up expired files
            $this->del($key);
            return $default;
        }

        // Return the stored value as-is (even if null); default only when missing/expired
        $value = $this->loadFromFile($filePath);
        return $value;
    }

    /**
     * Store value in cache (PSR-16 compatible)
     *
     * @param string $key Cache key
     * @param mixed $value Value to store
     * @param null|int|\DateInterval $ttl Time to live
     * @return bool True if stored successfully
     * @throws PSRInvalidArgumentException If key is invalid
     */
    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
    {
        $this->validateKey($key);
        $filePath = $this->getFilePath($key);
        $metaPath = $this->getFilePath($key, self::META_EXT);

        $seconds = $this->normalizeTtl($ttl);
        $now = time();
        $meta = [
            'key' => $key,
            'created' => $now,
            'expires' => ($seconds === null ? 0 : ($seconds > 0 ? $now + $seconds : $now)),
            'ttl' => $seconds ?? 0
        ];

        $isNew = !(
            $this->storage->disk($this->disk)->fileExists($this->toRelative($filePath))
            && $this->storage->disk($this->disk)->fileExists($this->toRelative($metaPath))
        );

        if (!$this->saveToFile($metaPath, $meta)) {
            return false;
        }

        $ok = $this->saveToFile($filePath, $value);
        if ($ok && $isNew && $this->statsCacheEnabled && $this->statsTotalKeys !== null) {
            $this->statsTotalKeys++;
        }
        return $ok;
    }

    /**
     * Set value only if key does not exist (atomic operation)
     *
     * Uses file locking to ensure atomicity.
     *
     * @param string $key Cache key
     * @param TValue $value Value to store
     * @param int $ttl Time to live in seconds
     * @return bool True if key was set (didn't exist), false if key already exists
     */
    public function setNx(string $key, mixed $value, int $ttl = 3600): bool
    {
        $result = $this->withLock($key, function () use ($key, $value, $ttl) {
            $filePath = $this->getFilePath($key);
            $metaPath = $this->getFilePath($key, self::META_EXT);

            // Check if key already exists (and is not expired)
            if (
                $this->storage->disk($this->disk)->fileExists($this->toRelative($filePath))
                && $this->storage->disk($this->disk)->fileExists($this->toRelative($metaPath))
            ) {
                $meta = $this->loadFromFile($metaPath);
                if (!$this->isExpiredMeta(is_array($meta) ? $meta : null)) {
                    // Key exists and is not expired
                    return false;
                }
            }

            // Key doesn't exist or is expired, set it
            $now = time();
            $expires = ($ttl > 0) ? $now + $ttl : $now; // ttl=0 -> immediate expiry
            $meta = [
                'key' => $key,
                'created' => $now,
                'expires' => $expires,
                'ttl' => $ttl
            ];

            if (!$this->saveToFile($metaPath, $meta)) {
                return false;
            }

            return $this->saveToFile($filePath, $value);
        });

        return (bool) $result;
    }

    /**
     * Get multiple cached values
     *
     * @param list<string> $keys Array of cache keys
     * @return array<string, TValue|null> Values indexed by key (driver returns list in same order)
     */
    public function mget(array $keys): array
    {
        $result = [];

        foreach ($keys as $key) {
            $result[$key] = $this->get($key);
        }

        return $result;
    }

    /**
     * Store multiple values in cache
     *
     * @param array<string, TValue> $values Associative array of key => value pairs
     * @param int $ttl Time to live in seconds
     * @return bool True if all values stored successfully
     */
    public function mset(array $values, int $ttl = 3600): bool
    {
        $success = true;

        foreach ($values as $key => $value) {
            $success = $success && $this->set($key, $value, $ttl);
        }

        return $success;
    }

    /**
     * Delete cached value (PSR-16 compatible)
     *
     * @param string $key Cache key
     * @return bool True if deleted successfully
     * @throws PSRInvalidArgumentException If key is invalid
     */
    public function delete(string $key): bool
    {
        $this->validateKey($key);
        return $this->del($key);
    }

    /**
     * Increment numeric value
     *
     * @param string $key Cache key
     * @param int $value Amount to increment by (default: 1)
     * @return int New value after increment
     */
    public function increment(string $key, int $value = 1): int
    {
        $result = $this->withLock($key, function () use ($key, $value) {
            $filePath = $this->getFilePath($key);
            $metaPath = $this->getFilePath($key, self::META_EXT);

            $currentValue = $this->get($key, 0);
            if (!is_numeric($currentValue)) {
                $currentValue = 0;
            }

            $newValue = (int) $currentValue + $value;

            // Preserve existing TTL; if expired or missing, use default 3600
            $meta = $this->loadFromFile($metaPath);
            $now = time();
            $expired = $this->isExpiredMeta(is_array($meta) ? $meta : null, $now);

            $ttl = 3600;
            if (is_array($meta) && isset($meta['ttl'])) {
                $ttl = (int) $meta['ttl'];
            }
            if ($expired) {
                $ttl = 3600; // reset to default if previously expired
            }

            $newMeta = [
                'key' => $key,
                'created' => $now,
                'expires' => ($ttl > 0) ? $now + $ttl : $now,
                'ttl' => $ttl,
            ];

            if (!$this->saveToFile($metaPath, $newMeta)) {
                return (int) $currentValue;
            }

            if (!$this->saveToFile($filePath, $newValue)) {
                return (int) $currentValue;
            }

            return $newValue;
        });

        return is_int($result) ? $result : 0;
    }

    /**
     * Decrement numeric value
     *
     * @param string $key Cache key
     * @param int $value Amount to decrement by (default: 1)
     * @return int New value after decrement
     */
    public function decrement(string $key, int $value = 1): int
    {
        return $this->increment($key, -$value);
    }

    /**
     * Get remaining TTL
     *
     * @param string $key Cache key
     * @return int Remaining time in seconds
     */
    public function ttl(string $key): int
    {
        $metaPath = $this->getFilePath($key, self::META_EXT);

        if (!$this->storage->disk($this->disk)->fileExists($this->toRelative($metaPath))) {
            return -2; // Key doesn't exist
        }

        $meta = $this->loadFromFile($metaPath);
        if ($meta === null) {
            return -2;
        }

        if ($meta['expires'] === 0) {
            return -1; // No expiry
        }

        $ttl = (int) $meta['expires'] - time();
        return $ttl > 0 ? $ttl : -2;
    }

    /**
     * Clear all cached values (PSR-16 compatible)
     *
     * @return bool True if cache cleared successfully
     */
    public function clear(): bool
    {
        try {
            $finder = $this->fileFinder->createFinder();
            $files = $finder->files()->in($this->directory);

            $success = true;
            foreach ($files as $file) {
                // Absolute path known here; best-effort deletion
                $success = $success && @unlink($file->getPathname()) !== false;
            }

            return $success;
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * Clear all cached values (alias for PSR-16 clear() for backward compatibility)
     *
     * @return bool True if cache cleared successfully
     */
    public function flush(): bool
    {
        return $this->clear();
    }

    /**
     * Delete the entries whose expiry has passed.
     *
     * An expired entry is otherwise deleted only when its key is read again. Only this driver's
     * own files are touched: by default the directory also holds the compiled container, the
     * route cache and other files that are not cache entries.
     *
     * @return int Number of entries deleted
     */
    public function purgeExpired(): int
    {
        $metaFiles = $this->fileFinder->createFinder()->files()->in($this->directory)
            ->depth('< 2')
            ->name('/^[0-9a-f]{30,32}\\' . self::META_EXT . '$/');

        $purged = 0;
        // The list is taken first: entries are deleted while it is walked.
        foreach (iterator_to_array($metaFiles, false) as $file) {
            $metaPath = $file->getPathname();
            $entry = substr($metaPath, 0, -strlen(self::META_EXT));
            if (!$this->hasRunOut($metaPath)) {
                continue;
            }

            // Read again under the entry's lock: setNx() and increment() may have renewed it.
            $deleted = $this->withLockFile($entry . self::FILE_EXT . '.lock', function () use ($entry, $metaPath) {
                if (!$this->hasRunOut($metaPath)) {
                    return false;
                }
                $disk = $this->storage->disk($this->disk);
                foreach ([self::FILE_EXT, self::ZSET_EXT, self::META_EXT] as $extension) {
                    $relative = $this->toRelative($entry . $extension);
                    if ($disk->fileExists($relative)) {
                        $disk->delete($relative);
                    }
                }
                return true;
            }, true);

            if ($deleted === true) {
                $purged++;
            }
        }

        if ($this->statsCacheEnabled && $this->statsTotalKeys !== null) {
            $this->statsTotalKeys = max(0, $this->statsTotalKeys - $purged);
            $this->statsExpiredKeys = max(0, ($this->statsExpiredKeys ?? 0) - $purged);
        }

        return $purged;
    }

    /** Whether a readable meta file says its entry has expired. An unreadable one may be mid-write. */
    private function hasRunOut(string $metaPath): bool
    {
        $meta = $this->loadFromFile($metaPath);

        return is_array($meta) && $this->isExpiredMeta($meta);
    }

    /**
     * Add to sorted set
     *
     * @param string $key Set key
     * @param array<string, int|float> $scoreValues Score-value pairs
     * @return bool True if added successfully
     */
    public function zadd(string $key, array $scoreValues): bool
    {
        $zsetPath = $this->getFilePath($key, self::ZSET_EXT);
        $metaPath = $this->getFilePath($key, self::META_EXT);

        // Load existing set or create new one
        $zset = $this->loadFromFile($zsetPath) ?? [];

        // Add or update elements (member => score)
        foreach ($scoreValues as $member => $score) {
            $zset[$member] = $score;
        }

        // Save metadata if it doesn't exist
        if (!$this->storage->disk($this->disk)->fileExists($this->toRelative($metaPath))) {
            $meta = [
                'created' => time(),
                'expires' => 0, // No expiry by default for sets
                'ttl' => 0
            ];
            if (!$this->saveToFile($metaPath, $meta)) {
                return false;
            }
        }

        return $this->saveToFile($zsetPath, $zset);
    }

    /**
     * Remove set members by score
     *
     * @param string $key Set key
     * @param string $min Minimum score
     * @param string $max Maximum score
     * @return int Number of removed members
     */
    public function zremrangebyscore(string $key, string $min, string $max): int
    {
        $zsetPath = $this->getFilePath($key, self::ZSET_EXT);

        if (!$this->storage->disk($this->disk)->fileExists($this->toRelative($zsetPath))) {
            return 0;
        }

        $zsetData = $this->loadFromFile($zsetPath);
        if (!is_array($zsetData)) {
            return 0; // No data or invalid data
        }

        $zset = $zsetData;
        $count = 0;

        $minF = $this->parseScoreBound($min, true);
        $maxF = $this->parseScoreBound($max, false);

        foreach ($zset as $value => $score) {
            $scoreF = (float) $score;
            if ($scoreF >= $minF && $scoreF <= $maxF) {
                unset($zset[$value]);
                $count++;
            }
        }

        if ($count > 0) {
            $this->saveToFile($zsetPath, $zset);
        }

        return $count;
    }

    /**
     * Get set cardinality
     *
     * @param string $key Set key
     * @return int Number of members
     */
    public function zcard(string $key): int
    {
        $zsetPath = $this->getFilePath($key, self::ZSET_EXT);

        if (!$this->storage->disk($this->disk)->fileExists($this->toRelative($zsetPath))) {
            return 0;
        }

        $zset = $this->loadFromFile($zsetPath) ?? [];
        return count($zset);
    }

    /**
     * Get set range
     *
     * @param string $key Set key
     * @param int $start Start index
     * @param int $stop End index
     * @return list<string> Range of members
     */
    public function zrange(string $key, int $start, int $stop): array
    {
        $zsetPath = $this->getFilePath($key, self::ZSET_EXT);

        if (!$this->storage->disk($this->disk)->fileExists($this->toRelative($zsetPath))) {
            return [];
        }

        $zset = $this->loadFromFile($zsetPath) ?? [];

        // Sort by score
        asort($zset);

        // Get keys (values)
        $values = array_keys($zset);

        // Handle negative indices
        if ($start < 0) {
            $start = count($values) + $start;
        }
        if ($stop < 0) {
            $stop = count($values) + $stop;
        }

        // Ensure indices are valid
        $start = max(0, $start);
        $stop = min(count($values) - 1, $stop);

        if ($start > $stop || $start >= count($values)) {
            return [];
        }

        return array_map('strval', array_slice($values, $start, $stop - $start + 1));
    }

    /**
     * Set key expiration
     *
     * @param string $key Cache key
     * @param int $seconds Time until expiration
     * @return bool True if expiration set
     */
    public function expire(string $key, int $seconds): bool
    {
        $metaPath = $this->getFilePath($key, self::META_EXT);

        if (!$this->storage->disk($this->disk)->fileExists($this->toRelative($metaPath))) {
            return false;
        }

        $meta = $this->loadFromFile($metaPath);
        if ($meta === null) {
            return false;
        }

        $meta['expires'] = time() + $seconds;
        $meta['ttl'] = $seconds;

        return $this->saveToFile($metaPath, $meta);
    }

    /**
     * Delete key
     *
     * @param string $key Cache key
     * @return bool True if deleted successfully
     */
    public function del(string $key): bool
    {
        $filePath = $this->getFilePath($key);
        $metaPath = $this->getFilePath($key, self::META_EXT);
        $zsetPath = $this->getFilePath($key, self::ZSET_EXT);

        $success = true;
        $disk = $this->storage->disk($this->disk);
        $relMeta = $this->toRelative($metaPath);
        $relFile = $this->toRelative($filePath);
        $relZset = $this->toRelative($zsetPath);
        $existed = $disk->fileExists($relMeta) || $disk->fileExists($relFile) || $disk->fileExists($relZset);

        if ($disk->fileExists($relFile)) {
            $disk->delete($relFile);
        }

        if ($disk->fileExists($relMeta)) {
            $disk->delete($relMeta);
        }

        if ($disk->fileExists($relZset)) {
            $disk->delete($relZset);
        }

        if (
            $existed && $this->statsCacheEnabled &&
            $this->statsTotalKeys !== null
        ) {
            $this->statsTotalKeys--;
        }
        return $success;
    }

    /**
     * Convert wildcard pattern to regex for key matching
     */
    private function wildcardToRegex(string $pattern): string
    {
        $escaped = preg_quote($pattern, '/');
        $escaped = str_replace(['\\*', '\\?'], ['.*', '.'], $escaped);
        return '/^' . $escaped . '$/';
    }

    /**
     * Parse sorted set bounds like -inf/+inf or numeric strings
     */
    private function parseScoreBound(string $bound, bool $isMin): float
    {
        $b = strtolower(trim($bound));
        if ($b === '-inf') {
            return -INF;
        }
        if ($b === '+inf' || $b === 'inf' || $b === 'infinity') {
            return INF;
        }
        if (is_numeric($b)) {
            return (float) $b;
        }
        // Fallback: treat unknown as extreme
        return $isMin ? -INF : INF;
    }
    /**
     * Delete keys matching a pattern
     *
     * Scans the cache directory for files matching the pattern.
     *
     * @param string $pattern Pattern to match (supports wildcards *)
     * @return bool True if deletion successful
     */
    public function deletePattern(string $pattern): bool
    {
        try {
            $finder = $this->fileFinder->createFinder();
            // operate on meta files to recover original keys
            $files = $finder->files()->in($this->directory)->name('*' . self::META_EXT);

            $success = true;
            $regex = $this->wildcardToRegex($pattern);
            foreach ($files as $file) {
                $meta = $this->loadFromFile($file->getPathname());
                if (!is_array($meta) || !isset($meta['key'])) {
                    continue;
                }
                $key = (string) $meta['key'];
                if (preg_match($regex, $key) === 1) {
                    $success = $success && $this->del($key);
                }
            }

            return $success;
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * Get all cache keys
     *
     * Scans the cache directory for cache files.
     *
     * @param string $pattern Optional pattern to filter keys
     * @return list<string> List of cache keys
     */
    public function getKeys(string $pattern = '*'): array
    {
        try {
            $finder = $this->fileFinder->createFinder();
            $files = $finder->files()->in($this->directory)->name('*' . self::META_EXT);

            $regex = $this->wildcardToRegex($pattern);
            $keys = [];
            foreach ($files as $file) {
                $meta = $this->loadFromFile($file->getPathname());
                if (!is_array($meta) || !isset($meta['key'])) {
                    continue;
                }
                $key = (string) $meta['key'];
                if (preg_match($regex, $key) === 1) {
                    $keys[] = $key;
                }
            }

            return $keys;
        } catch (\Exception) {
            return [];
        }
    }

    /**
     * Get cache statistics and information
     *
     * Returns file cache statistics.
     *
     * @return array<string, mixed> Cache statistics
     */
    public function getStats(): array
    {
        try {
            $finder = $this->fileFinder->createFinder();
            $valueFiles = $finder->files()->in($this->directory)->name('*' . self::FILE_EXT);

            $totalSize = 0;
            foreach ($valueFiles as $file) {
                $totalSize += $file->getSize();
            }

            // Count keys and expired via meta files (or cached)
            if ($this->statsCacheEnabled && $this->statsTotalKeys !== null) {
                $totalKeys = $this->statsTotalKeys;
                $expiredCount = $this->statsExpiredKeys ?? 0;
            } else {
                $finderMeta = $this->fileFinder->createFinder();
                $metaFiles = $finderMeta->files()->in($this->directory)->name('*' . self::META_EXT);

                $totalKeys = 0;
                $expiredCount = 0;
                $now = time();
                foreach ($metaFiles as $file) {
                    $totalKeys++;
                    $meta = $this->loadFromFile($file->getPathname());
                    if (is_array($meta) && isset($meta['expires']) && $meta['expires'] > 0 && $meta['expires'] < $now) {
                        $expiredCount++;
                    }
                }
            }

            $dfs = disk_free_space($this->directory);
            $dfsInt = $dfs !== false ? $dfs : 0;

            return [
                'driver' => 'file',
                'directory' => $this->directory,
                'permissions' => substr(sprintf('%o', fileperms($this->directory)), -4),
                'total_keys' => $totalKeys,
                'expired_keys' => $expiredCount,
                'active_keys' => $totalKeys - $expiredCount,
                'total_size' => $totalSize,
                'total_size_human' => $this->formatBytes($totalSize),
                'disk_free_space' => $dfsInt,
                'disk_free_space_human' => $this->formatBytes((int)$dfsInt),
            ];
        } catch (\Exception $e) {
            return [
                'driver' => 'file',
                'error' => 'Failed to get stats: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Get all cache keys
     *
     * Scans the cache directory for all cache files.
     *
     * @return list<string> List of all cache keys
     */
    public function getAllKeys(): array
    {
        return $this->getKeys('*');
    }

    /**
     * Check if a cache key exists (PSR-16)
     *
     * @param string $key Cache key
     * @return bool True if key exists
     * @throws PSRInvalidArgumentException If key is invalid
     */
    public function has(string $key): bool
    {
        $this->validateKey($key);
        $filePath = $this->getFilePath($key);
        $metaPath = $this->getFilePath($key, self::META_EXT);

        if (
            !$this->storage->disk($this->disk)->fileExists($this->toRelative($filePath))
            || !$this->storage->disk($this->disk)->fileExists($this->toRelative($metaPath))
        ) {
            return false;
        }

        // Check if expired
        $meta = $this->loadFromFile($metaPath);
        if ($this->isExpiredMeta(is_array($meta) ? $meta : null)) {
            // Clean up expired files
            $this->del($key);
            return false;
        }

        return true;
    }

    /**
     * Get multiple cached values (PSR-16)
     *
     * @param iterable<mixed> $keys Cache keys
     * @param mixed $default Default value for missing keys
     * @return iterable<string, mixed|null> Values in same order as keys
     * @throws PSRInvalidArgumentException If any key is invalid
     */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $keyArray = is_array($keys) ? $keys : iterator_to_array($keys);
        $result = [];

        foreach ($keyArray as $key) {
            $result[$key] = $this->get($key, $default);
        }

        return $result;
    }

    /**
     * Store multiple values in cache (PSR-16)
     *
     * @param iterable<mixed, mixed> $values Key-value pairs
     * @param null|int|\DateInterval $ttl Time to live
     * @return bool True if all values stored successfully
     * @throws PSRInvalidArgumentException If any key is invalid
     */
    public function setMultiple(iterable $values, null|int|\DateInterval $ttl = null): bool
    {
        $valueArray = is_array($values) ? $values : iterator_to_array($values);
        $success = true;

        foreach ($valueArray as $key => $value) {
            $success = $success && $this->set($key, $value, $ttl);
        }

        return $success;
    }

    /**
     * Delete multiple cache keys (PSR-16)
     *
     * @param iterable<mixed> $keys Cache keys
     * @return bool True if all keys deleted successfully
     * @throws PSRInvalidArgumentException If any key is invalid
     */
    public function deleteMultiple(iterable $keys): bool
    {
        $keyArray = is_array($keys) ? $keys : iterator_to_array($keys);
        $success = true;

        foreach ($keyArray as $key) {
            $success = $success && $this->delete($key);
        }

        return $success;
    }

    /**
     * Get count of keys matching pattern
     *
     * @param string $pattern Pattern to match (supports wildcards *)
     * @return int Number of matching keys
     */
    public function getKeyCount(string $pattern = '*'): int
    {
        return count($this->getKeys($pattern));
    }

    /**
     * Get cache driver capabilities
     *
     * @return array<string, mixed> Driver capabilities and features
     */
    public function getCapabilities(): array
    {
        return [
            'driver' => 'file',
            'features' => [
                'persistent' => true,
                'distributed' => false,      // File cache is local only
                'atomic_operations' => true, // Via file locking
                'pattern_deletion' => true,
                'sorted_sets' => true,
                'counters' => true,
                'expiration' => true,
                'bulk_operations' => true,
                'tags' => true,              // Per-tag index files, flock-guarded
                'key_enumeration' => true,
            ],
            'data_types' => ['string', 'integer', 'float', 'boolean', 'array', 'object'],
            'max_key_length' => 255,        // Filesystem limit
            'max_value_size' => null,       // Limited by disk space
            'directory' => $this->directory,
            'permissions' => substr(sprintf('%o', fileperms($this->directory)), -4),
        ];
    }

    /** Index file holding the keys tagged with $tag (hashed under a tag-only namespace + extension). */
    private function getTagIndexPath(string $tag): string
    {
        return $this->getFilePath(self::TAG_NAMESPACE . $tag, self::TAG_EXT);
    }

    /**
     * Read a tag index as a key set. A missing or unreadable index is an empty set.
     *
     * @return array<string, true>
     */
    private function loadTagIndex(string $indexPath): array
    {
        $index = $this->loadFromFile($indexPath);
        if (!is_array($index)) {
            return [];
        }
        $keys = [];
        foreach (array_keys($index) as $key) {
            $keys[(string) $key] = true;
        }
        return $keys;
    }

    /**
     * Associate a cache key with one or more tags for grouped invalidation.
     *
     * Each tag owns an index file (`md5('_gf_tag:' . $tag) . '.tag'`) listing its keys; the
     * namespace and the extension keep it from ever sharing a path with an entry's .cache/.meta
     * files. The read-modify-write of each index runs under an exclusive flock on a per-tag lock
     * file, so concurrent requests tagging the same tag don't drop each other's keys. Like the Redis
     * driver, tagging does not require the key to exist and re-tagging a pair is idempotent.
     *
     * @param string $key Cache key
     * @param list<string> $tags Array of tags
     * @return bool True if every tag index was updated
     */
    public function addTags(string $key, array $tags): bool
    {
        if ($tags === []) {
            return true;
        }

        $this->validateKey($key);

        $success = true;
        foreach (array_unique(array_map('strval', $tags)) as $tag) {
            $indexPath = $this->getTagIndexPath($tag);
            $result = $this->withLockFile($indexPath . '.lock', function () use ($indexPath, $key): bool {
                $index = $this->loadTagIndex($indexPath);
                if (isset($index[$key])) {
                    return true;
                }
                $index[$key] = true;
                return $this->saveToFile($indexPath, $index);
            }, false);
            $success = $success && $result === true;
        }

        return $success;
    }

    /**
     * Invalidate all cache entries associated with the given tags.
     *
     * For each tag, under its index lock: delete every indexed key, then the index itself. Index
     * entries whose key was already deleted, expired or never written are harmless (deleting a
     * missing key is a no-op), and an unknown tag is a no-op. An overwritten key stays tagged until
     * the tag is invalidated, matching the Redis driver.
     *
     * @param list<string> $tags Array of tags
     * @return bool True if invalidation completed without error
     */
    public function invalidateTags(array $tags): bool
    {
        if ($tags === []) {
            return true;
        }

        $success = true;
        foreach (array_unique(array_map('strval', $tags)) as $tag) {
            $indexPath = $this->getTagIndexPath($tag);
            $result = $this->withLockFile($indexPath . '.lock', function () use ($indexPath): bool {
                $ok = true;
                foreach (array_keys($this->loadTagIndex($indexPath)) as $key) {
                    $ok = $this->del((string) $key) && $ok;
                }
                $relative = $this->toRelative($indexPath);
                $disk = $this->storage->disk($this->disk);
                try {
                    if ($disk->fileExists($relative)) {
                        $disk->delete($relative);
                    }
                } catch (\Throwable) {
                    $ok = false;
                }
                return $ok;
            }, false);
            $success = $success && $result === true;
        }

        return $success;
    }

    /**
     * Remember pattern - get from cache or execute callback and store result
     *
     * @param string $key Cache key
     * @param callable $callback Function to execute if cache miss
     * @param int|null $ttl Time to live in seconds (null = default)
     * @return mixed Cached or computed value
     */
    public function remember(string $key, callable $callback, ?int $ttl = null): mixed
    {
        // If the key exists (even if the stored value is null), return the cached value
        if ($this->has($key)) {
            return $this->get($key);
        }

        $value = $callback();
        $this->set($key, $value, $ttl ?? 3600);
        return $value;
    }

    /**
     * Format bytes to human readable format
     *
     * @param int $size Size in bytes
     * @return string Formatted size
     */
    private function formatBytes(int $size): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = $size > 0 ? (int) floor(log($size, 1024)) : 0;

        if ($power >= count($units)) {
            $power = count($units) - 1;
        }

        return round($size / (1024 ** $power), 2) . ' ' . $units[$power];
    }

    /**
     * Validate cache key according to PSR-16 requirements
     *
     * @param string $key Cache key to validate
     * @throws PSRInvalidArgumentException If key is invalid
     */
    private function validateKey(string $key): void
    {
        if ($key === '') {
            throw CacheException::emptyKey();
        }

        // The key is md5-hashed before it becomes a filename (see getFilePath), so colons are
        // filesystem-safe here. The framework namespaces every cache key with a colon
        // (session:, provider:, user_permissions:, …), and the Redis driver allows them, so this
        // driver must too — banning ':' breaks session caching on a file backend.
        if (strpbrk($key, '{}()/\\@') !== false) {
            throw CacheException::invalidCharacters($key);
        }

        // Filesystem-safe length limit
        if (strlen($key) > 255) {
            throw CacheException::invalidKey($key . ' (exceeds 255 character limit)');
        }
    }

    /**
     * Normalize TTL value to seconds
     *
     * @param null|int|\DateInterval $ttl TTL value
     * @return int|null TTL in seconds or null for no expiration
     */
    private function normalizeTtl(null|int|\DateInterval $ttl): ?int
    {
        if ($ttl === null) {
            return null;
        }

        if ($ttl instanceof \DateInterval) {
            $now = new \DateTimeImmutable();
            $future = $now->add($ttl);
            return $future->getTimestamp() - $now->getTimestamp();
        }

        // Allow 0 to mean immediate expiration
        return max(0, $ttl);
    }
}
