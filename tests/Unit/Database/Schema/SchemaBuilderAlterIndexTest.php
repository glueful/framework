<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Database\Schema;

use Glueful\Database\Connection;
use PHPUnit\Framework\TestCase;

final class SchemaBuilderAlterIndexTest extends TestCase
{
    private ?string $dbPath = null;

    protected function tearDown(): void
    {
        if ($this->dbPath !== null && is_file($this->dbPath)) {
            @unlink($this->dbPath);
        }

        parent::tearDown();
    }

    public function test_alter_table_can_add_index_to_existing_column(): void
    {
        $conn = $this->sqliteConnection();
        $schema = $conn->getSchemaBuilder();

        $this->createItemsTable($conn);

        $schema->alterTable('items', function ($table): void {
            $table->index('status', 'idx_items_status');
        });

        self::assertTrue($this->sqliteIndexExists($conn, 'idx_items_status'));
    }

    public function test_alter_table_can_drop_existing_index(): void
    {
        $conn = $this->sqliteConnection();
        $schema = $conn->getSchemaBuilder();

        $this->createItemsTable($conn);
        $schema->alterTable('items', function ($table): void {
            $table->index('status', 'idx_items_status');
        });
        self::assertTrue($this->sqliteIndexExists($conn, 'idx_items_status'));

        $schema->alterTable('items', function ($table): void {
            $table->dropIndex('idx_items_status');
        });

        self::assertFalse($this->sqliteIndexExists($conn, 'idx_items_status'));
    }

    public function test_add_index_helper_throws_when_the_ddl_fails(): void
    {
        $conn = $this->sqliteConnection();
        $schema = $conn->getSchemaBuilder();
        $this->createItemsTable($conn);

        $schema->addIndex([['table' => 'items', 'column' => 'status', 'name' => 'idx_items_status']]);

        // Before, the failure was logged and the migration carried on without the index.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Failed to add index');
        $schema->addIndex([['table' => 'items', 'column' => 'status', 'name' => 'idx_items_status']]);
    }

    public function test_add_foreign_key_helper_creates_the_constraint(): void
    {
        $conn = $this->sqliteConnection();
        $schema = $conn->getSchemaBuilder();
        $this->createItemsTable($conn);
        $schema->createTable('item_notes', function ($table): void {
            $table->bigInteger('id')->primary()->autoIncrement();
            $table->bigInteger('item_id');
        });

        // On SQLite this was a silent no-op: the alter builder never ran the DDL.
        $schema->addForeignKey([['table' => 'item_notes', 'column' => 'item_id', 'references' => 'id', 'on' => 'items']]);

        $keys = $conn->getPDO()->query('PRAGMA foreign_key_list(item_notes)')->fetchAll(\PDO::FETCH_ASSOC);
        self::assertCount(1, $keys);
        self::assertSame('items', $keys[0]['table']);
    }

    public function test_add_foreign_key_helper_throws_when_the_ddl_fails(): void
    {
        $conn = $this->sqliteConnection();
        $schema = $conn->getSchemaBuilder();
        $this->createItemsTable($conn);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Failed to add foreign key');
        $schema->addForeignKey([
            ['table' => 'no_such_table', 'column' => 'item_id', 'references' => 'id', 'on' => 'items'],
        ]);
    }

    public function test_schema_builder_drop_index_helper_drops_existing_index(): void
    {
        $conn = $this->sqliteConnection();
        $schema = $conn->getSchemaBuilder();

        $this->createItemsTable($conn);
        $schema->alterTable('items', function ($table): void {
            $table->index('status', 'idx_items_status');
        });
        self::assertTrue($this->sqliteIndexExists($conn, 'idx_items_status'));

        self::assertTrue($schema->dropIndex('items', 'idx_items_status'));

        self::assertFalse($this->sqliteIndexExists($conn, 'idx_items_status'));
    }

    public function test_schema_builder_drop_index_helper_does_not_poison_later_operations_when_index_is_missing(): void
    {
        $conn = $this->sqliteConnection();
        $schema = $conn->getSchemaBuilder();

        $this->createItemsTable($conn);

        // IF EXISTS semantics (1.79.1): dropping a missing index is a successful no-op — the
        // statement can no longer error and poison a wrapping migration transaction.
        self::assertTrue($schema->dropIndex('items', 'idx_items_status'));

        $schema->alterTable('items', function ($table): void {
            $table->index('status', 'idx_items_status');
        });

        self::assertTrue($this->sqliteIndexExists($conn, 'idx_items_status'));
    }

    private function sqliteConnection(): Connection
    {
        $this->dbPath = tempnam(sys_get_temp_dir(), 'schema-index-');
        self::assertIsString($this->dbPath);

        return new Connection([
            'engine' => 'sqlite',
            'sqlite' => ['primary' => $this->dbPath],
            'pooling' => ['enabled' => false],
        ]);
    }

    private function createItemsTable(Connection $conn): void
    {
        $conn->getSchemaBuilder()->createTable('items', function ($table): void {
            $table->bigInteger('id')->primary()->autoIncrement();
            $table->string('status', 20);
        });
    }

    private function sqliteIndexExists(Connection $conn, string $indexName): bool
    {
        $stmt = $conn->getPDO()->prepare(
            'SELECT COUNT(*) FROM sqlite_master WHERE type = "index" AND name = ?'
        );
        $stmt->execute([$indexName]);

        return (int) $stmt->fetchColumn() === 1;
    }
}
