<?php

declare(strict_types=1);

namespace Glueful\Tests\Integration\Database;

use Glueful\Database\Connection;
use PHPUnit\Framework\TestCase;

/**
 * lockForUpdate() / sharedLock() take real row locks on a real server: while one session holds
 * the lock, a second session cannot take a conflicting one. Runs only on a server lane:
 *
 *     GLUEFUL_TEST_DB_DRIVER=pgsql (DB_PGSQL_HOST/PORT/DATABASE/USERNAME/PASSWORD)
 *     GLUEFUL_TEST_DB_DRIVER=mysql (DB_MYSQL_HOST/PORT/DATABASE/USERNAME/PASSWORD)
 *
 * It creates and drops its own table, so the database can be shared. Rows are locked by primary
 * key: on InnoDB a lock through an unindexed column also locks every row the scan passes.
 */
final class RowLockServerTest extends TestCase
{
    private Connection $holder;
    private Connection $other;
    private string $table;

    protected function setUp(): void
    {
        $driver = getenv('GLUEFUL_TEST_DB_DRIVER');
        if ($driver !== 'pgsql' && $driver !== 'mysql') {
            self::markTestSkipped('Requires a server lane (GLUEFUL_TEST_DB_DRIVER=pgsql or mysql).');
        }

        $this->holder = new Connection(self::config($driver));
        $this->other = new Connection(self::config($driver));
        $this->table = 'rowlock_probe_' . bin2hex(random_bytes(4));

        $id = $driver === 'pgsql' ? 'id SERIAL PRIMARY KEY' : 'id INT AUTO_INCREMENT PRIMARY KEY';
        $pdo = $this->holder->getPDO();
        $pdo->exec("CREATE TABLE {$this->table} ({$id}, name VARCHAR(20) NOT NULL)");
        foreach (['a', 'b', 'c'] as $name) {
            $pdo->prepare("INSERT INTO {$this->table} (name) VALUES (?)")->execute([$name]);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->table)) {
            $pdo = $this->holder->getPDO();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $pdo->exec("DROP TABLE IF EXISTS {$this->table}");
        }
        parent::tearDown();
    }

    public function testLockForUpdateBlocksEveryOtherLock(): void
    {
        $this->holder->getPDO()->beginTransaction();
        $row = $this->holder->table($this->table)->where('id', '=', 1)->lockForUpdate()->first();
        self::assertSame('a', $row['name'] ?? null);

        self::assertFalse($this->tryLock(1, exclusive: true));
        self::assertFalse($this->tryLock(1, exclusive: false));
        self::assertTrue($this->tryLock(2, exclusive: true), 'only the selected row is locked');

        $this->holder->getPDO()->rollBack();
        self::assertTrue($this->tryLock(1, exclusive: true), 'the lock ends with the transaction');
    }

    public function testSharedLockAdmitsReadersAndBlocksWriters(): void
    {
        $this->holder->getPDO()->beginTransaction();
        $this->holder->table($this->table)->where('id', '=', 1)->sharedLock()->get();

        self::assertTrue($this->tryLock(1, exclusive: false));
        self::assertFalse($this->tryLock(1, exclusive: true));

        $this->holder->getPDO()->rollBack();
    }

    public function testALockedPageReadsAndCountsOnTheServer(): void
    {
        $this->holder->getPDO()->beginTransaction();
        $page = $this->holder->table($this->table)->orderBy('id')->lockForUpdate()->paginate(2, 2);

        self::assertSame(['c'], array_column($page['data'], 'name'));
        self::assertSame(3, $page['total']);
        self::assertFalse($this->tryLock(3, exclusive: true));

        $this->holder->getPDO()->rollBack();
    }

    /**
     * Tries, from the second session, to lock row `$id` without waiting for the holder: NOWAIT on PostgreSQL, a one-second lock wait on MySQL (5.7 has no NOWAIT).
     */
    private function tryLock(int $id, bool $exclusive): bool
    {
        $pdo = $this->other->getPDO();
        if ($this->other->getDriverName() === 'pgsql') {
            $clause = $exclusive ? ' FOR UPDATE NOWAIT' : ' FOR SHARE NOWAIT';
        } else {
            $clause = $exclusive ? ' FOR UPDATE' : ' LOCK IN SHARE MODE';
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        }

        $pdo->beginTransaction();
        try {
            $probe = $pdo->prepare("SELECT id FROM {$this->table} WHERE id = ?{$clause}");
            $probe->execute([$id]);

            return count($probe->fetchAll()) === 1;
        } catch (\PDOException $e) {
            // 55P03: PostgreSQL lock not available; 1205: MySQL lock wait timeout.
            if ($e->getCode() === '55P03' || (string) ($e->errorInfo[1] ?? '') === '1205') {
                return false;
            }
            throw $e;
        } finally {
            $pdo->rollBack();
        }
    }

    /** @return array<string, mixed> */
    private static function config(string $driver): array
    {
        return [
            'engine' => $driver,
            $driver => $driver === 'pgsql'
                ? [
                    'host' => getenv('DB_PGSQL_HOST') ?: '127.0.0.1',
                    'port' => (int) (getenv('DB_PGSQL_PORT') ?: 5432),
                    'db' => getenv('DB_PGSQL_DATABASE') ?: 'glueful_test',
                    'user' => getenv('DB_PGSQL_USERNAME') ?: 'postgres',
                    'pass' => getenv('DB_PGSQL_PASSWORD') ?: '',
                    'schema' => getenv('DB_PGSQL_SCHEMA') ?: 'public',
                ]
                : [
                    'host' => getenv('DB_MYSQL_HOST') ?: '127.0.0.1',
                    'port' => (int) (getenv('DB_MYSQL_PORT') ?: 3306),
                    'db' => getenv('DB_MYSQL_DATABASE') ?: 'glueful_test',
                    'user' => getenv('DB_MYSQL_USERNAME') ?: 'root',
                    'pass' => getenv('DB_MYSQL_PASSWORD') ?: '',
                ],
            'pooling' => ['enabled' => false],
        ];
    }
}
