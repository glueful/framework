<?php

namespace Glueful\Services;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Cache\CacheStore;
use Glueful\Database\Connection;
use Glueful\Helpers\CacheHelper;
use Glueful\Logging\FrameworkLogger;

/**
 * Health Service
 *
 * Provides shared health check functionality for both CLI and HTTP endpoints.
 * All checks use the framework's abstraction layers (QueryBuilder, CacheStore)
 * to ensure consistent behavior across different database and cache drivers.
 */
class HealthService
{
    /** @var self|null Singleton instance */
    private static ?self $instance = null;

    /** @var CacheStore<mixed> Cache driver instance */
    private CacheStore $cache;

    /** @var Connection Database connection instance */
    private Connection $connection;

    /** @var array<string, array{result: array<string, mixed>, timestamp: float}> In-memory cache for health checks */
    private static array $healthCache = [];

    private ?ApplicationContext $context;

    /**
     * Constructor
     *
     * @param CacheStore<mixed>|null $cache
     */
    public function __construct(
        ?CacheStore $cache = null,
        ?Connection $connection = null,
        ?ApplicationContext $context = null
    ) {
        $this->context = $context;
        $cache = $cache ?? CacheHelper::createCacheInstance($this->context);
        if ($cache === null) {
            throw new \RuntimeException(
                'CacheStore is required for HealthService: Unable to create cache instance.'
            );
        }
        $this->cache = $cache;

        $this->connection = $connection ?? Connection::fromContext($this->context);
    }

    /**
     * Get singleton instance
     */
    private static function getInstance(?ApplicationContext $context = null): self
    {
        if (self::$instance === null) {
            self::$instance = new self(null, null, $context);
        } elseif ($context !== null && self::$instance->context !== $context) {
            // A different (or no) context built the instance — recreate so base paths and
            // connections belong to the caller's application, not a stale one.
            self::$instance = new self(null, null, $context);
        }

        return self::$instance;
    }

    /**
     * Check database connectivity and functionality using QueryBuilder abstraction
     *
     * @return array<string, mixed>
     */
    public static function checkDatabase(?ApplicationContext $context = null): array
    {
        return self::getInstance($context)->performDatabaseCheck();
    }

    /**
     * Perform database health check using fluent QueryBuilder
     *
     * @return array<string, mixed>
     */
    private function performDatabaseCheck(): array
    {
        // Use in-memory cache to prevent duplicate queries within the same request (5 second TTL)
        $cacheKey = 'database';
        if (isset(self::$healthCache[$cacheKey])) {
            $cached = self::$healthCache[$cacheKey];
            if ((microtime(true) - $cached['timestamp']) < 5.0) {
                return $cached['result'];
            }
        }

        try {
            // Test 1: Basic connectivity with QueryBuilder raw query
            $testResult = $this->connection->query()->executeRawFirst('SELECT 1 as test');

            // Get current database name for debugging
            $dbName = $this->getCurrentDatabaseName();

            // Test 2: Check if migrations table exists and is accessible
            $migrationCount = $this->connection->table('migrations')->count();

            $result = [
                'status' => 'ok',
                'message' => 'Database connection and QueryBuilder operational',
                'driver' => $this->connection->getDriverName(),
                'database' => $dbName,
                'migrations_applied' => $migrationCount,
                'connectivity_test' => $testResult !== null && $testResult !== []
            ];
        } catch (\PDOException $e) {
            // Check if it's a table not found error (migrations not run) vs actual connection error
            $msg = $e->getMessage();
            if (
                str_contains($msg, 'migrations') &&
                (str_contains($msg, "doesn't exist") ||
                 str_contains($msg, 'does not exist') ||
                 str_contains($msg, 'no such table') ||
                 str_contains($msg, 'Undefined table') ||
                 str_contains($msg, '42P01'))  // PostgreSQL error code for undefined table
            ) {
                $result = [
                    'status' => 'warning',
                    'message' => 'Database connected but migrations table not found',
                    'driver' => $this->connection->getDriverName(),
                    'database' => $this->getCurrentDatabaseName(),
                    'suggestion' => 'Run: php glueful migrate:run',
                ];
            } else {
                $result = [
                    'status' => 'error',
                    'message' => $this->failureMessage('Database connection failed', $e),
                    'type' => 'connection_error'
                ];
            }
        } catch (\Exception $e) {
            // Check if it's a table not found error (migrations not run)
            $msg = $e->getMessage();
            if (
                str_contains($msg, 'migrations') &&
                (str_contains($msg, "doesn't exist") ||
                 str_contains($msg, 'does not exist') ||
                 str_contains($msg, 'no such table'))
            ) {
                $result = [
                    'status' => 'warning',
                    'message' => 'Database connected but migrations not run',
                    'driver' => $this->connection->getDriverName(),
                    'database' => $this->getCurrentDatabaseName(),
                    'suggestion' => 'Run: php glueful migrate:run'
                ];
            } else {
                $result = [
                    'status' => 'error',
                    'message' => $this->failureMessage('Database error', $e),
                    'type' => 'query_error'
                ];
            }
        }

        // Cache the result
        self::$healthCache[$cacheKey] = [
            'result' => $result,
            'timestamp' => microtime(true)
        ];

        return $result;
    }

