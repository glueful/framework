<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Database\Query;

use Glueful\Cache\CacheStore;
use Glueful\Database\Connection;
use Glueful\Database\Driver\DatabaseDriver;
use Glueful\Database\Driver\MySQLDriver;
use Glueful\Database\Driver\PostgreSQLDriver;
use Glueful\Database\Execution\Interfaces\QueryExecutorInterface;
use Glueful\Database\Features\PaginationBuilder;
use Glueful\Database\ORM\Builder;
use Glueful\Database\Query\QueryState;
use Glueful\Database\Query\RowLock;
use Glueful\Database\QueryBuilder;
use Glueful\Database\QueryCacheService;
use Glueful\Database\QueryLogger;
use PHPUnit\Framework\TestCase;

/**
 * Locking reads were hand-written SQL everywhere (Commerce, Tenancy, the refresh-token store),
 * each deciding the clause per database its own way. lockForUpdate() / sharedLock() take the
 * clause from RowLock: FOR UPDATE / FOR SHARE on PostgreSQL, FOR UPDATE / LOCK IN SHARE MODE on
 * MySQL, nothing on SQLite. The clause goes after LIMIT/OFFSET, pagination keeps it there and
 * drops it from its count, and a locking read is never answered from the query cache.
 */
final class RowLockTest extends TestCase
{
    private ?string $dbPath = null;

    protected function tearDown(): void
    {
        if ($this->dbPath !== null && is_file($this->dbPath)) {
            @unlink($this->dbPath);
        }
        parent::tearDown();
    }

    public function testClausePerDriverAndMode(): void
    {
        self::assertSame(' FOR UPDATE', RowLock::clause('pgsql', RowLock::UPDATE));
        self::assertSame(' FOR SHARE', RowLock::clause('pgsql', RowLock::SHARE));
        self::assertSame(' FOR UPDATE', RowLock::clause('mysql', RowLock::UPDATE));
        self::assertSame(' LOCK IN SHARE MODE', RowLock::clause('mysql', RowLock::SHARE));
        self::assertSame('', RowLock::clause('sqlite', RowLock::UPDATE));
        self::assertSame('', RowLock::clause('sqlite', RowLock::SHARE));
        self::assertSame('', RowLock::clause('pgsql', null));
        // An unknown driver gets an unlocked read, not a syntax error.
        self::assertSame('', RowLock::clause('sqlsrv', RowLock::UPDATE));
    }

    public function testSplitSeparatesATrailingLockingClause(): void
    {
        self::assertSame(['SELECT * FROM a LIMIT 1', ' FOR UPDATE'], RowLock::split('SELECT * FROM a LIMIT 1 FOR UPDATE'));
        self::assertSame(['SELECT * FROM a', ' LOCK IN SHARE MODE'], RowLock::split('SELECT * FROM a LOCK IN SHARE MODE'));
        self::assertSame(['SELECT * FROM a', ' FOR SHARE SKIP LOCKED'], RowLock::split('SELECT * FROM a FOR SHARE SKIP LOCKED'));
        self::assertSame(['SELECT * FROM a', ' FOR NO KEY UPDATE OF a NOWAIT'], RowLock::split('SELECT * FROM a FOR NO KEY UPDATE OF a NOWAIT'));
        self::assertSame(['SELECT * FROM a', ''], RowLock::split('SELECT * FROM a'));
        self::assertFalse(RowLock::isLocking("SELECT * FROM a WHERE note = 'for update'"));
    }

    public function testSqliteGetsNoClause(): void
    {
        $query = $this->connection()->table('items')->where('id', '=', 1)->lockForUpdate();

        self::assertStringNotContainsString('FOR', $query->toSql());
        self::assertStringNotContainsString('LOCK', $this->connection()->table('items')->sharedLock()->toSql());
    }

    public function testPostgresClausesComeAfterLimitAndOffset(): void
    {
        $conn = $this->connection(new PostgreSQLDriver());

        self::assertSame(
            'SELECT * FROM "items" WHERE "id" = ? LIMIT 5 OFFSET 10 FOR UPDATE',
            $conn->table('items')->where('id', '=', 1)->limit(5)->offset(10)->lockForUpdate()->toSql()
        );
        self::assertStringEndsWith(' LIMIT 5 FOR SHARE', $conn->table('items')->sharedLock()->limit(5)->toSql());
    }

    public function testMysqlClauses(): void
    {
        $conn = $this->connection(new MySQLDriver());

        self::assertStringEndsWith(' LIMIT 1 FOR UPDATE', $conn->table('items')->lockForUpdate()->limit(1)->toSql());
        self::assertStringEndsWith(' LOCK IN SHARE MODE', $conn->table('items')->sharedLock()->toSql());
    }

