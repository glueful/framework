<?php

declare(strict_types=1);

namespace Glueful\Database;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Logging\FrameworkLogger;

/**
 * Development Query Monitor
 *
 * Provides comprehensive query monitoring, logging, and optimization detection
 * specifically designed for development environments to improve developer experience.
 */
class DevelopmentQueryMonitor
{
    private static ?ApplicationContext $context = null;

    /** Whether old queries-*.log files were pruned in this process. */
    private static bool $queryLogsPruned = false;

    public static function setContext(?ApplicationContext $context): void
    {
        self::$context = $context;
    }
    /**
     * @var bool Whether monitoring is enabled
     */
    private static bool $enabled = false;

    /**
     * @var array<int, array{sql: string, normalized_sql: string, params: array<string, mixed>,
     *                       execution_time: float, purpose: string, timestamp: float,
     *                       memory_usage: int, backtrace: array<int, array{file: string,
     *                       line: int, function: string}>, hash: string}>
     *      Query execution log
     */
    private static array $queryLog = [];

    /**
     * @var array<string, array{count: int, first_seen: float,
     *                          queries: array<int, array{sql: string, normalized_sql: string,
     *                          params: array<string, mixed>, execution_time: float, purpose: string,
     *                          timestamp: float, memory_usage: int, backtrace: array<int,
     *                          array{file: string, line: int, function: string}>, hash: string}>}>
     *      N+1 query detection data
     */
    private static array $queryPatterns = [];

    /**
     * @var float Slow query threshold in seconds
     */
    private static float $slowQueryThreshold = 0.5;

    /**
     * @var int Maximum queries before N+1 warning
     */
    private static int $nPlusOneThreshold = 10;

    /**
     * @var array{total_queries: int, total_time: float, slow_queries: int, duplicate_queries: int}
     *      Current request query statistics
     */
    private static array $requestStats = [
        'total_queries' => 0,
        'total_time' => 0.0,
        'slow_queries' => 0,
        'duplicate_queries' => 0
    ];

    /**
     * Enable development query monitoring
     */
    public static function enable(): void
    {
        if (env('APP_ENV') !== 'development') {
            return; // Only enable in development
        }

        self::$enabled = true;
        self::$slowQueryThreshold = (float) env('SLOW_QUERY_THRESHOLD', 0.5);
        self::$nPlusOneThreshold = (int) env('N_PLUS_ONE_THRESHOLD', 10);

        // Register shutdown function to display summary
        register_shutdown_function([self::class, 'displayRequestSummary']);
    }

    /**
     * Log a query execution
     *
     * @param array<string, mixed> $params
     */
    public static function logQuery(string $sql, array $params, float $executionTime, string $purpose = ''): void
    {
        if (!self::$enabled) {
            return;
        }

        $queryHash = md5($sql . serialize($params));
        $normalizedSql = self::normalizeQuery($sql);


        $logEntry = [
            'sql' => $sql,
            'normalized_sql' => $normalizedSql,
            'params' => $params,
            'execution_time' => $executionTime,
            'purpose' => $purpose,
            'timestamp' => microtime(true),
            'memory_usage' => memory_get_usage(true),
            'backtrace' => self::getRelevantBacktrace(),
            'hash' => $queryHash
        ];

        self::$queryLog[] = $logEntry;
        self::updateRequestStats($logEntry);
        self::detectQueryPatterns($sql, $logEntry);

        // Check for slow query
        if ($executionTime > self::$slowQueryThreshold) {
            self::handleSlowQuery($logEntry);
        }

        // Log to file if enabled
        if ((bool) env('LOG_QUERIES_TO_FILE', true)) {
            self::logToFile($logEntry);
        }
    }

    /**
     * Update request statistics
     *
     * @param array{sql: string, normalized_sql: string, params: array<string, mixed>,
     *               execution_time: float, purpose: string, timestamp: float,
     *               memory_usage: int, backtrace: array<int, array{file: string,
     *               line: int, function: string}>, hash: string} $logEntry
     */
    private static function updateRequestStats(array $logEntry): void
    {
        self::$requestStats['total_queries']++;
        self::$requestStats['total_time'] += $logEntry['execution_time'];

        if ($logEntry['execution_time'] > self::$slowQueryThreshold) {
            self::$requestStats['slow_queries']++;
        }

        // Check for duplicate queries
        $hash = $logEntry['hash'];
        $existingQueries = array_filter(self::$queryLog, fn($q) => $q['hash'] === $hash);
        if (count($existingQueries) > 1) {
            self::$requestStats['duplicate_queries']++;
        }
    }

