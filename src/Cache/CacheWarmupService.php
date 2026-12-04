<?php

declare(strict_types=1);

namespace Glueful\Cache;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Cache\CacheStore;
use Glueful\Database\Connection;
use Glueful\Helpers\CacheHelper;
use Glueful\Logging\FrameworkLogger;

/**
 * Cache Warmup Service
 *
 * Provides intelligent cache warming strategies to improve application performance
 * by pre-loading frequently accessed data into cache during low-usage periods.
 */
class CacheWarmupService
{
    /**
     * @var CacheStore<mixed>
     */
    private CacheStore $cache;
    private Connection $db;
    private ?ApplicationContext $context;

    /**
     * @param CacheStore<mixed>|null $cache
     */
    public function __construct(
        ?CacheStore $cache = null,
        ?Connection $connection = null,
        ?ApplicationContext $context = null
    ) {
        $this->context = $context;
        // Set up cache - try provided instance or get from container
        if ($cache !== null) {
            $this->cache = $cache;
        } else {
            // If no cache provided, try to get from helper
            $created = CacheHelper::createCacheInstance();
            if ($created === null) {
                throw new \RuntimeException(
                    'CacheStore is required for warmup service: Unable to create cache instance.'
                );
            }
            $this->cache = $created;
        }

        // Set up database connection
        $this->db = $connection ?? Connection::fromContext($context);
    }

    /** @var array<string, string> Default warmup strategies mapping strategy names to method names */
    private static array $strategies = [
        'config' => 'warmupConfiguration',
        'permissions' => 'warmupPermissions',
        'roles' => 'warmupRoles',
        'users' => 'warmupActiveUsers',
        'metadata' => 'warmupMetadata'
    ];

    /**
     * @var array{
     *   total_items: int,
     *   cache_hits: int,
     *   cache_misses: int,
     *   errors: int,
     *   start_time: float,
     *   end_time: float
     * }
     */
    private static array $stats = [
        'total_items' => 0,
        'cache_hits' => 0,
        'cache_misses' => 0,
        'errors' => 0,
        'start_time' => 0.0,
        'end_time' => 0.0
    ];

    /**
     * Warm up all critical cache data
     */
    /**
     * @param list<string> $strategies
     * @return array{
     *   status: string,
     *   duration: float,
     *   statistics: array{
     *     total_items: int,
     *     cache_hits: int,
     *     cache_misses: int,
     *     errors: int,
     *     start_time: float,
     *     end_time: float
     *   },
     *   results: array<string, array{status: string, items: int, message: string}>
     * }
     */
    public function warmupAll(array $strategies = []): array
    {
        self::$stats['start_time'] = microtime(true);
        if ($strategies === []) {
            $strategies = array_keys(self::$strategies);
        }
        $results = [];

        foreach ($strategies as $strategy) {
            if (isset(self::$strategies[$strategy])) {
                try {
                    $result = $this->executeStrategy($strategy);
                    $results[$strategy] = $result;
                    self::$stats['total_items'] += $result['items'] ?? 0;
                } catch (\Exception $e) {
                    self::$stats['errors']++;
                    $results[$strategy] = [
                        'status' => 'error',
                        'message' => $e->getMessage(),
                        'items' => 0
                    ];
                    FrameworkLogger::for($this->context)->warning(
                        'Cache warmup strategy failed',
                        ['strategy' => $strategy, 'error' => $e->getMessage()]
                    );
                }
            }
        }

        self::$stats['end_time'] = microtime(true);
        $duration = self::$stats['end_time'] - self::$stats['start_time'];

        return [
            'status' => 'completed',
            'duration' => round($duration, 3),
            'statistics' => self::$stats,
            'results' => $results
        ];
    }

    /**
     * Warm up configuration data
     *
     * @used-by self::warmupAll() Called dynamically
     * @internal This method is called dynamically through the $strategies array
     */
    /**
     * @return array{status: string, items: int, message: string}
     */
    private function warmupConfiguration(): array
    {
        $items = 0;
        $configKeys = [
            'app.name',
            'app.version',
            'app.debug',
            'security.default_level',
            'cache.default',
            'logging.log_level'
        ];

        foreach ($configKeys as $key) {
            try {
                $cacheKey = "config:$key";

                if (!$this->cache->has($cacheKey)) {
                    // Get config value and cache it
                    $value = $this->getConfig($key);
                    if ($value !== null) {
                        $this->cache->set($cacheKey, $value, 3600); // Cache for 1 hour
                        $items++;
                        self::$stats['cache_misses']++;
                    }
                } else {
                    self::$stats['cache_hits']++;
                }
            } catch (\Exception $e) {
                FrameworkLogger::for($this->context)->warning(
                    'Config warmup failed',
                    ['key' => $key, 'error' => $e->getMessage()]
                );
            }
        }

        return [
            'status' => 'success',
            'items' => $items,
            'message' => "Warmed up $items configuration items"
        ];
    }

