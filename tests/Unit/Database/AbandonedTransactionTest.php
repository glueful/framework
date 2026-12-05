<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Database;

use Glueful\Database\Connection;
use PHPUnit\Framework\TestCase;

/**
 * Database handles are shared by the whole process. In a long-running worker, a transaction a
 * request left open swallowed the next request's writes, and the connection's transaction level
 * stayed raised.
 */
final class AbandonedTransactionTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = new Connection([
            'engine' => 'sqlite',
            'sqlite' => ['primary' => ':memory:'],
            'pooling' => ['enabled' => false],
        ]);
        $this->connection->getPDO()->exec('CREATE TABLE IF NOT EXISTS notes (body TEXT)');
        $this->connection->getPDO()->exec('DELETE FROM notes');
    }

    protected function tearDown(): void
    {
        Connection::rollBackAbandonedTransactions();
    }

    public function testNothingToDoWithoutAnOpenTransaction(): void
    {
        self::assertSame(0, Connection::rollBackAbandonedTransactions());
    }

    public function testANestedTransactionLeftOpenIsRolledBackAndTheLevelReset(): void
    {
        $manager = $this->connection->getTransactionManager();
        $manager->begin();
        $manager->begin();
        $this->connection->getPDO()->exec("INSERT INTO notes VALUES ('abandoned')");

        self::assertSame(1, Connection::rollBackAbandonedTransactions());

        self::assertSame(0, $this->connection->transactionLevel());
        self::assertFalse($this->connection->getPDO()->inTransaction());
        self::assertSame(0, $this->rows());

        // The next request's transaction is a real one again, and commits.
        $this->connection->transaction(function (): void {
            $this->connection->getPDO()->exec("INSERT INTO notes VALUES ('kept')");
        });
        self::assertSame(1, $this->rows());
    }

    public function testATransactionBegunOnTheRawHandleIsRolledBack(): void
    {
        $this->connection->getPDO()->beginTransaction();
        $this->connection->getPDO()->exec("INSERT INTO notes VALUES ('abandoned')");

        self::assertSame(1, Connection::rollBackAbandonedTransactions());

        self::assertFalse($this->connection->getPDO()->inTransaction());
        self::assertSame(0, $this->rows());
    }

    private function rows(): int
    {
        return (int) $this->connection->getPDO()->query('SELECT COUNT(*) FROM notes')->fetchColumn();
    }
}
