<?php

declare(strict_types=1);

namespace Glueful\Tests\Integration\Database\Migrations;

use Glueful\Database\Connection;
use Glueful\Migrations\CreateAuthRefreshTokensTable;
use Glueful\Migrations\CreateAuthSessionsTable;
use PHPUnit\Framework\TestCase;

/**
 * The auth tables can be created on a real server. MySQL refuses a literal default on a TEXT
 * column (error 1101), so `auth_sessions.provider` stopped every install at the first core
 * migration, which SQLite never noticed. Runs only on a server lane:
 *
 *     GLUEFUL_TEST_DB_DRIVER=pgsql (DB_PGSQL_HOST/PORT/DATABASE/USERNAME/PASSWORD)
 *     GLUEFUL_TEST_DB_DRIVER=mysql (DB_MYSQL_HOST/PORT/DATABASE/USERNAME/PASSWORD)
 *
 * The migrations fix the table names, so it skips a database that already has them.
 */
final class CoreMigrationsServerTest extends TestCase
{
    private ?Connection $db = null;

    protected function setUp(): void
    {
        $driver = getenv('GLUEFUL_TEST_DB_DRIVER');
        if ($driver !== 'pgsql' && $driver !== 'mysql') {
            self::markTestSkipped('Requires a server lane (GLUEFUL_TEST_DB_DRIVER=pgsql or mysql).');
        }

        $db = new Connection(self::config($driver));
        $schema = $db->getSchemaBuilder();
        if ($schema->hasTable('auth_sessions') || $schema->hasTable('auth_refresh_tokens')) {
            self::markTestSkipped('The database already has the auth tables.');
        }
        $this->db = $db;
    }

    protected function tearDown(): void
    {
        $this->db?->getPDO()->exec('DROP TABLE IF EXISTS auth_refresh_tokens');
        $this->db?->getPDO()->exec('DROP TABLE IF EXISTS auth_sessions');
        parent::tearDown();
    }

    public function testTheAuthTablesAreCreatedWithTheirDefaults(): void
    {
        $migrations = dirname(__DIR__, 4) . '/migrations/auth';
        require_once $migrations . '/001_CreateAuthSessionsTable.php';
        require_once $migrations . '/002_CreateAuthRefreshTokensTable.php';
        $db = $this->db;
        self::assertNotNull($db);

        (new CreateAuthSessionsTable())->up($db->getSchemaBuilder());
        (new CreateAuthRefreshTokensTable())->up($db->getSchemaBuilder());

        $db->getPDO()->exec(
            "INSERT INTO auth_sessions (uuid, user_uuid, expires_at) VALUES ('s1', 'u1', '2030-01-01 00:00:00')"
        );
        $row = $db->table('auth_sessions')->where('uuid', 's1')->first();
        self::assertSame('jwt', $row['provider'] ?? null);
        self::assertSame('active', $row['status'] ?? null);
    }

    /** @return array<string, mixed> */
    private static function config(string $driver): array
    {
        $prefix = $driver === 'pgsql' ? 'DB_PGSQL_' : 'DB_MYSQL_';
        $server = [
            'host' => getenv($prefix . 'HOST') ?: '127.0.0.1',
            'port' => (int) (getenv($prefix . 'PORT') ?: ($driver === 'pgsql' ? 5432 : 3306)),
            'db' => getenv($prefix . 'DATABASE') ?: 'glueful_test',
            'user' => getenv($prefix . 'USERNAME') ?: ($driver === 'pgsql' ? 'postgres' : 'root'),
            'pass' => getenv($prefix . 'PASSWORD') ?: '',
        ];
        if ($driver === 'pgsql') {
            $server['schema'] = getenv('DB_PGSQL_SCHEMA') ?: 'public';
        }

        return ['engine' => $driver, $driver => $server, 'pooling' => ['enabled' => false]];
    }
}