    /**
     * Check cache connectivity and functionality
     *
     * @return array<string, mixed>
     */
    public static function checkCache(?ApplicationContext $context = null): array
    {
        return self::getInstance($context)->performCacheCheck();
    }

    /**
     * Perform cache health check using injected cache driver
     *
     * @return array<string, mixed>
     */
    private function performCacheCheck(): array
    {
        try {
            // Test cache write/read/delete operations
            $testKey = 'health_check_' . time();
            $testValue = 'health_test_' . uniqid();

            $this->cache->set($testKey, $testValue, 60);
            $retrieved = $this->cache->get($testKey);
            $this->cache->delete($testKey);

            if ($retrieved === $testValue) {
                return [
                    'status' => 'ok',
                    'message' => 'Cache is working properly',
                    'driver' => $this->getConfig('cache.default', 'unknown'),
                    'operations' => 'read/write/delete functional'
                ];
            } else {
                return [
                    'status' => 'error',
                    'message' => 'Cache read/write test failed',
                    'expected' => $testValue,
                    'received' => $retrieved
                ];
            }
        } catch (\Exception $e) {
            return [
                'status' => 'error',
                'message' => $this->failureMessage('Cache error', $e)
            ];
        }
    }

    /**
     * Check required PHP extensions
     *
     * @return array<string, mixed>
     */
    public static function checkExtensions(): array
    {
        $required = ['pdo', 'json', 'mbstring', 'openssl'];
        $missing = [];
        $loaded = [];

        foreach ($required as $extension) {
            if (!extension_loaded($extension)) {
                $missing[] = $extension;
            } else {
                $loaded[] = $extension;
            }
        }

        if ($missing === []) {
            return [
                'status' => 'ok',
                'message' => 'All required extensions are loaded',
                'loaded' => $loaded
            ];
        } else {
            return [
                'status' => 'error',
                'message' => 'Missing required extensions: ' . implode(', ', $missing),
                'missing' => $missing,
                'loaded' => $loaded
            ];
        }
    }

    /**
     * Check application configuration
     */
    /**
     * @return array<string, mixed>
     */
    public static function checkConfiguration(?ApplicationContext $context = null): array
    {
        $instance = self::getInstance($context);
        $issues = [];
        $recommendations = [];

        // Critical configuration checks
        if (env('JWT_KEY') === null || env('JWT_KEY') === '' || env('JWT_KEY') === 'your-secure-jwt-key-here') {
            $issues[] = 'JWT_KEY not properly configured';
        }

        if (env('APP_KEY') === null || env('APP_KEY') === '' || env('APP_KEY') === 'generate-secure-32-char-key-here') {
            $issues[] = 'APP_KEY not properly configured';
        }

        // Check .env file exists
        $envPath = $instance->getBasePath('.env');
        if (!file_exists($envPath)) {
            $issues[] = '.env file not found';
        }

        // Integrate production environment validation
        if (env('APP_ENV') === 'production') {
            $prodValidation = \Glueful\Security\SecurityManager::validateProductionEnvironment();

            // Convert production warnings to health check issues
            foreach ($prodValidation['warnings'] as $warning) {
                $issues[] = "Production: $warning";
            }

            // Recommendations are ADVISORY: they ride along under their own key and never
            // degrade the status — a host that deliberately runs without a CSP is not unhealthy,
            // and health status is what monitors alert on.
            foreach ($prodValidation['recommendations'] as $recommendation) {
                $recommendations[] = "Production: $recommendation";
            }
        }

        $advice = $recommendations !== [] ? ['recommendations' => $recommendations] : [];

        if ($issues !== []) {
            return [
                'status' => 'error',
                'message' => 'Critical configuration issues detected',
                'issues' => $issues,
            ] + $advice;
        }

        return [
            'status' => 'ok',
            'message' => 'Configuration is valid',
            'environment' => env('APP_ENV', 'unknown')
        ] + $advice;
    }

