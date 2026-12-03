<?php

declare(strict_types=1);

namespace Glueful\Tests\Integration\Database\Migrations;

use Glueful\Database\Connection;
use Glueful\Database\Migrations\MigrationInterface;
use Glueful\Migrations\AddApiKeyBinding;
use Glueful\Migrations\CreateApiKeysTable;
use Glueful\Migrations\Webhooks\AddWebhookSubscriptionBinding;
use Glueful\Migrations\Webhooks\CreateWebhookTables;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The two additive binding migrations (auth/004, webhooks/002): nullable binding_type /
 * binding_id plus a (binding_type, binding_id) index, over the published create migrations.
 * up() converges on a re-run, existing rows stay unbound, and down() removes exactly what up() added.
 */
final class BindingColumnsMigrationTest extends TestCase
{
    private ?string $dbPath = null;

    protected function tearDown(): void
    {
        if ($this->dbPath !== null && is_file($this->dbPath)) {
            @unlink($this->dbPath);
        }
    }

    /** @return iterable<string, array{0: string, 1: string}> table, index */
    public static function tables(): iterable
    {
        yield 'api_keys' => ['api_keys', 'idx_api_keys_binding'];
        yield 'webhook_subscriptions' => ['webhook_subscriptions', 'idx_webhook_subscriptions_binding'];
    }

    #[DataProvider('tables')]
    public function testUpAddsNullableColumnsAndTheIndexAndIsIdempotent(string $table, string $index): void
    {
        $conn = $this->connection();
        $schema = $conn->getSchemaBuilder();
        [$create, $add] = $this->migrations($table);
        $create->up($schema);
        $this->insertUnboundRow($conn, $table);

        $add->up($schema);
        $add->up($schema); // a re-run converges

        self::assertTrue($schema->hasColumn($table, 'binding_type'));
        self::assertTrue($schema->hasColumn($table, 'binding_id'));
        self::assertTrue($this->indexExists($conn, $index));

        $row = $conn->getPDO()->query("SELECT binding_type, binding_id FROM {$table}")->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(['binding_type' => null, 'binding_id' => null], $row, 'existing rows stay unbound');
    }

    #[DataProvider('tables')]
    public function testDownRemovesTheColumnsAndIndexAndKeepsTheRows(string $table, string $index): void
    {
        $conn = $this->connection();
        $schema = $conn->getSchemaBuilder();
        [$create, $add] = $this->migrations($table);
        $create->up($schema);
        $add->up($schema);
        $this->insertUnboundRow($conn, $table);

        $add->down($schema);

        self::assertFalse($schema->hasColumn($table, 'binding_type'));
        self::assertFalse($schema->hasColumn($table, 'binding_id'));
        self::assertFalse($this->indexExists($conn, $index));
        self::assertSame(1, (int) $conn->table($table)->count());

        $add->down($schema); // safe to repeat
        $add->up($schema);   // and to re-apply
        self::assertTrue($schema->hasColumn($table, 'binding_type'));
    }

    /** @return array{0: MigrationInterface, 1: MigrationInterface} */
    private function migrations(string $table): array
    {
        $root = dirname(__DIR__, 4);
        if ($table === 'api_keys') {
            require_once $root . '/migrations/auth/003_CreateApiKeysTable.php';
            require_once $root . '/migrations/auth/004_AddApiKeyBinding.php';

            return [new CreateApiKeysTable(), new AddApiKeyBinding()];
        }
        require_once $root . '/migrations/webhooks/001_CreateWebhookTables.php';
        require_once $root . '/migrations/webhooks/002_AddWebhookSubscriptionBinding.php';

        return [new CreateWebhookTables(), new AddWebhookSubscriptionBinding()];
    }

    private function insertUnboundRow(Connection $conn, string $table): void
    {
        $row = $table === 'api_keys'
            ? ['uuid' => 'k1', 'user_uuid' => 'u1', 'name' => 'n', 'key_prefix' => 'p', 'key_hash' => 'h']
            : ['uuid' => 's1', 'url' => 'https://x.example', 'events' => '[]', 'secret' => 's'];
        $conn->table($table)->insert($row);
    }

    private function connection(): Connection
    {
        $this->dbPath = tempnam(sys_get_temp_dir(), 'binding-mig-');
        self::assertIsString($this->dbPath);

        return new Connection([
            'engine' => 'sqlite',
            'sqlite' => ['primary' => $this->dbPath],
            'pooling' => ['enabled' => false],
        ]);
    }

    private function indexExists(Connection $conn, string $name): bool
    {
        $stmt = $conn->getPDO()->prepare('SELECT COUNT(*) FROM sqlite_master WHERE type = "index" AND name = ?');
        $stmt->execute([$name]);

        return (int) $stmt->fetchColumn() === 1;
    }
}
