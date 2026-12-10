<?php

declare(strict_types=1);

namespace Glueful\Tests\Integration\Database;

use Glueful\Database\Connection;
use PHPUnit\Framework\TestCase;

/**
 * On PostgreSQL the soft-delete filter decides whether a table has `deleted_at` by resolving the
 * table exactly as the query does: through the connection's search_path, honouring a schema
 * qualifier and quoted (case-preserved) names. The old information_schema lookup matched the
 * bare name in any schema, so a same-named table elsewhere decided for this one, and a
 * schema-qualified name never matched at all.
 *
 * PostgreSQL only; run with
 *     GLUEFUL_TEST_DB_DRIVER=pgsql (DB_PGSQL_HOST/PORT/DATABASE/USERNAME/PASSWORD)
 */
final class SoftDeleteColumnLookupServerTest extends TestCase
{
    private Connection $conn;
    private string $suffix;

    protected function setUp(): void
    {
        if (getenv('GLUEFUL_TEST_DB_DRIVER') !== 'pgsql') {
            self::markTestSkipped('Requires the PostgreSQL lane (GLUEFUL_TEST_DB_DRIVER=pgsql).');
        }

        $this->conn = new Connection(['engine' => 'pgsql', 'pooling' => ['enabled' => false], 'pgsql' => [
            'host' => getenv('DB_PGSQL_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('DB_PGSQL_PORT') ?: 5432),
            'db' => getenv('DB_PGSQL_DATABASE') ?: 'glueful_test',
            'user' => getenv('DB_PGSQL_USERNAME') ?: 'postgres',
            'pass' => getenv('DB_PGSQL_PASSWORD') ?: '',
            'schema' => 'public',
        ]]);
        $this->suffix = bin2hex(random_bytes(3));

        $this->exec('CREATE SCHEMA ' . $this->other());
        // Same name in two schemas: soft-deletable elsewhere, not soft-deletable on the search_path.
        $this->exec('CREATE TABLE ' . $this->other() . '.' . $this->shared() . ' (id int, deleted_at timestamp)');
        $this->exec('CREATE TABLE public.' . $this->shared() . ' (id int)');
        $this->exec('INSERT INTO public.' . $this->shared() . ' VALUES (1), (2)');
        // A soft-deletable table reached only by its qualified name.
        $this->exec('CREATE TABLE ' . $this->other() . '.' . $this->qualifiedOnly() . ' (id int, deleted_at timestamp)');
        $this->exec('INSERT INTO ' . $this->other() . '.' . $this->qualifiedOnly() . " VALUES (1, NULL), (2, now())");
        // Mixed case, created quoted.
        $this->exec('CREATE TABLE public."' . $this->mixed() . '" (id int, deleted_at timestamp)');
        $this->exec('INSERT INTO public."' . $this->mixed() . '" VALUES (1, NULL), (2, now())');
        // deleted_at added and then dropped.
        $this->exec('CREATE TABLE public.' . $this->dropped() . ' (id int, deleted_at timestamp)');
        $this->exec('ALTER TABLE public.' . $this->dropped() . ' DROP COLUMN deleted_at');
        $this->exec('INSERT INTO public.' . $this->dropped() . ' VALUES (1), (2)');
    }

    protected function tearDown(): void
    {
        if (!isset($this->conn)) {
            return;
        }
        $this->exec('DROP SCHEMA IF EXISTS ' . $this->other() . ' CASCADE');
        $this->exec('DROP TABLE IF EXISTS public.' . $this->shared());
        $this->exec('DROP TABLE IF EXISTS public."' . $this->mixed() . '"');
        $this->exec('DROP TABLE IF EXISTS public.' . $this->dropped());
    }

    public function testASameNamedTableInAnotherSchemaDoesNotDecide(): void
    {
        // Filtering here would reference a deleted_at column this table doesn't have.
        self::assertSame(2, $this->conn->table($this->shared())->count());
    }

    public function testASchemaQualifiedTableIsFiltered(): void
    {
        $table = $this->other() . '.' . $this->qualifiedOnly();

        self::assertSame(1, $this->conn->table($table)->count());
        self::assertSame(2, $this->conn->table($table)->withTrashed()->count());
    }

    public function testAMixedCaseTableIsFiltered(): void
    {
        self::assertSame(1, $this->conn->table($this->mixed())->count());
        self::assertSame(2, $this->conn->table($this->mixed())->withTrashed()->count());
        self::assertCount(1, $this->conn->table($this->mixed())->get());
    }

    public function testADroppedDeletedAtColumnIsNotSoftDeletable(): void
    {
        self::assertSame(2, $this->conn->table($this->dropped())->count());
    }

    public function testAMissingTableIsNotSoftDeletableAndDoesNotThrow(): void
    {
        $handler = new \Glueful\Database\Features\SoftDeleteHandler(
            $this->conn->getPDO(),
            $this->conn->getDriver(),
            new \Glueful\Database\Query\UpdateBuilder(
                $this->conn->getDriver(),
                $this->createMock(\Glueful\Database\Execution\Interfaces\QueryExecutorInterface::class)
            ),
            'missing-table-test'
        );

        self::assertFalse($handler->appliesTo('no_such_table_' . $this->suffix));
        self::assertFalse($handler->appliesTo('no_such_schema_' . $this->suffix . '.items'));
    }

    private function other(): string
    {
        return 'sd_other_' . $this->suffix;
    }

    private function shared(): string
    {
        return 'sd_shared_' . $this->suffix;
    }

    private function qualifiedOnly(): string
    {
        return 'sd_qualified_' . $this->suffix;
    }

    private function mixed(): string
    {
        return 'SdMixed_' . $this->suffix;
    }

    private function dropped(): string
    {
        return 'sd_dropped_' . $this->suffix;
    }

    private function exec(string $sql): void
    {
        $this->conn->getPDO()->exec($sql);
    }
}