    /**
     * Detect query patterns for N+1 detection
     *
     * @param array{sql: string, normalized_sql: string, params: array<string, mixed>,
     *               execution_time: float, purpose: string, timestamp: float,
     *               memory_usage: int, backtrace: array<int, array{file: string,
     *               line: int, function: string}>, hash: string} $logEntry
     */
    private static function detectQueryPatterns(string $originalSql, array $logEntry): void
    {
        $pattern = self::extractQueryPattern($originalSql);

        if (!isset(self::$queryPatterns[$pattern])) {
            self::$queryPatterns[$pattern] = [
                'count' => 0,
                'first_seen' => microtime(true),
                'queries' => []
            ];
        }

        self::$queryPatterns[$pattern]['count']++;
        self::$queryPatterns[$pattern]['queries'][] = $logEntry;

        // Check for potential N+1
        if (self::$queryPatterns[$pattern]['count'] > self::$nPlusOneThreshold) {
            self::handlePotentialNPlusOne($pattern, self::$queryPatterns[$pattern]);
        }
    }

    /**
     * Handle slow query detection
     *
     * @param array{sql: string, normalized_sql: string, params: array<string, mixed>,
     *               execution_time: float, purpose: string, timestamp: float,
     *               memory_usage: int, backtrace: array<int, array{file: string,
     *               line: int, function: string}>, hash: string} $logEntry
     */
    private static function handleSlowQuery(array $logEntry): void
    {
        $message = sprintf(
            "SLOW QUERY DETECTED: %.3fs - %s",
            $logEntry['execution_time'],
            substr($logEntry['sql'], 0, 100) . (strlen($logEntry['sql']) > 100 ? '...' : '')
        );

        FrameworkLogger::for(self::$context)->warning('Slow query detected', [
            'execution_time_s' => round($logEntry['execution_time'], 3),
            'sql' => $logEntry['sql'],
        ]);

        // Display in browser console if possible (only for non-API requests)
        if (!headers_sent() && (bool) env('SHOW_QUERY_WARNINGS', true) && !self::isApiRequest()) {
            echo "<script>console.warn(" . json_encode($message) . ");</script>";
        }
    }

    /**
     * Handle potential N+1 query detection
     *
     * @param array{count: int, first_seen: float, queries: array<int,
     *               array{sql: string, normalized_sql: string, params: array<string, mixed>,
     *               execution_time: float, purpose: string, timestamp: float,
     *               memory_usage: int, backtrace: array<int, array{file: string,
     *               line: int, function: string}>, hash: string}>} $patternData
     */
    private static function handlePotentialNPlusOne(string $pattern, array $patternData): void
    {
        $count = $patternData['count'];
        $timeSpan = microtime(true) - $patternData['first_seen'];

        $message = sprintf(
            "POTENTIAL N+1 QUERY: Pattern '%s' executed %d times in %.3fs",
            $pattern,
            $count,
            $timeSpan
        );

        $logger = FrameworkLogger::for(self::$context);
        $logger->warning('Potential N+1 query', [
            'pattern' => $pattern,
            'count' => $count,
            'time_span_s' => round($timeSpan, 3),
        ]);

        // Display warning (only for non-API requests)
        if (!headers_sent() && (bool) env('SHOW_QUERY_WARNINGS', true) && !self::isApiRequest()) {
            echo "<script>console.warn(" . json_encode($message) . ");</script>";
        }

        // Suggest optimization
        $suggestion = self::generateOptimizationSuggestion($pattern, $patternData);
        if ($suggestion !== null) {
            $logger->info('Query optimization suggestion', ['pattern' => $pattern, 'suggestion' => $suggestion]);
            if (!headers_sent() && (bool) env('SHOW_QUERY_WARNINGS', true) && !self::isApiRequest()) {
                echo "<script>console.info(" . json_encode("💡 " . $suggestion) . ");</script>";
            }
        }
    }

    /**
     * Display request summary
     */
    public static function displayRequestSummary(): void
    {
        if (!self::$enabled || count(self::$queryLog) === 0) {
            return;
        }

        $stats = self::$requestStats;
        $avgTime = $stats['total_queries'] > 0 ? $stats['total_time'] / $stats['total_queries'] : 0;

        $summary = [
            'total_queries' => $stats['total_queries'],
            'total_time' => round($stats['total_time'], 3),
            'avg_time' => round($avgTime, 3),
            'slow_queries' => $stats['slow_queries'],
            'duplicate_queries' => $stats['duplicate_queries'],
            'memory_peak' => memory_get_peak_usage(true)
        ];

        // Log summary
        FrameworkLogger::for(self::$context)->info('Query summary', $summary);

        // Log duplicate query details if any found
        if ($stats['duplicate_queries'] > 0) {
            self::logDuplicateQueries();
        }

        // Display in browser console (only for non-API requests)
        if (!headers_sent() && (bool) env('SHOW_QUERY_SUMMARY', true) && !self::isApiRequest()) {
            echo "<script>console.group('🔍 Database Query Summary');";
            echo "console.table(" . json_encode($summary) . ");";

            if ($stats['slow_queries'] > 0) {
                echo "console.warn('⚠️ Found {$stats['slow_queries']} slow queries');";
            }

            if ($stats['duplicate_queries'] > 0) {
                echo "console.warn('⚠️ Found {$stats['duplicate_queries']} duplicate queries');";
            }

            echo "console.groupEnd();</script>";
        }
    }

