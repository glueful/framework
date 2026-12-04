<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Database\Driver;

use Glueful\Database\Connection;
use Glueful\Database\Driver\SQLiteDriver;
use PHPUnit\Framework\TestCase;

/**
 * SQLite treats a double-quoted name that matches no column as a string literal. With double
 * quotes, a misspelled column in a query or in DDL silently became a constant: a SELECT
 * returned the text, a WHERE compared against it, CREATE INDEX indexed it. The SQLite driver
 * and schema generator quote with backticks, which are always identifiers, so a misspelling
 * fails with "no such column".
 */
final class SqliteIdentifierQuotingTest extends TestCase
{
    private Connection $conn;

    protected function setUp(): void
    {
        $this->conn = new Connection([
            'engine' => 'sqlite',
            'sqlite' => ['primary' => ':memory:'],
            'pooling' => ['enabled' => false],
        ]);
        $this->conn->getSchemaBuilder()->createTable('items', function ($table): void {
            $table->bigInteger('id')->primary()->autoIncrement();
            $table->string('status', 20);
        });
        $this->conn->table('items')->insert(['status' => 'open']);
    }

    public function testAMisspelledColumnInASelectFails(): void
    {
        $this->expectException(\Throwable::class);
        $this->expectExceptionMessageMatches('/no such column/');
        $this->conn->table('items')->select(['statsu'])->get();
    }

    public function testAMisspelledColumnInAWhereFails(): void
    {
        $this->expectException(\Throwable::class);
        $this->expectExceptionMessageMatches('/no such column/');
        $this->conn->table('items')->where('statsu', '=', 'statsu')->get();
    }

    public function testAnIndexOnAMissingColumnFails(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/no such column/');
        $this->conn->getSchemaBuilder()->addIndex([['table' => 'items', 'column' => 'statsu', 'name' => 'idx_typo']]);
    }

    public function testCorrectlySpelledQueriesStillWork(): void
    {
        self::assertSame(
            [['status' => 'open']],
            $this->conn->table('items')->select(['status'])->where('status', '=', 'open')->get()
        );
    }

    public function testAnEmbeddedBacktickCannotEndTheQuoting(): void
    {
        self::assertSame('`a``b`', (new SQLiteDriver())->wrapIdentifier('a`b'));
        self::assertSame('`t`.`c`', (new SQLiteDriver())->wrapIdentifier('t.c'));
        self::assertSame('`items` AS `i`', (new SQLiteDriver())->wrapIdentifier('items i'));
    }
}
