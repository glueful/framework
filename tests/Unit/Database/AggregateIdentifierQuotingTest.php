<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Database;

use Glueful\Database\Connection;
use PHPUnit\Framework\TestCase;

/**
 * count(), exists() and max() quote the table (and max() its column) the way get() does. They
 * put both into the SQL bare, so a table or column whose name needs quoting failed there while
 * get() worked: a reserved word anywhere, and on PostgreSQL a mixed-case name, which it folds to
 * lowercase.
 *
 * Runs on SQLite by default; set GLUEFUL_TEST_DB_DRIVER=pgsql or mysql to run it on a server.
 */
final class AggregateIdentifierQuotingTest extends TestCase
{
    private Connection $conn;

    protected function setUp(): void
    {
        $this->conn = new Connection(self::config());
        $schema = $this->conn->getSchemaBuilder();
        $schema->dropTableIfExists('check');
        $schema->createTable('check', function ($table) {
            $table->bigInteger('id')->primary();
            $table->integer('order');
        });
        $this->conn->table('check')->insert(['id' => 1, 'order' => 3]);
        $this->conn->table('check')->insert(['id' => 2, 'order' => 7]);
    }

    protected function tearDown(): void
    {
        $this->conn->getSchemaBuilder()->dropTableIfExists('check');
        if ($this->conn->getDriverName() === 'pgsql') {
            $this->conn->getPDO()->exec('DROP TABLE IF EXISTS "AggLedger"');
        }
    }

    public function testCountAndExistsOnATableNamedWithAReservedWord(): void
    {
        self::assertCount(2, $this->conn->table('check')->get(), 'get() already quoted it');
        self::assertSame(2, $this->conn->table('check')->count());
        self::assertTrue($this->conn->table('check')->exists());
    }

    public function testMaxOnAColumnNamedWithAReservedWord(): void
    {
        self::assertEquals(7, $this->conn->table('check')->max('order'));
        self::assertEquals(7, $this->conn->table('check')->max('check.order'));
    }

    public function testCountAndMaxWithAnAliasedTable(): void
    {
        self::assertSame(1, $this->conn->table('check c')->where('c.id', '=', 1)->count());
        self::assertEquals(3, $this->conn->table('check c')->where('c.id', '=', 1)->max('c.order'));
    }

    public function testCountAndMaxOnAMixedCaseTableOnPostgres(): void
    {
        if ($this->conn->getDriverName() !== 'pgsql') {
            self::markTestSkipped('Only PostgreSQL folds an unquoted name to lowercase.');
        }
        $this->conn->getPDO()->exec('DROP TABLE IF EXISTS "AggLedger"');
        $this->conn->getPDO()->exec('CREATE TABLE "AggLedger" (id int, "Amount" int)');
        $this->conn->getPDO()->exec('INSERT INTO "AggLedger" VALUES (1, 5), (2, 9)');

        self::assertSame(2, $this->conn->table('AggLedger')->count());
        self::assertEquals(9, $this->conn->table('AggLedger')->max('Amount'));
    }

    /** @return array<string, mixed> */
    private static function config(): array
    {
        $driver = getenv('GLUEFUL_TEST_DB_DRIVER');
        if ($driver === 'pgsql') {
            return ['engine' => 'pgsql', 'pooling' => ['enabled' => false], 'pgsql' => [
                'host' => getenv('DB_PGSQL_HOST') ?: '127.0.0.1',
                'port' => (int) (getenv('DB_PGSQL_PORT') ?: 5432),
                'db' => getenv('DB_PGSQL_DATABASE') ?: 'glueful_test',
                'user' => getenv('DB_PGSQL_USERNAME') ?: 'postgres',
                'pass' => getenv('DB_PGSQL_PASSWORD') ?: '',
                'schema' => getenv('DB_PGSQL_SCHEMA') ?: 'public',
            ]];
        }
        if ($driver === 'mysql') {
            return ['engine' => 'mysql', 'pooling' => ['enabled' => false], 'mysql' => [
                'host' => getenv('DB_MYSQL_HOST') ?: '127.0.0.1',
                'port' => (int) (getenv('DB_MYSQL_PORT') ?: 3306),
                'db' => getenv('DB_MYSQL_DATABASE') ?: 'glueful_test',
                'user' => getenv('DB_MYSQL_USERNAME') ?: 'root',
                'pass' => getenv('DB_MYSQL_PASSWORD') ?: '',
            ]];
        }

        return ['engine' => 'sqlite', 'sqlite' => ['primary' => ':memory:'], 'pooling' => ['enabled' => false]];
    }
}
