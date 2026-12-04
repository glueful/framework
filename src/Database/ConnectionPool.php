<?php

declare(strict_types=1);

namespace Glueful\Database;

use PDO;
use Glueful\Database\Exceptions\ConnectionPoolException;
use Glueful\Database\PooledConnection;
use Glueful\Database\Driver\DatabaseDriver;
use Glueful\Http\Exceptions\Domain\DatabaseException;
use Glueful\Http\Exceptions\Domain\BusinessLogicException;
use Glueful\Logging\FrameworkLogger;
use Psr\Log\LoggerInterface;

/**
 * ConnectionPool
 *
 * Manages a pool of database connections with automatic lifecycle management,
 * health checking, and performance optimization.
 *
 * Features:
 * - Dynamic pool sizing with min/max bounds
 * - Connection health monitoring
 * - Automatic recycling of stale connections
 * - Acquisition timeout handling
 * - Comprehensive statistics tracking
 * - Thread-safe operations
 *
 * @package Glueful\Database
 */
class ConnectionPool
{
    /**
     * @var array<int|string, PooledConnection> Available connections ready for use
     */
    private array $availableConnections = [];

    /**
     * @var array<int|string, PooledConnection> Currently active connections
     */
    private array $activeConnections = [];

    /**
     * @var bool Set once if the server rejects the session-reset statement as unsupported
     *           (e.g. a PostgreSQL-compatible server without DISCARD ALL), so later releases
     *           skip it instead of churning the pool. A transient failure never sets it.
     */
    private bool $sessionResetUnsupported = false;

    /**
     * @var array<string, mixed> Pool configuration
     */
    private array $config;

    /**
     * @var string Database connection string
     */
    private string $dsn;

    /**
     * @var string|null Database username
     */
    private ?string $username;

    /**
     * @var string|null Database password
     */
    private ?string $password;

    /**
     * @var array<int, mixed> PDO connection options
     */
    private array $options;

    /**
     * @var int Counter for generating unique connection IDs
     */
    private int $connectionIdCounter = 0;

    /**
     * @var float Last maintenance run timestamp
     */
    private float $lastMaintenanceRun = 0;

    /**
     * @var DatabaseDriver Database driver
     */
    private DatabaseDriver $driver;

    /**
     * @var array<string, mixed> Database configuration
     */
    private array $dbConfig;

    /**
     * @var LoggerInterface Logger for pool diagnostics
     */
    private LoggerInterface $logger;

    /**
     * @var mixed Maintenance timer handle (ReactPHP/Swoole)
     */
    private $maintenanceTimer = null;

    /**
     * @var bool Whether maintenance worker is running
     */
    private bool $maintenanceWorkerRunning = false;

    /**
     * @var array<string, mixed> Pool statistics
     */
    private array $stats = [
        'total_created' => 0,
        'total_destroyed' => 0,
        'total_acquisitions' => 0,
        'total_releases' => 0,
        'total_discards' => 0,
        'total_timeouts' => 0,
        'peak_active' => 0,
        'total_health_checks' => 0,
        'failed_health_checks' => 0,
        'maintenance_runs' => 0,
        'maintenance_failures' => 0
    ];

    /**
     * Initialize connection pool
     *
     * @param array<string, mixed> $config   Pool configuration
     * @param string         $dsn      Database connection string
     * @param string|null    $username Database username
     * @param string|null    $password Database password
     * @param array<int, mixed> $options  PDO options
     * @param DatabaseDriver $driver   Database driver
     * @param array<string, mixed> $dbConfig Database configuration
     * @param LoggerInterface|null $logger Logger for pool diagnostics (falls back to error_log)
     */
    public function __construct(
        array $config,
        string $dsn,
        ?string $username,
        ?string $password,
        array $options,
        DatabaseDriver $driver,
        array $dbConfig = [],
        ?LoggerInterface $logger = null
    ) {
        $this->logger = $logger ?? FrameworkLogger::for(null);
        $this->config = [
            'min_connections' => $config['min_connections'] ?? 2,
            'max_connections' => $config['max_connections'] ?? 10,
            'idle_timeout' => $config['idle_timeout'] ?? 300, // 5 minutes
            'max_lifetime' => $config['max_lifetime'] ?? 3600, // 1 hour
            'acquisition_timeout' => $config['acquisition_timeout'] ?? 30,
            'health_check_interval' => $config['health_check_interval'] ?? 60,
            'health_check_timeout' => $config['health_check_timeout'] ?? 5,
            'max_use_count' => $config['max_use_count'] ?? 1000,
            'retry_attempts' => $config['retry_attempts'] ?? 3,
            'retry_delay' => $config['retry_delay'] ?? 100 // milliseconds
        ];

        $this->dsn = $dsn;
        $this->username = $username;
        $this->password = $password;
        $this->options = $options;
        $this->driver = $driver;
        $this->dbConfig = $dbConfig;

        // Initialize minimum connections
        $this->initializePool();

        // Start background maintenance
        $this->startMaintenanceWorker();
    }

