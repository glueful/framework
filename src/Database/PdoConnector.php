<?php

declare(strict_types=1);

namespace Glueful\Database;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Driver\MySQLDriver;
use Glueful\Http\Exceptions\Domain\BusinessLogicException;
use PDO;

/**
 * Opens PDO handles for an engine's configuration: the DSN (pgsql sslmode and
 * connect_timeout, the SQLite path), the PDO options (MySQL strict mode and SSL, the connect
 * timeout) and the pgsql search_path. Shared by {@see Connection} and
 * {@see ConnectionPoolManager} so pooled and direct connections are opened the same way.
 *
 * @internal
 */
final class PdoConnector
{
    public function __construct(private readonly ?ApplicationContext $context = null)
    {
    }

    /**
     * Open a handle. `$dbConfig` is the engine's block of the database config.
     *
     * @param array<string, mixed> $dbConfig
     */
    public function connect(string $engine, array $dbConfig): PDO
    {
        $pdo = new PDO(
            $this->dsn($engine, $dbConfig),
            $dbConfig['user'] ?? null,
            $dbConfig['pass'] ?? null,
            $this->options($engine, $dbConfig)
        );

        // Set PostgreSQL search_path after connection
        if ($engine === 'pgsql' && isset($dbConfig['schema'])) {
            $schema = $dbConfig['schema'] ?? 'public';
            $pdo->exec("SET search_path TO " . $pdo->quote($schema));
        }

        return $pdo;
    }

    /**
     * @param array<string, mixed> $dbConfig
     * @return array<int, mixed>
     */
    public function options(string $engine, array $dbConfig): array
    {
        // Set common PDO options
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        // Add engine-specific options
        if ($engine === 'mysql' && ($dbConfig['strict'] ?? true) === true) {
            $options[PDO::MYSQL_ATTR_INIT_COMMAND] = "SET sql_mode='STRICT_ALL_TABLES'";
        }
        if ($engine === 'mysql' && is_array($dbConfig['ssl'] ?? null)) {
            $options = MySQLDriver::sslOptions($dbConfig['ssl']) + $options;
        }

        // Optional connect timeout. The installer's ConnectionTester sets a short one so an
        // unreachable host fails fast instead of hanging on the OS default (~75s). MySQL honors
        // PDO::ATTR_TIMEOUT for connect; PostgreSQL uses connect_timeout in the DSN (see dsn()).
        if (isset($dbConfig['timeout']) && (int) $dbConfig['timeout'] > 0) {
            $options[PDO::ATTR_TIMEOUT] = (int) $dbConfig['timeout'];
        }

        return $options;
    }

    /**
     * Build database-specific connection DSN
     *
     * Generates connection string with support for:
     * MySQL:
     * - Host, port, database name
     * - Character set configuration
     * - SSL settings
     *
     * PostgreSQL:
     * - Host, port, database name
     * - Schema search path
     * - SSL mode configuration
     *
     * SQLite:
     * - File path handling
     * - Directory creation
     * - Journal mode settings
     *
     * @param  string $engine Database engine type
     * @param  array  $config Engine-specific configuration
     * @return string Formatted DSN string
     * @throws \Glueful\Http\Exceptions\Domain\BusinessLogicException For unsupported engines
     */
    /**
     * @param array<string, mixed> $config
     */
    public function dsn(string $engine, array $config): string
    {
        return match ($engine) {
            'mysql' => sprintf(
                'mysql:host=%s;dbname=%s;port=%d;charset=%s',
                $config['host'] ?? '127.0.0.1',
                $config['db'] ?? '',
                $config['port'] ?? 3306,
                $config['charset'] ?? 'utf8mb4'
            ),
            'pgsql' => sprintf(
                'pgsql:host=%s;port=%d;dbname=%s%s',
                $config['host'] ?? '127.0.0.1',
                $config['port'] ?? 5432,
                $config['db'] ?? 'postgres',
                $this->pgsqlDsnExtras($config)
            ),
            'sqlite' => $this->prepareSQLiteDSN(
                (isset($config['primary']) && is_string($config['primary']) && $config['primary'] !== '')
                    ? $config['primary']
                    : $this->resolveSQLitePath()
            ),
            default => throw BusinessLogicException::operationNotAllowed(
                'database_connection',
                "Unsupported database engine: {$engine}"
            ),
        };
    }

    /**
     * Optional pgsql DSN parameters appended only when configured: SSL mode and connect timeout.
     * (pdo_pgsql honors neither via PDO::ATTR_* for connect, so they belong in the DSN.)
     *
     * @param array<string, mixed> $config
     */
    private function pgsqlDsnExtras(array $config): string
    {
        $extras = '';
        if (isset($config['sslmode']) && is_string($config['sslmode']) && $config['sslmode'] !== '') {
            $extras .= ';sslmode=' . $config['sslmode'];
        }
        if (isset($config['timeout']) && (int) $config['timeout'] > 0) {
            $extras .= ';connect_timeout=' . (int) $config['timeout'];
        }
        return $extras;
    }

    /**
     * Prepare SQLite database storage
     *
     * Ensures database file location is:
     * - Accessible
     * - Has proper permissions
     * - Parent directory exists
     *
     * @param  string $dbPath Target database file path
     * @return string SQLite connection string
     * @throws \Glueful\Http\Exceptions\Domain\BusinessLogicException If path is invalid or inaccessible
     */
    private function prepareSQLiteDSN(string $dbPath): string
    {
        if ($dbPath !== ':memory:' && !str_starts_with($dbPath, 'file:')) {
            @mkdir(dirname($dbPath), 0755, true); // Ensure directory exists
        }
        return "sqlite:{$dbPath}";
    }

    /**
     * Resolve a fallback SQLite database path when config is not available.
     */
    private function resolveSQLitePath(): string
    {
        $path = function_exists('env')
            ? env('DB_SQLITE_DATABASE', 'storage/database/glueful.sqlite')
            : ($_ENV['DB_SQLITE_DATABASE'] ?? 'storage/database/glueful.sqlite');

        if (!is_string($path) || $path === '') {
            $path = 'storage/database/glueful.sqlite';
        }

        // In-memory (`:memory:`) and `file:` URI databases are not filesystem paths — never
        // prefix them with the project root (that created a file literally named `:memory:`).
        // If absolute, use as-is.
        if (
            $path === ':memory:' || str_starts_with($path, 'file:') ||
            str_starts_with($path, '/') || str_starts_with($path, DIRECTORY_SEPARATOR) ||
            (PHP_OS_FAMILY === 'Windows' && preg_match('/^[a-zA-Z]:/', $path) === 1)
        ) {
            return $path;
        }

        $basePath = $this->context?->getBasePath() ?? (getcwd() ?: dirname(__DIR__, 2));
        return rtrim($basePath, '/') . '/' . ltrim($path, '/');
    }
}
