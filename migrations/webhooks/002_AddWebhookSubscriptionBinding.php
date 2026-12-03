<?php

declare(strict_types=1);

namespace Glueful\Migrations\Webhooks;

use Glueful\Database\Migrations\MigrationInterface;
use Glueful\Database\Schema\Interfaces\SchemaBuilderInterface;
use Glueful\Database\Schema\Interfaces\TableBuilderInterface;

/**
 * Bound webhook subscriptions: `webhook_subscriptions.binding_type` / `binding_id`, the opaque
 * owner whose events a subscription receives (see Glueful\Bindings). Both null (every existing
 * subscription) means unbound: it keeps receiving every event, as before. A binding is set at
 * creation and never changes, so deliveries need no binding column.
 *
 * Nullable, no backfill. Every step is guarded, so a re-run converges. The index has no portable
 * existence check, so up() drops any index of that name before creating it.
 */
class AddWebhookSubscriptionBinding implements MigrationInterface
{
    private const TABLE = 'webhook_subscriptions';
    private const INDEX = 'idx_webhook_subscriptions_binding';

    public function up(SchemaBuilderInterface $schema): void
    {
        if (!$schema->hasColumn(self::TABLE, 'binding_type')) {
            $schema->alterTable(self::TABLE, static function (TableBuilderInterface $t): void {
                $t->string('binding_type', 32)->nullable();
            });
        }
        if (!$schema->hasColumn(self::TABLE, 'binding_id')) {
            $schema->alterTable(self::TABLE, static function (TableBuilderInterface $t): void {
                $t->string('binding_id', 64)->nullable();
            });
        }

        $schema->dropIndex(self::TABLE, self::INDEX);
        $schema->alterTable(self::TABLE, static function (TableBuilderInterface $t): void {
            $t->index(['binding_type', 'binding_id'], self::INDEX);
        });
    }

    /** Drops the index first (it covers both columns), then the columns. */
    public function down(SchemaBuilderInterface $schema): void
    {
        if (!$schema->hasTable(self::TABLE)) {
            return;
        }

        $schema->dropIndex(self::TABLE, self::INDEX);

        foreach (['binding_id', 'binding_type'] as $column) {
            if ($schema->hasColumn(self::TABLE, $column)) {
                $schema->alterTable(self::TABLE, static function (TableBuilderInterface $t) use ($column): void {
                    $t->dropColumn($column);
                });
            }
        }
    }

    public function getDescription(): string
    {
        return 'Adds webhook_subscriptions.binding_type / binding_id (nullable; unbound subscriptions '
            . 'unchanged) with a lookup index.';
    }
}