    /**
     * Acquire a connection from the pool
     *
     * @return PooledConnection
     * @throws ConnectionPoolException If acquisition timeout is reached
     */
    public function acquire(): PooledConnection
    {
        $startTime = microtime(true);
        $attempts = 0;

        while (true) {
            // Try to get available connection
            if (count($this->availableConnections) > 0) {
                $connection = array_shift($this->availableConnections);

                // Validate connection health
                if ($this->isConnectionHealthy($connection)) {
                    $this->activeConnections[$connection->getId()] = $connection;
                    $this->stats['total_acquisitions']++;
                    $this->updatePeakActive();
                    return $connection;
                } else {
                    $this->destroyConnection($connection);
                }
            }

            // Create new connection if under limit
            if ($this->getTotalConnections() < $this->config['max_connections']) {
                try {
                    $connection = $this->createConnection();
                    $this->activeConnections[$connection->getId()] = $connection;
                    $this->stats['total_acquisitions']++;
                    $this->updatePeakActive();
                    return $connection;
                } catch (\Exception $e) {
                    $attempts++;
                    if ($attempts >= $this->config['retry_attempts']) {
                        throw new ConnectionPoolException(
                            'Failed to create connection after ' . $attempts . ' attempts: ' . $e->getMessage()
                        );
                    }
                    usleep($this->config['retry_delay'] * 1000);
                    continue;
                }
            }

            // Check timeout
            if ((microtime(true) - $startTime) > $this->config['acquisition_timeout']) {
                $this->stats['total_timeouts']++;
                throw new ConnectionPoolException(
                    sprintf(
                        'Connection acquisition timeout after %.2f seconds. Pool state: %d active, %d available',
                        microtime(true) - $startTime,
                        count($this->activeConnections),
                        count($this->availableConnections)
                    )
                );
            }

            // Perform maintenance if needed
            $this->performMaintenanceIfNeeded();

            // Wait briefly before retrying
            usleep(10000); // 10ms
        }
    }

    /**
     * Release a connection back to the pool
     *
     * @param  PooledConnection $connection Connection to release
     * @return void
     */
    public function release(PooledConnection $connection): void
    {
        $connectionId = $connection->getId();

        // Remove from active connections
        unset($this->activeConnections[$connectionId]);

        // Never return a connection mid-transaction. A borrower that left a transaction
        // open (an exception bypassing TransactionManager, or direct raw-PDO use) would
        // otherwise leak uncommitted state into the next borrower -- whose commit() would
        // commit the prior write, or whose reads would see uncommitted cross-tenant rows.
        // The wrapper's own inTransaction flag is bypassed by direct use, so check the RAW
        // PDO. If cleanup fails, the connection is in an unknown state and must be retired.
        if (!$this->rollbackOpenTransaction($connection)) {
            $this->destroyConnection($connection);
            return;
        }

        // Clear residual session state (SET vars, user variables, temp tables, prepared
        // statements) so the next borrower cannot observe the previous borrower's session.
        // Runs AFTER the rollback -- PostgreSQL's DISCARD ALL cannot run in a transaction.
        // A connection whose reset failed still carries the previous borrower's session.
        if (!$this->resetSession($connection)) {
            $this->destroyConnection($connection);
            return;
        }

        // Check if connection should be recycled
        if ($this->shouldRecycleConnection($connection)) {
            $this->destroyConnection($connection);
            return;
        }

        // Return to available pool
        $connection->markIdle();
        $this->availableConnections[] = $connection;
        $this->stats['total_releases']++;
    }