    /**
     * Normalize query for pattern detection
     */
    private static function normalizeQuery(string $sql): string
    {
        // Remove specific values, keep structure
        $normalized = preg_replace('/\b\d+\b/', '?', $sql) ?? $sql;
        $normalized = preg_replace("/'[^']*'/", '?', $normalized) ?? $normalized;
        $normalized = preg_replace('/"[^"]*"/', '?', $normalized) ?? $normalized;
        $normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;


        return trim(strtoupper($normalized));
    }

    /**
     * Extract query pattern for N+1 detection
     */
    private static function extractQueryPattern(string $originalSql): string
    {
        // Extract table and operation pattern from original SQL (before normalization)
        // Handle queries with backticks, quotes around table names
        $pattern = '/^(SELECT|INSERT|UPDATE|DELETE).*?(FROM|INTO|UPDATE)\s+[`"\'"]?(\w+)[`"\'"]?/i';
        if (preg_match($pattern, $originalSql, $matches) === 1) {
            $operation = $matches[1];
            $table = $matches[3];

            // Add more specificity for SELECT queries to avoid false N+1 detection
            if ($operation === 'SELECT') {
                // Check for WHERE IN clauses (batch operations)
                if (preg_match('/WHERE.*?IN\s*\(/i', $originalSql) === 1) {
                    return $operation . ' ' . $table . ' BATCH_IN';
                }
                // Check for specific column selections vs SELECT *
                if (preg_match('/SELECT\s+\*/i', $originalSql) === 1) {
                    return $operation . ' ' . $table . ' ALL_COLUMNS';
                } else {
                    return $operation . ' ' . $table . ' SPECIFIC_COLUMNS';
                }
            }

            // For INSERT, check if it's batch insert
            if ($operation === 'INSERT' && preg_match('/VALUES\s*\([^)]+\)\s*,/i', $originalSql) === 1) {
                return $operation . ' ' . $table . ' BATCH';
            }

            return $operation . ' ' . $table;
        }

        // Try to extract at least the operation type
        if (preg_match('/^(SELECT|INSERT|UPDATE|DELETE)\s+/i', $originalSql, $matches) === 1) {
            return $matches[1] . ' UNKNOWN_TABLE';
        }

        return 'UNKNOWN';
    }

    /**
     * Generate optimization suggestion
     *
     * @param array{count: int, first_seen: float, queries: array<int,
     *               array{sql: string, normalized_sql: string, params: array<string, mixed>,
     *               execution_time: float, purpose: string, timestamp: float,
     *               memory_usage: int, backtrace: array<int, array{file: string,
     *               line: int, function: string}>, hash: string}>} $patternData
     */
    private static function generateOptimizationSuggestion(string $pattern, array $patternData): ?string
    {
        $count = $patternData['count'];

        if (strpos($pattern, 'SELECT') === 0) {
            return "Consider using eager loading or a single query with JOINs instead of {$count} " .
                   "separate SELECT queries.";
        }

        if (strpos($pattern, 'INSERT') === 0) {
            return "Consider using batch INSERT or bulk operations instead of {$count} separate INSERT queries.";
        }

        return null;
    }