    /**
     * Warm up permissions data
     *
     * @used-by self::warmupAll() Called dynamically
     * @internal This method is called dynamically through the $strategies array
     */
    /**
     * @return array{status: string, items: int, message: string}
     */
    private function warmupPermissions(): array
    {
        if (!$this->tableExists('permissions')) {
            return ['status' => 'skipped', 'items' => 0, 'message' => 'Permissions table not found'];
        }

        $items = 0;

        try {
            // Cache all permissions
            $permissions = $this->db->table('permissions')
                ->select(['id', 'name', 'description'])
                ->where('status', 'active')
                ->get();

            foreach ($permissions as $permission) {
                $cacheKey = "permission:name:{$permission['name']}";
                if (!$this->cache->has($cacheKey)) {
                    $this->cache->set($cacheKey, $permission, 1800); // Cache for 30 minutes
                    $items++;
                    self::$stats['cache_misses']++;
                } else {
                    self::$stats['cache_hits']++;
                }
            }

            // Cache permission hierarchy
            $hierarchyKey = 'permissions:hierarchy';
            if (!$this->cache->has($hierarchyKey)) {
                $this->cache->set($hierarchyKey, $permissions, 1800);
                self::$stats['cache_misses']++;
            } else {
                self::$stats['cache_hits']++;
            }

            return [
                'status' => 'success',
                'items' => $items,
                'message' => "Warmed up $items permissions"
            ];
        } catch (\Exception $e) {
            return [
                'status' => 'error',
                'items' => 0,
                'message' => 'Error warming permissions: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Warm up roles data
     *
     * @used-by self::warmupAll() Called dynamically
     * @internal This method is called dynamically through the $strategies array
     */
    /**
     * @return array{status: string, items: int, message: string}
     */
    private function warmupRoles(): array
    {
        if (!$this->tableExists('roles')) {
            return ['status' => 'skipped', 'items' => 0, 'message' => 'Roles table not found'];
        }

        $items = 0;

        try {
            // Cache all roles
            $roles = $this->db->table('roles')
                ->select(['id', 'uuid', 'name', 'description'])
                ->where('status', 'active')
                ->get();

            foreach ($roles as $role) {
                $cacheKey = "role:uuid:{$role['uuid']}";
                if (!$this->cache->has($cacheKey)) {
                    $this->cache->set($cacheKey, $role, 1800); // Cache for 30 minutes
                    $items++;
                    self::$stats['cache_misses']++;
                } else {
                    self::$stats['cache_hits']++;
                }

                // Cache by name as well
                $nameKey = "role:name:{$role['name']}";
                if (!$this->cache->has($nameKey)) {
                    $this->cache->set($nameKey, $role, 1800);
                    $items++;
                }
            }

            return [
                'status' => 'success',
                'items' => $items,
                'message' => "Warmed up $items roles"
            ];
        } catch (\Exception $e) {
            return [
                'status' => 'error',
                'items' => 0,
                'message' => 'Error warming roles: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Warm up active users data
     *
     * @used-by self::warmupAll() Called dynamically
     * @internal This method is called dynamically through the $strategies array
     */
    /**
     * @return array{status: string, items: int, message: string}
     */
    private function warmupActiveUsers(): array
    {
        if (!$this->tableExists('users')) {
            return ['status' => 'skipped', 'items' => 0, 'message' => 'Users table not found'];
        }

        $items = 0;

        try {
            // Cache recently active users (last 24 hours)
            $twentyFourHoursAgo = date('Y-m-d H:i:s', strtotime('-24 hours'));
            $activeUsers = $this->db->table('users')
                ->select(['id', 'uuid', 'username', 'email', 'status'])
                ->where('status', 'active')
                ->where('last_login_at', '>', $twentyFourHoursAgo)
                ->limit(100) // Limit to most recent 100 active users
                ->get();

            foreach ($activeUsers as $user) {
                $cacheKey = "user:uuid:{$user['uuid']}";
                if (!$this->cache->has($cacheKey)) {
                    // Remove sensitive data before caching
                    unset($user['password'], $user['remember_token']);
                    $this->cache->set($cacheKey, $user, 900); // Cache for 15 minutes
                    $items++;
                    self::$stats['cache_misses']++;
                } else {
                    self::$stats['cache_hits']++;
                }
            }

            return [
                'status' => 'success',
                'items' => $items,
                'message' => "Warmed up $items active users"
            ];
        } catch (\Exception $e) {
            return [
                'status' => 'error',
                'items' => 0,
                'message' => 'Error warming active users: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Warm up system metadata
     *
     * @used-by self::warmupAll() Called dynamically
     * @internal This method is called dynamically through the $strategies array
     */
    /**
     * @return array{status: string, items: int, message: string}
     */
    private function warmupMetadata(): array
    {
        $items = 0;
        $metadata = [
            'system:version' => $this->getConfig('app.version', '1.0.0'),
            'system:environment' => env('APP_ENV', 'production'),
            'system:timezone' => date_default_timezone_get(),
            'system:php_version' => PHP_VERSION,
            'system:warmup_timestamp' => time()
        ];

        foreach ($metadata as $key => $value) {
            if (!$this->cache->has($key)) {
                $this->cache->set($key, $value, 7200); // Cache for 2 hours
                $items++;
                self::$stats['cache_misses']++;
            } else {
                self::$stats['cache_hits']++;
            }
        }

        return [
            'status' => 'success',
            'items' => $items,
            'message' => "Warmed up $items metadata items"
        ];
    }

    /**
     * Schedule periodic cache warmup
     *
     * @api Public API method for console commands and controllers
     */
    /**
     * @param array{interval?: int, strategies?: list<string>} $options
     */
    public function scheduleWarmup(array $options = []): void
    {
        $interval = $options['interval'] ?? 3600; // Default: every hour
        $strategies = $options['strategies'] ?? [];
        $lastWarmup = $this->cache->get('warmup:last_run', 0);

        if (time() - $lastWarmup >= $interval) {
            // Run warmup in background if possible
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }

            $result = $this->warmupAll($strategies);
            $this->cache->set('warmup:last_run', time(), $interval * 2);
            $this->cache->set('warmup:last_result', $result, $interval * 2);

            FrameworkLogger::for($this->context)->info(
                'Cache warmup completed',
                ['status' => $result['status'], 'duration' => $result['duration']]
            );
        }
    }

    /**
     * Check if a database table exists
     */
    private function tableExists(string $tableName): bool
    {
        try {
            $this->db->table($tableName)->selectRaw('1')->limit(1)->get();
            return true;
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * Get warmup statistics
     *
     * @api Public API method for monitoring and debugging
     */
    /**
     * @return array{
     *   total_items: int,
     *   cache_hits: int,
     *   cache_misses: int,
     *   errors: int,
     *   start_time: float,
     *   end_time: float
     * }
     */
    public static function getStats(): array
    {
        return self::$stats;
    }

    /**
     * Get last warmup result
     *
     * @api Public API method for monitoring cache warmup status
     */
    /**
     * @return array{
     *   status: string,
     *   duration: float,
     *   statistics: array{
     *     total_items: int,
     *     cache_hits: int,
     *     cache_misses: int,
     *     errors: int,
     *     start_time: float,
     *     end_time: float
     *   },
     *   results: array<string, array{status: string, items: int, message: string}>
     * }|null
     */
    public function getLastWarmupResult(): ?array
    {
        return $this->cache->get('warmup:last_result');
    }

    /**
     * Clear warmup cache
     *
     * @api Public API method for cache management
     */
    public function clearWarmupCache(): bool
    {
        $patterns = [
            'config:*',
            'permission:*',
            'role:*',
            'user:*',
            'system:*',
            'warmup:*'
        ];

        $success = true;
        foreach ($patterns as $pattern) {
            if (!$this->cache->deletePattern($pattern)) {
                $success = false;
            }
        }

        return $success;
    }

    /**
     * Reset warmup statistics
     *
     * @api Public API method for monitoring
     */
    public static function resetStats(): void
    {
        self::$stats = [
            'total_items' => 0,
            'cache_hits' => 0,
            'cache_misses' => 0,
            'errors' => 0,
            'start_time' => 0.0,
            'end_time' => 0.0
        ];
    }

    /**
     * Execute a warmup strategy by name.
     *
     * @param string $strategy
     * @return array{status: string, items: int, message: string}
     */
    private function executeStrategy(string $strategy): array
    {
        switch ($strategy) {
            case 'config':
                return $this->warmupConfiguration();
            case 'permissions':
                return $this->warmupPermissions();
            case 'roles':
                return $this->warmupRoles();
            case 'users':
                return $this->warmupActiveUsers();
            case 'metadata':
                return $this->warmupMetadata();
            default:
                return ['status' => 'skipped', 'items' => 0, 'message' => 'Unknown strategy'];
        }
    }

    private function getConfig(string $key, mixed $default = null): mixed
    {
        if ($this->context === null) {
            return $default;
        }

        return config($this->context, $key, $default);
    }
}