    /**
     * Discard a connection whose handle is presumed DEAD.
     *
     * Unlike release(), nothing is asked of the handle on the way out: no rollback, no
     * session reset, no health ping. Those would issue statements on a connection the
     * caller has already established is gone -- at best a wasted round trip, at worst a
     * blocking wait or a second exception masking the original failure. The connection
     * is removed from the active set, marked unhealthy and destroyed, so it can never
     * return to the available pool.
     *
     * @param  PooledConnection $connection Connection to discard
     * @return void
     */
    public function discard(PooledConnection $connection): void
    {
        unset($this->activeConnections[$connection->getId()]);

        $connection->markUnhealthy();
        $this->destroyConnection($connection);

        $this->stats['total_discards']++;
    }

    /**
     * Roll back any in-flight transaction on the underlying PDO before the connection is
     * reused or pooled. Consults the raw PDO (not the wrapper's tracked flag, which is
     * bypassed when callers use the PDO directly).
     *
     * @return bool True if the connection is clean (no transaction, or successfully rolled
     *              back); false if cleanup failed and the connection must not be reused.
     */
    private function rollbackOpenTransaction(PooledConnection $connection): bool
    {
        try {
            $pdo = $connection->getPDO();
            if ($pdo === null) {
                return false;
            }
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return true;
        } catch (\Throwable $e) {
            $this->logger->warning(
                'ConnectionPool: failed to roll back open transaction on release',
                ['connection' => $connection->getId(), 'error' => $e->getMessage()]
            );
            return false;
        }
    }

    /**
     * Reset per-session state on a connection before it is reused by another borrower.
     *
     * PostgreSQL runs `DISCARD ALL`, then reapplies this pool's per-connection init
     * (search_path), which the discard wipes.
     *
     * MySQL gets no reset statement. Its session reset is the protocol command
     * COM_RESET_CONNECTION, which PDO does not expose; there is no SQL equivalent. On MySQL a
     * pooled connection keeps user variables, temporary tables and session SETs across
     * borrowers -- only the transaction rollback in release() is guaranteed. SQLite and
     * unknown drivers have no session state to clear.
     *
     * Failure handling:
     *  - the server rejects the statement as unsupported (SQLSTATE 0A000 or a syntax error):
     *    reset is turned off for the pool's lifetime, the connection is kept;
     *  - any other failure (a dropped connection, a timeout) or a failed init reapply: the
     *    connection is reported dirty so release() destroys it. One bad connection must not
     *    turn session isolation off for every later borrower.
     *
     * @return bool False if the connection must not go back into the pool.
     */
    private function resetSession(PooledConnection $connection): bool
    {
        if ($this->sessionResetUnsupported) {
            return true;
        }

        $pdo = $connection->getPDO();
        if ($pdo === null) {
            return false;
        }

        try {
            $driverName = (string) $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
            if ($driverName !== 'pgsql') {
                return true;
            }

            $pdo->exec('DISCARD ALL');
        } catch (\Throwable $e) {
            if (self::isUnsupportedStatement($e)) {
                $this->sessionResetUnsupported = true;
                $this->logger->warning(
                    'ConnectionPool: server does not support session reset, disabling it',
                    ['error' => $e->getMessage()]
                );
                return true;
            }

            $connection->markUnhealthy();
            $this->logger->warning(
                'ConnectionPool: session reset failed, discarding connection',
                ['connection' => $connection->getId(), 'error' => $e->getMessage()]
            );
            return false;
        }

        try {
            $this->applySessionInit($pdo, $driverName);
        } catch (\Throwable $e) {
            $connection->markUnhealthy();
            $this->logger->warning(
                'ConnectionPool: failed to reapply session init after reset',
                ['connection' => $connection->getId(), 'error' => $e->getMessage()]
            );
            return false;
        }

        return true;
    }

    /**
     * Whether the server rejected a statement because it does not know or support it:
     * SQLSTATE 0A000 (feature not supported) or class 42 syntax errors (42000, 42601).
     */
    private static function isUnsupportedStatement(\Throwable $e): bool
    {
        $sqlState = $e instanceof \PDOException && is_array($e->errorInfo) && is_string($e->errorInfo[0] ?? null)
            ? $e->errorInfo[0]
            : (string) $e->getCode();

        return in_array($sqlState, ['0A000', '42000', '42601'], true);
    }