    /**
     * Get overall system health status
     */
    /**
     * @return array<string, mixed>
     */
    public static function getOverallHealth(?ApplicationContext $context = null): array
    {
        $instance = self::getInstance($context);
        $checks = [
            'database' => self::checkDatabase($context),
            'cache' => self::checkCache($context),
            'extensions' => self::checkExtensions(),
            'config' => self::checkConfiguration($context)
        ];

        // Determine overall status
        $hasErrors = false;
        $hasWarnings = false;

        foreach ($checks as $check) {
            if ($check['status'] === 'error') {
                $hasErrors = true;
            } elseif ($check['status'] === 'warning') {
                $hasWarnings = true;
            }
        }

        $overallStatus = 'ok';
        if ($hasErrors) {
            $overallStatus = 'error';
        } elseif ($hasWarnings) {
            $overallStatus = 'warning';
        }

        return [
            'status' => $overallStatus,
            'timestamp' => date('c'),
            'version' => $instance->getConfig('app.version', '1.0.0'),
            'environment' => env('APP_ENV', 'unknown'),
            'checks' => $checks
        ];
    }

    private function getConfig(string $key, mixed $default = null): mixed
    {
        if ($this->context === null) {
            return $default;
        }

        return config($this->context, $key, $default);
    }

    /**
     * A check's failure message. Health endpoints are public, and exception text can name
     * hosts, users or paths, so it is shown only with app.debug on; otherwise it is logged.
     */
    private function failureMessage(string $summary, \Throwable $e): string
    {
        if ((bool) $this->getConfig('app.debug', false)) {
            return $summary . ': ' . $e->getMessage();
        }

        FrameworkLogger::for($this->context)->error('[Health] ' . $summary, ['exception' => $e]);

        return $summary;
    }

    /**
     * Get the current database name for debugging
     */
    private function getCurrentDatabaseName(): ?string
    {
        try {
            $driver = $this->connection->getDriverName();
            $query = match ($driver) {
                'pgsql' => 'SELECT current_database() as db',
                'mysql' => 'SELECT DATABASE() as db',
                'sqlite' => null,
                default => null,
            };

            if ($query === null) {
                return $driver === 'sqlite' ? 'SQLite (file-based)' : null;
            }

            $result = $this->connection->query()->executeRawFirst($query);
            return $result['db'] ?? null;
        } catch (\Throwable) {
            return null;
        }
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
     * Convert health service result to SystemCheckCommand format
     */
    /**
     * @param array<string, mixed> $healthResult
     * @return array<string, mixed>
     */
    public static function convertToSystemCheckFormat(array $healthResult): array
    {
        $passed = $healthResult['status'] === 'ok';
        $details = [];

        // Add details from various health result fields
        if (isset($healthResult['driver'])) {
            $details[] = 'Driver: ' . $healthResult['driver'];
        }

        if (isset($healthResult['migrations_applied'])) {
            $details[] = 'Migrations applied: ' . $healthResult['migrations_applied'];
        }

        if (isset($healthResult['loaded'])) {
            $details[] = 'Loaded extensions: ' . implode(', ', $healthResult['loaded']);
        }

        if (isset($healthResult['missing'])) {
            $details = array_merge($details, array_map(fn($ext) => "Missing: $ext", $healthResult['missing']));
        }

        if (isset($healthResult['issues'])) {
            $details = array_merge($details, $healthResult['issues']);
        }

        if (isset($healthResult['warnings'])) {
            $details = array_merge($details, array_map(fn($w) => "Warning: $w", $healthResult['warnings']));
        }

        if (isset($healthResult['recommendations'])) {
            $details = array_merge(
                $details,
                array_map(fn($r) => "Recommendation: $r", $healthResult['recommendations'])
            );
        }

        if (isset($healthResult['suggestion'])) {
            $details[] = 'Suggestion: ' . $healthResult['suggestion'];
        }

        return [
            'passed' => $passed,
            'message' => $healthResult['message'],
            'details' => $details
        ];
    }
}
