<?php

namespace Glueful\Tasks;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Cache\CacheFactory;
use Glueful\Cache\Drivers\FileCacheDriver;

/**
 * Removes the file cache's expired entries. Redis and Memcached expire their own.
 *
 * Works on the folder the file cache uses (`cache.stores.file.path`, else storage/cache). That
 * folder also holds the compiled container, the route cache and other files that are not cache
 * entries; they are left alone.
 */
class CacheMaintenanceTask
{
    /** @var array{cache_cleared: bool, expired_keys_removed: int, cache_size_before: int, cache_size_after: int, errors: string[]} */
    private array $stats = [
        'cache_cleared' => false,
        'expired_keys_removed' => 0,
        'cache_size_before' => 0,
        'cache_size_after' => 0,
        'errors' => []
    ];

    private ?ApplicationContext $context;

    public function __construct(?ApplicationContext $context = null)
    {
        $this->context = $context;
    }

    public function clearExpiredKeys(): void
    {
        try {
            $cacheDir = CacheFactory::fileCachePath($this->context);

            if (!is_dir($cacheDir)) {
                return;
            }

            $this->stats['cache_size_before'] = $this->calculateCacheSize($cacheDir);

            $cache = CacheFactory::create('file', $this->context);
            if ($cache instanceof FileCacheDriver) {
                $this->stats['expired_keys_removed'] += $cache->purgeExpired();
            }

            $this->stats['cache_size_after'] = $this->calculateCacheSize($cacheDir);
            $this->stats['cache_cleared'] = true;
        } catch (\Exception $e) {
            $this->stats['errors'][] = "Failed to clear expired cache keys: " . $e->getMessage();
        }
    }

    private function calculateCacheSize(string $cacheDir): int
    {
        $size = 0;
        $files = glob(rtrim($cacheDir, '/') . '/*');
        if ($files === false) {
            $files = [];
        }

        foreach ($files as $file) {
            if (is_file($file)) {
                $fileSize = filesize($file);
                if ($fileSize !== false) {
                    $size += $fileSize;
                }
            }
        }

        return $size;
    }

    /**
     * Records the maintenance statistics in stats.json. Cache files need no defragmenting.
     */
    public function optimizeCache(): void
    {
        try {
            $this->updateCacheStatistics();
        } catch (\Exception $e) {
            $this->stats['errors'][] = "Failed to optimize cache: " . $e->getMessage();
        }
    }

    private function updateCacheStatistics(): void
    {
        $cacheDir = CacheFactory::fileCachePath($this->context);
        if (!is_dir($cacheDir)) {
            return;
        }

        $stats = [
            'last_maintenance' => time(),
            'keys_removed' => $this->stats['expired_keys_removed'],
            'size_before' => $this->stats['cache_size_before'],
            'size_after' => $this->stats['cache_size_after']
        ];

        file_put_contents($cacheDir . 'stats.json', json_encode($stats, JSON_PRETTY_PRINT));
    }

    public function logResults(): void
    {
        $timestamp = date('Y-m-d H:i:s');
        // The application keeps writing to the cache meanwhile, so it may have grown.
        $spaceSaved = max(0, $this->stats['cache_size_before'] - $this->stats['cache_size_after']);

        $message = sprintf(
            "[%s] Cache maintenance completed:\n" .
            "- Cache cleared: %s\n" .
            "- Expired keys removed: %d\n" .
            "- Space saved: %s\n" .
            "- Cache size before: %s\n" .
            "- Cache size after: %s\n",
            $timestamp,
            $this->stats['cache_cleared'] ? 'Yes' : 'No',
            $this->stats['expired_keys_removed'],
            $this->formatBytes($spaceSaved),
            $this->formatBytes($this->stats['cache_size_before']),
            $this->formatBytes($this->stats['cache_size_after'])
        );

        if (count($this->stats['errors']) > 0) {
            $message .= "Errors:\n- " . implode("\n- ", $this->stats['errors']) . "\n";
        }

        $logFile = $this->getBasePath('storage/logs/cache-maintenance.log');
        $logDir = dirname($logFile);

        if (!is_dir($logDir)) {
            mkdir($logDir, 0755, true);
        }

        file_put_contents($logFile, $message . "\n", FILE_APPEND);
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes === 0) {
            return '0 B';
        }

        $units = ['B', 'KB', 'MB', 'GB'];
        $i = (int) floor(log($bytes, 1024));

        return round($bytes / (1024 ** $i), 2) . ' ' . $units[$i];
    }

    private function getBasePath(string $path = ''): string
    {
        if ($this->context !== null) {
            return base_path($this->context, $path);
        }

        $root = getcwd() ?: '.';
        if ($path === '') {
            return $root;
        }

        return rtrim($root, '/') . '/' . ltrim($path, '/');
    }

    /**
     * @param array<string, mixed> $parameters
     * @return array{cache_cleared: bool, expired_keys_removed: int, cache_size_before: int,
     *               cache_size_after: int, errors: string[]}
     */
    public function handle(array $parameters = []): array
    {
        // Parameters are reserved for future configuration options
        unset($parameters);

        $this->clearExpiredKeys();
        $this->optimizeCache();
        $this->logResults();

        return $this->stats;
    }
}
