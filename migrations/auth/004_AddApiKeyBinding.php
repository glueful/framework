<?php

declare(strict_types=1);

namespace Glueful\Migrations;

use Glueful\Database\Migrations\MigrationInterface;
use Glueful\Database\Schema\Interfaces\SchemaBuilderInterface;
use Glueful\Database\Schema\Interfaces\TableBuilderInterface;

/**
 * Bound API keys: `api_keys.binding_type` / `binding_id`, the opaque owner a key is confined to
 * (see Glueful\Bindings). Both null (every existing key) means unbound, and the key acts exactly
 * as before; both set means the key only works inside that binding.
 *
 * Nullable, no backfill. Every step is guarded, so a re-run converges. The index has no portable
 * existence check, so up() drops any index of that name before creating it.
 */
class AddApiKeyBinding implements MigrationInterface
{
    private const INDEX = 'idx_api_keys_binding';

    public function up(SchemaBuilderInterface $schema): void
    {
        if (!$schema->hasColumn('api_keys', 'binding_type')) {
            $schema->alterTable('api_keys', static function (TableBuilderInterface $t): void {
                $t->string('binding_type', 32)->nullable();
            });
        }
        if (!$schema->hasColumn('api_keys', 'binding_id')) {
            $schema->alterTable('api_keys', static function (TableBuilderInterface $t): void {
                $t->string('binding_id', 64)->nullable();
            });
        }

        $schema->dropIndex('api_keys', self::INDEX);
        $schema->alterTable('api_keys', static function (TableBuilderInterface $t): void {
            $t->index(['binding_type', 'binding_id'], self::INDEX);
        });
    }

    /** Drops the index first (it covers both columns), then the columns. */
    public function down(SchemaBuilderInterface $schema): void
    {
        if (!$schema->hasTable('api_keys')) {
            return;
        }

        $schema->dropIndex('api_keys', self::INDEX);

        foreach (['binding_id', 'binding_type'] as $column) {
            if ($schema->hasColumn('api_keys', $column)) {
                $schema->alterTable('api_keys', static function (TableBuilderInterface $t) use ($column): void {
                    $t->dropColumn($column);
                });
            }
        }
    }

    public function getDescription(): string
    {
        return 'Adds api_keys.binding_type / binding_id (nullable; unbound keys unchanged) with a lookup index.';
    }
}