    /**
     * Get relevant backtrace (excluding framework internals)
     *
     * @return array<int, array{file: string, line: int, function: string}>
     */
    private static function getRelevantBacktrace(): array
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 10);
        $relevant = [];

        foreach ($trace as $frame) {
            // Skip framework internal files
            if (isset($frame['file']) && !str_contains($frame['file'], '/api/Database/')) {
                $relevant[] = [
                    'file' => basename($frame['file']),
                    'line' => $frame['line'] ?? 0,
                    'function' => $frame['function']
                ];

                if (count($relevant) >= 3) {
                    break;
                }
            }
        }

        return $relevant;
    }

    /**
     * Log query to file
     *
     * @param array{sql: string, normalized_sql: string, params: array<string, mixed>,
     *               execution_time: float, purpose: string, timestamp: float,
     *               memory_usage: int, backtrace: array<int, array{file: string,
     *               line: int, function: string}>, hash: string} $logEntry
     */
    private static function logToFile(array $logEntry): void
    {
        // Without the app's context the only fallback is the framework's own folder (vendor/ in an
        // app): never write there. Framework::boot() sets the context.
        if (self::$context === null) {
            return;
        }

        $logDir = base_path(self::$context, 'storage/logs');
        if (!is_dir($logDir) && !@mkdir($logDir, 0775, true) && !is_dir($logDir)) {
            return; // A dev diagnostic must never break the command or request it observes.
        }
        $logPath = $logDir . '/queries-' . date('Y-m-d') . '.log';
        self::pruneQueryLogs($logDir, $logPath);

        $logLine = sprintf(
            "[%s] %.3fs - %s %s\n",
            date('H:i:s'),
            $logEntry['execution_time'],
            $logEntry['purpose'] !== '' ? "[{$logEntry['purpose']}]" : '',
            $logEntry['sql']
        );

        @file_put_contents($logPath, $logLine, FILE_APPEND | LOCK_EX);
    }

    /**
     * Once per process, when today's file is new, delete queries-*.log files older than
     * logging.rotation.days (0 keeps them all), matching the other log files.
     */
    private static function pruneQueryLogs(string $logDir, string $todaysPath): void
    {
        if (self::$queryLogsPruned || is_file($todaysPath)) {
            return;
        }
        self::$queryLogsPruned = true;

        $days = \Glueful\Logging\LogRotation::of(
            null,
            self::$context !== null ? config(self::$context, 'logging.rotation.days') : null
        )->days;
        if ($days === 0) {
            return;
        }

        $cutoff = (new \DateTimeImmutable("-{$days} days"))->format('Y-m-d');
        foreach (glob($logDir . '/queries-*.log') ?: [] as $file) {
            if (preg_match('/queries-(\d{4}-\d{2}-\d{2})\.log$/', $file, $m) === 1 && $m[1] < $cutoff) {
                @unlink($file);
            }
        }
    }

    /**
     * Get current query statistics
     *
     * @return array{enabled: bool, request_stats: array{total_queries: int,
     *               total_time: float, slow_queries: int, duplicate_queries: int},
     *               query_count: int, patterns_detected: int, slow_query_threshold: float}
     */
    public static function getStats(): array
    {
        return [
            'enabled' => self::$enabled,
            'request_stats' => self::$requestStats,
            'query_count' => count(self::$queryLog),
            'patterns_detected' => count(self::$queryPatterns),
            'slow_query_threshold' => self::$slowQueryThreshold
        ];
    }

    /**
     * Reset monitoring state (useful for testing)
     */
    public static function reset(): void
    {
        self::$queryLog = [];
        self::$queryPatterns = [];
        self::$requestStats = [
            'total_queries' => 0,
            'total_time' => 0.0,
            'slow_queries' => 0,
            'duplicate_queries' => 0
        ];
    }

    /**
     * Log details about duplicate queries
     */
    private static function logDuplicateQueries(): void
    {
        $logger = FrameworkLogger::for(self::$context);
        $hashes = [];
        foreach (self::$queryLog as $query) {
            $hash = $query['hash'];
            if (!isset($hashes[$hash])) {
                $hashes[$hash] = [];
            }
            $hashes[$hash][] = $query;
        }
        foreach ($hashes as $hash => $queries) {
            if (count($queries) > 1) {
                // Bound parameter values are deliberately not logged
                $instances = [];
                // Collect backtraces to identify source
                foreach ($queries as $i => $query) {
                    $backtrace = $query['backtrace'];
                    if (count($backtrace) > 0) {
                        $traceItems = array_map(
                            function (array $frame): string {
                                $location = basename($frame['file']) . ':' . $frame['line'];
                                $function = $frame['function'];
                                return $function . ' (' . $location . ')';
                            },
                            array_slice($backtrace, 0, 3)
                        );
                        $instances['instance_' . ($i + 1)] = implode(' -> ', $traceItems);
                    }
                }
                $logger->warning('Duplicate query', [
                    'sql' => $queries[0]['sql'],
                    'param_count' => count($queries[0]['params']),
                    'count' => count($queries),
                    'instances' => $instances,
                ]);
            }
        }
    }

    /**
     * Check if the current request is an API request
     */
    private static function isApiRequest(): bool
    {
        // Check if Content-Type header indicates JSON API
        $contentType = $_SERVER['HTTP_ACCEPT'] ?? $_SERVER['CONTENT_TYPE'] ?? '';
        if (str_contains($contentType, 'application/json')) {
            return true;
        }

        // Check if request URI indicates API endpoint
        $requestUri = $_SERVER['REQUEST_URI'] ?? '';
        if (str_starts_with($requestUri, '/v') && preg_match('/^\/v\d+\//', $requestUri) === 1) {
            return true;
        }

        // Check if we're in API context (CLI or API entry point)
        if (PHP_SAPI === 'cli' || defined('API_REQUEST')) {
            return true;
        }

        return false;
    }
}