    /**
     * Apply this pool's PostgreSQL session init (search_path). Runs at connection creation
     * and again after every session reset, since DISCARD ALL restores server defaults.
     * (MySQL's init command is run by PDO at connect time and is never reset.)
     */
    private function applySessionInit(PDO $pdo, string $driverName): void
    {
        if ($driverName === 'pgsql' && isset($this->dbConfig['schema'])) {
            $schema = (string) $this->dbConfig['schema'];
            $pdo->exec('SET search_path TO ' . $pdo->quote($schema));
        }
    }

    /**
     * Initialize the pool with minimum connections
     *
     * @return void
     */
    private function initializePool(): void
    {
        for ($i = 0; $i < $this->config['min_connections']; $i++) {
            try {
                $this->availableConnections[] = $this->createConnection();
            } catch (\Exception $e) {
                // Log initialization failure but continue
                $this->logger->warning('Failed to initialize connection', ['error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Create a new pooled connection
     *
     * @return PooledConnection
     * @throws \Exception If connection creation fails
     */
    private function createConnection(): PooledConnection
    {
        try {
            $pdo = new PDO($this->dsn, $this->username, $this->password, $this->options);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            // Set PostgreSQL search_path after connection. MySQL's init command is not
            // replayed here -- PDO already ran MYSQL_ATTR_INIT_COMMAND during connect.
            if (str_starts_with($this->dsn, 'pgsql:')) {
                $this->applySessionInit($pdo, 'pgsql');
            }
        } catch (\PDOException $e) {
            // Add debugging information for connection failures (never the DSN itself or credentials)
            $this->logger->error('ConnectionPool: connection failed', [
                'driver' => strstr($this->dsn, ':', true) ?: 'unknown',
                'username_set' => $this->username !== null,
                'password_set' => $this->password !== null,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }

        $connection = new PooledConnection($pdo, $this, 'conn_' . ++$this->connectionIdCounter);
        $this->stats['total_created']++;

        return $connection;
    }

    /**
     * Check if a connection is healthy
     *
     * Performs comprehensive health checks including:
     * - Database connectivity test
     * - Connection age verification
     * - Transaction state validation
     * - Database-specific ping queries
     *
     * @param  PooledConnection $connection
     * @return bool
     */
    private function isConnectionHealthy(PooledConnection $connection): bool
    {
        $this->stats['total_health_checks']++;

        try {
            // Check if connection is marked as unhealthy
            if (!$connection->isHealthy()) {
                $this->stats['failed_health_checks']++;
                return false;
            }

            // Check if connection age exceeds maximum lifetime
            if ($connection->getAge() > $this->config['max_lifetime']) {
                $this->stats['failed_health_checks']++;
                return false;
            }

            // Check if connection is in a broken transaction state
            if ($connection->isInTransaction()) {
                // Allow transactions but verify they're still valid
                $inTransaction = $this->verifyTransactionState($connection);
                if (!$inTransaction) {
                    $this->stats['failed_health_checks']++;
                    return false;
                }
            }

            // Perform database connectivity test
            if (!$this->performConnectivityTest($connection)) {
                $this->stats['failed_health_checks']++;
                return false;
            }

            // Additional health checks based on connection usage
            return $this->performAdvancedHealthChecks($connection);
        } catch (\Exception $e) {
            $this->stats['failed_health_checks']++;
            $this->logger->warning(
                'Health check failed for connection',
                ['connection' => $connection->getId(), 'error' => $e->getMessage()]
            );
            return false;
        }
    }

    /**
     * Perform database connectivity test with engine-specific queries
     *
     * @param  PooledConnection $connection
     * @return bool
     */
    private function performConnectivityTest(PooledConnection $connection): bool
    {
        try {
            // Use database-specific ping query for better reliability
            $pingQuery = $this->driver->getPingQuery();
            $result = $connection->query($pingQuery);

            if ($result === false) {
                return false;
            }

            // For SELECT queries, ensure we can fetch the result
            if (stripos($pingQuery, 'SELECT') === 0) {
                $row = $result->fetch();
                return $row !== false;
            }

            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Verify transaction state is valid
     *
     * @param  PooledConnection $connection
     * @return bool
     */
    private function verifyTransactionState(PooledConnection $connection): bool
    {
        try {
            // Check if PDO is null (connection destroyed)
            $pdo = $connection->getPDO();
            if ($pdo === null) {
                return false;
            }

            // Check if the transaction is still active on the database side
            $inTransaction = $pdo->inTransaction();

            // If the connection thinks it's in transaction but PDO says no, there's a mismatch
            if ($connection->isInTransaction() && !$inTransaction) {
                return false;
            }

            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Perform advanced health checks based on connection usage patterns
     *
     * @param  PooledConnection $connection
     * @return bool
     */
    private function performAdvancedHealthChecks(PooledConnection $connection): bool
    {
        $stats = $connection->getStats();

        // Check if connection has been used excessively
        $maxUseCount = $this->config['max_use_count'] ?? 1000;
        if ($stats['use_count'] > $maxUseCount) {
            return false;
        }

        // Check for idle time in active connections (potential leaked connections)
        if ($connection->getIdleTime() > ($this->config['idle_timeout'] * 2)) {
            return false;
        }

        // Verify connection is still responsive with a timeout
        return $this->performTimeoutTest($connection);
    }

    /**
     * Perform connectivity test with timeout
     *
     * @param  PooledConnection $connection
     * @return bool
     */
    private function performTimeoutTest(PooledConnection $connection): bool
    {
        try {
            $pdo = $connection->getPDO();

            // Check if PDO is null (connection destroyed)
            if ($pdo === null) {
                return false;
            }

            // Set a short timeout for health check
            $originalTimeout = $pdo->getAttribute(\PDO::ATTR_TIMEOUT);
            $pdo->setAttribute(\PDO::ATTR_TIMEOUT, 5); // 5 second timeout

            // Perform a lightweight query
            $result = $pdo->query('SELECT 1');

            // Restore original timeout
            $pdo->setAttribute(\PDO::ATTR_TIMEOUT, $originalTimeout);

            return $result !== false;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Determine if a connection should be recycled
     *
     * @param  PooledConnection $connection
     * @return bool
     */
    private function shouldRecycleConnection(PooledConnection $connection): bool
    {
        // Check age
        if ($connection->getAge() > $this->config['max_lifetime']) {
            return true;
        }

        // Check idle time
        if ($connection->getIdleTime() > $this->config['idle_timeout']) {
            return true;
        }

        // Check if connection is still healthy
        if (!$this->isConnectionHealthy($connection)) {
            return true;
        }

        return false;
    }

    /**
     * Destroy a connection and remove it from the pool
     *
     * @param  PooledConnection $connection
     * @return void
     */
    private function destroyConnection(PooledConnection $connection): void
    {
        try {
            $connection->destroy();
        } catch (\Exception $e) {
            // Log destruction failure
            $this->logger->warning('Failed to destroy connection', ['error' => $e->getMessage()]);
        }

        $this->stats['total_destroyed']++;
    }

    /**
     * Get total number of connections in the pool
     *
     * @return int
     */
    private function getTotalConnections(): int
    {
        return count($this->availableConnections) + count($this->activeConnections);
    }

    /**
     * Update peak active connections statistic
     *
     * @return void
     */
    private function updatePeakActive(): void
    {
        $active = count($this->activeConnections);
        if ($active > $this->stats['peak_active']) {
            $this->stats['peak_active'] = $active;
        }
    }

    /**
     * Start background maintenance worker
     *
     * @return void
     */
    private function startMaintenanceWorker(): void
    {
        // Register shutdown handler for cleanup
        register_shutdown_function([$this, 'shutdown']);

        // In CLI/long-running process context
        if (php_sapi_name() === 'cli') {
            $this->startAsyncMaintenanceWorker();
        }

        // For web requests, maintenance runs on-demand
        $this->lastMaintenanceRun = microtime(true);
    }

    /**
     * Start asynchronous maintenance worker for CLI/long-running processes
     *
     * @return void
     */
    private function startAsyncMaintenanceWorker(): void
    {
        if ($this->maintenanceWorkerRunning) {
            return;
        }

        // Check for ReactPHP event loop
        if (class_exists('React\\EventLoop\\Factory') || class_exists('React\\EventLoop\\Loop')) {
            $this->startReactPHPMaintenanceWorker();
            return;
        }

        // Check for Swoole
        $swooleTimerClass = 'Swoole' . '\\' . 'Timer';
        if (extension_loaded('swoole') && class_exists($swooleTimerClass)) {
            $this->startTimerMaintenanceWorker();
            return;
        }

        // Check for pcntl_fork support
        if (function_exists('pcntl_fork') && function_exists('pcntl_wait')) {
            $this->startForkMaintenanceWorker();
            return;
        }

        // Fallback to signal-based maintenance for CLI
        $this->startSignalMaintenanceWorker();
    }

    /**
     * Start ReactPHP-based maintenance worker
     *
     * @return void
     */
    private function startReactPHPMaintenanceWorker(): void
    {
        try {
            $loop = null;

            // Try modern ReactPHP Loop::get() method (v1.2+)
            $loopCallable = ['React\\EventLoop\\Loop', 'get'];
            if (is_callable($loopCallable)) {
                try {
                    $loop = $loopCallable();
                } catch (\Error $e) {
                    // Method doesn't exist, try factory
                    $loop = null;
                }
            }

            // Fallback to Factory for older versions (v1.0-v1.1)
            $factoryCallable = ['React\\EventLoop\\Factory', 'create'];
            if ($loop === null && is_callable($factoryCallable)) {
                $loop = $factoryCallable();
            }

            if ($loop !== null) {
                $this->maintenanceTimer = $loop->addPeriodicTimer(
                    $this->config['health_check_interval'],
                    function () {
                        $this->performMaintenanceWithErrorHandling();
                    }
                );
                $this->maintenanceWorkerRunning = true;
            } else {
                throw BusinessLogicException::operationNotAllowed(
                    'maintenance_worker',
                    'ReactPHP event loop not available'
                );
            }
        } catch (\Exception $e) {
            $this->logger->warning('Failed to start ReactPHP maintenance worker', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Start timer-based maintenance worker
     *
     * Uses dynamic class loading to avoid compile-time dependencies.
     * Safely calls timer functions without requiring specific extensions.
     *
     * @return void
     */
    private function startTimerMaintenanceWorker(): void
    {
        if (!extension_loaded('swoole')) {
            $this->logger->warning('Timer extension not loaded');
            return;
        }

        $timerClassName = 'Swoole' . '\\' . 'Timer';

        if (!class_exists($timerClassName)) {
            $this->logger->warning('Timer class not available');
            return;
        }

        try {
            $this->maintenanceTimer = call_user_func(
                [$timerClassName, 'tick'],
                $this->config['health_check_interval'] * 1000, // Convert to milliseconds
                function () {
                    $this->performMaintenanceWithErrorHandling();
                }
            );
            $this->maintenanceWorkerRunning = true;
        } catch (\Exception $e) {
            $this->logger->warning('Failed to start timer maintenance worker', ['error' => $e->getMessage()]);
        } catch (\Error $e) {
            $this->logger->warning('Timer method not available', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Start fork-based maintenance worker
     *
     * @return void
     */
    private function startForkMaintenanceWorker(): void
    {
        try {
            $pid = pcntl_fork();

            if ($pid === -1) {
                throw DatabaseException::connectionFailed(
                    'Failed to fork maintenance process'
                );
            } elseif ($pid === 0) {
                // Child process - run maintenance loop
                $this->runMaintenanceLoop();
                exit(0);
            } else {
                // Parent process - store child PID for cleanup
                $this->maintenanceWorkerRunning = true;

                // Register signal handler to clean up child process
                pcntl_signal(
                    SIGTERM,
                    function () use ($pid) {
                        posix_kill($pid, SIGTERM);
                        pcntl_wait($status);
                    }
                );
            }
        } catch (\Exception $e) {
            $this->logger->warning('Failed to start fork maintenance worker', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Start signal-based maintenance worker (fallback)
     *
     * @return void
     */
    private function startSignalMaintenanceWorker(): void
    {
        try {
            // Use SIGALRM for periodic maintenance
            if (function_exists('pcntl_signal') && function_exists('pcntl_alarm')) {
                pcntl_signal(
                    SIGALRM,
                    function () {
                        $this->performMaintenanceWithErrorHandling();
                        // Re-schedule next maintenance
                        pcntl_alarm($this->config['health_check_interval']);
                    }
                );

                // Start the alarm
                pcntl_alarm($this->config['health_check_interval']);
                $this->maintenanceWorkerRunning = true;
            }
        } catch (\Exception $e) {
            $this->logger->warning('Failed to start signal maintenance worker', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Run maintenance loop for forked process
     *
     * @return void
     */
    private function runMaintenanceLoop(): void
    {
        while (true) {
            $this->performMaintenanceWithErrorHandling();
            sleep($this->config['health_check_interval']);

            // Check for parent process termination
            if (posix_getppid() === 1) {
                // Parent process has terminated
                break;
            }
        }
    }

    /**
     * Perform maintenance with comprehensive error handling
     *
     * @return void
     */
    private function performMaintenanceWithErrorHandling(): void
    {
        try {
            $this->performMaintenance();
            $this->stats['maintenance_runs']++;
        } catch (\Exception $e) {
            $this->stats['maintenance_failures']++;
            $this->logger->warning('Pool maintenance failed', ['error' => $e->getMessage()]);

            // If too many failures, disable maintenance worker
            if ($this->stats['maintenance_failures'] > 10) {
                $this->stopMaintenanceWorker();
                $this->logger->error('Pool maintenance worker disabled due to excessive failures');
            }
        }
    }

    /**
     * Stop the maintenance worker
     *
     * @return void
     */
    private function stopMaintenanceWorker(): void
    {
        if (!$this->maintenanceWorkerRunning) {
            return;
        }

        try {
            if ($this->maintenanceTimer !== null) {
                // ReactPHP timer
                if (method_exists($this->maintenanceTimer, 'cancel')) {
                    $this->maintenanceTimer->cancel();
                } elseif (extension_loaded('swoole') && is_int($this->maintenanceTimer)) {
                    // Swoole timer
                    $timerClass = 'Swoole\\Timer';
                    call_user_func([$timerClass, 'clear'], $this->maintenanceTimer);
                }

                $this->maintenanceTimer = null;
            }

            // Cancel signal-based maintenance
            if (function_exists('pcntl_alarm')) {
                pcntl_alarm(0);
            }

            $this->maintenanceWorkerRunning = false;
        } catch (\Exception $e) {
            $this->logger->warning('Failed to stop maintenance worker', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Perform maintenance if needed
     *
     * @return void
     */
    private function performMaintenanceIfNeeded(): void
    {
        $now = microtime(true);
        if (($now - $this->lastMaintenanceRun) < $this->config['health_check_interval']) {
            return;
        }

        $this->performMaintenance();
        $this->lastMaintenanceRun = $now;
    }

    /**
     * Perform pool maintenance
     *
     * @return void
     */
    private function performMaintenance(): void
    {
        // Remove idle connections exceeding timeout
        $this->pruneIdleConnections();

        // Replace connections exceeding max lifetime
        $this->recycleOldConnections();

        // Ensure minimum connections
        $this->ensureMinimumConnections();

        // Health check active connections
        $this->healthCheckConnections();

        // Update statistics
        $this->updatePoolStatistics();
    }

    /**
     * Remove idle connections that have exceeded timeout
     *
     * @return void
     */
    private function pruneIdleConnections(): void
    {
        $pruned = [];

        foreach ($this->availableConnections as $key => $connection) {
            if ($connection->getIdleTime() > $this->config['idle_timeout']) {
                $pruned[] = $key;
                $this->destroyConnection($connection);
            }
        }

        // Remove pruned connections
        foreach (array_reverse($pruned) as $key) {
            unset($this->availableConnections[$key]);
        }

        // Re-index array
        $this->availableConnections = array_values($this->availableConnections);
    }

    /**
     * Recycle connections that have exceeded max lifetime
     *
     * @return void
     */
    private function recycleOldConnections(): void
    {
        $recycled = [];

        foreach ($this->availableConnections as $key => $connection) {
            if ($connection->getAge() > $this->config['max_lifetime']) {
                $recycled[] = $key;
                $this->destroyConnection($connection);
            }
        }

        // Remove recycled connections
        foreach (array_reverse($recycled) as $key) {
            unset($this->availableConnections[$key]);
        }

        // Re-index array
        $this->availableConnections = array_values($this->availableConnections);
    }

    /**
     * Ensure minimum number of connections are available
     *
     * @return void
     */
    private function ensureMinimumConnections(): void
    {
        while ($this->getTotalConnections() < $this->config['min_connections']) {
            try {
                $this->availableConnections[] = $this->createConnection();
            } catch (\Exception $e) {
                // Log failure but don't throw
                $this->logger->warning('Failed to maintain minimum connections', ['error' => $e->getMessage()]);
                break;
            }
        }
    }

    /**
     * Health check all active connections
     *
     * @return void
     */
    private function healthCheckConnections(): void
    {
        $unhealthy = [];

        foreach ($this->activeConnections as $id => $connection) {
            if (!$this->isConnectionHealthy($connection)) {
                $unhealthy[] = $id;
            }
        }

        // Mark unhealthy connections for recycling when released
        foreach ($unhealthy as $id) {
            if (isset($this->activeConnections[$id])) {
                $this->activeConnections[$id]->markUnhealthy();
            }
        }
    }

    /**
     * Get pool statistics
     *
     * @return array<string, mixed>
     */
    public function getStats(): array
    {
        return array_merge(
            $this->stats,
            [
            'active_connections' => count($this->activeConnections),
            'idle_connections' => count($this->availableConnections),
            'total_connections' => $this->getTotalConnections(),
            'config' => $this->config
            ]
        );
    }

    /**
     * Update pool statistics during maintenance
     *
     * @return void
     */
    private function updatePoolStatistics(): void
    {
        // Update peak active connections if current exceeds previous peak
        $currentActive = count($this->activeConnections);
        if ($currentActive > $this->stats['peak_active']) {
            $this->stats['peak_active'] = $currentActive;
        }

        // Add additional runtime statistics
        $this->stats['current_available'] = count($this->availableConnections);
        $this->stats['current_active'] = $currentActive;
        $this->stats['current_total'] = $currentActive + count($this->availableConnections);

        // Calculate efficiency metrics
        if ($this->stats['total_acquisitions'] > 0) {
            $successful = $this->stats['total_acquisitions'] - $this->stats['total_timeouts'];
            $this->stats['success_rate'] = round(
                ($successful / $this->stats['total_acquisitions']) * 100,
                2
            );
        }

        if ($this->stats['total_health_checks'] > 0) {
            $successful_checks = $this->stats['total_health_checks'] - $this->stats['failed_health_checks'];
            $this->stats['health_success_rate'] = round(
                ($successful_checks / $this->stats['total_health_checks']) * 100,
                2
            );
        }

        // Connection lifecycle metrics
        if ($this->stats['total_created'] > 0) {
            $this->stats['average_lifetime'] = ($this->stats['total_destroyed'] > 0)
                ? round($this->stats['total_destroyed'] / $this->stats['total_created'], 2)
                : 0;
        }

        // Pool utilization metrics
        $maxConnections = $this->config['max_connections'];
        $this->stats['utilization_percent'] = round(($currentActive / $maxConnections) * 100, 2);

        // Maintenance tracking
        $this->stats['last_maintenance'] = microtime(true);
    }

    /**
     * Shutdown the pool and close all connections
     *
     * @return void
     */
    public function shutdown(): void
    {
        // Stop maintenance worker first
        $this->stopMaintenanceWorker();

        // Destroy all available connections
        foreach ($this->availableConnections as $connection) {
            $this->destroyConnection($connection);
        }

        // Clear arrays
        $this->availableConnections = [];
        $this->activeConnections = [];
    }

    /**
     * Get maintenance worker status
     *
     * @return array<string, mixed>
     */
    public function getMaintenanceWorkerStatus(): array
    {
        return [
            'running' => $this->maintenanceWorkerRunning,
            'last_run' => $this->lastMaintenanceRun,
            'maintenance_runs' => $this->stats['maintenance_runs'],
            'maintenance_failures' => $this->stats['maintenance_failures'],
            'next_run_in' => $this->maintenanceWorkerRunning
                ? max(0, $this->config['health_check_interval'] - (microtime(true) - $this->lastMaintenanceRun))
                : null
        ];
    }
}