    public function testTheLastLockCallWinsAndClonesKeepIt(): void
    {
        $query = $this->connection(new PostgreSQLDriver())->table('items')->lockForUpdate()->sharedLock();

        self::assertStringEndsWith(' FOR SHARE', $query->toSql());
        self::assertStringEndsWith(' FOR SHARE', $query->clone()->toSql());

        $state = new QueryState();
        $state->setLock(RowLock::UPDATE);
        self::assertSame(RowLock::UPDATE, $state->clone()->getLock());
        $state->reset();
        self::assertNull($state->getLock());
    }

    public function testUnknownLockModeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new QueryState())->setLock('exclusive');
    }

    public function testOrmBuilderForwardsTheLock(): void
    {
        $query = $this->connection(new MySQLDriver())->table('items');
        (new Builder($query))->lockForUpdate();
        self::assertStringEndsWith(' FOR UPDATE', $query->toSql());

        (new Builder($query))->sharedLock();
        self::assertStringEndsWith(' LOCK IN SHARE MODE', $query->toSql());
    }

    public function testPaginationKeepsTheLockAfterLimitAndDropsItFromTheCount(): void
    {
        $pagination = new PaginationBuilder($this->createMock(QueryExecutorInterface::class), new QueryLogger());

        self::assertSame(
            'SELECT * FROM "items" ORDER BY "id" ASC LIMIT ? OFFSET ? FOR UPDATE',
            $pagination->applyPagination('SELECT * FROM "items" ORDER BY "id" ASC LIMIT 5 OFFSET 0 FOR UPDATE', 1, 5)
        );
        self::assertSame(
            'SELECT COUNT(*) as total FROM "items" WHERE "a" = ?',
            $pagination->buildCountQuery('SELECT * FROM "items" WHERE "a" = ? ORDER BY "id" ASC LIMIT 5 FOR SHARE')
        );
        self::assertSame(
            'SELECT COUNT(*) as total FROM "items"',
            $pagination->buildCountQuery('SELECT * FROM "items" LIMIT 5 LOCK IN SHARE MODE')
        );
    }

    public function testLockedReadsPaginateOnSqlite(): void
    {
        $page = $this->connection()->table('items')->orderBy('id')->lockForUpdate()->paginate(2, 2);

        self::assertSame(['c', 'd'], array_column($page['data'], 'name'));
        self::assertSame(5, $page['total']);
        self::assertSame(['a'], array_column($this->connection()->table('items')->sharedLock()->limit(1)->get(), 'name'));
    }

    public function testALockingReadSkipsTheQueryCache(): void
    {
        $query = $this->connection()->table('items')->cache(60)->lockForUpdate();
        $executor = $this->createMock(QueryExecutorInterface::class);
        $executor->expects(self::once())
            ->method('executeQuery')
            ->with(self::anything(), self::anything(), 60, [], false)
            ->willReturn([]);
        (new \ReflectionProperty(QueryBuilder::class, 'queryExecutor'))->setValue($query, $executor);

        $query->get();
    }

    public function testTheQueryCacheRefusesEveryLockingRead(): void
    {
        $service = new QueryCacheService($this->createMock(CacheStore::class));
        $isCacheable = new \ReflectionMethod(QueryCacheService::class, 'isCacheable');

        foreach (
            [
                'SELECT * FROM a FOR UPDATE',
                'SELECT * FROM a FOR SHARE',
                'SELECT * FROM a LOCK IN SHARE MODE',
                'SELECT * FROM a FOR NO KEY UPDATE',
                'SELECT * FROM a FOR KEY SHARE',
            ] as $sql
        ) {
            self::assertFalse($isCacheable->invoke($service, $sql), $sql);
        }
    }

    /** A seeded SQLite connection; with `$driver`, SQL is generated for that database instead. */
    private function connection(?DatabaseDriver $driver = null): Connection
    {
        if ($this->dbPath === null) {
            $this->dbPath = tempnam(sys_get_temp_dir(), 'rowlock-');
            self::assertIsString($this->dbPath);
            $pdo = new \PDO('sqlite:' . $this->dbPath);
            $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)');
            foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
                $pdo->prepare('INSERT INTO items (name) VALUES (?)')->execute([$name]);
            }
        }

        $conn = new Connection([
            'engine' => 'sqlite',
            'sqlite' => ['primary' => $this->dbPath],
            'pooling' => ['enabled' => false],
        ]);
        if ($driver !== null) {
            (new \ReflectionProperty(Connection::class, 'driver'))->setValue($conn, $driver);
        }

        return $conn;
    }
}
