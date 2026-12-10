<?php

declare(strict_types=1);

namespace Glueful\Database\Features;

use Glueful\Database\Features\Interfaces\SoftDeleteHandlerInterface;
use Glueful\Database\Query\Interfaces\WhereClauseInterface;
use Glueful\Database\Query\Interfaces\UpdateBuilderInterface;
use Glueful\Database\Driver\DatabaseDriver;
use PDO;

/**
 * Handles soft delete functionality for database queries
 *
 * This component manages the application of soft delete filters to queries,
 * performs soft delete operations, and handles restoration of soft-deleted records.
 */
class SoftDeleteHandler implements SoftDeleteHandlerInterface
{
    private bool $enabled = true;
    private bool $withTrashed = false;
    private bool $onlyTrashed = false;
    private string $deletedAtColumn = 'deleted_at';

    /**
     * @param string $cacheNamespace Per-connection key prefix for the column-existence
     *   cache. The cache is process-static (so it survives across the short-lived handler
     *   instances created per query), so it MUST be namespaced by the owning connection --
     *   otherwise two connections to different databases that share a table name poison each
     *   other's soft-vs-hard-delete decision. Defaults to '' for standalone construction.
     */
    public function __construct(
        private PDO $pdo,
        private DatabaseDriver $driver,
        private UpdateBuilderInterface $updateBuilder,
        private string $cacheNamespace = ''
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
    }

    /**
     * {@inheritdoc}
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function appliesTo(string $table): bool
    {
        return $this->enabled && $this->tableHasDeletedAtColumn($table);
    }

    /**
     * {@inheritdoc}
     */
    public function withTrashed(): void
    {
        $this->withTrashed = true;
        $this->onlyTrashed = false;
    }

    /**
     * {@inheritdoc}
     */
    public function onlyTrashed(): void
    {
        $this->onlyTrashed = true;
        $this->withTrashed = false;
    }

    /**
     * {@inheritdoc}
     */
    public function applyToWhereClause(WhereClauseInterface $whereClause, ?string $table = null): void
    {
        if (!$this->enabled) {
            return;
        }

        // An aliased table reference ("users u" / "users as u") names the real table for the
        // column check and the alias for the predicate. Qualifying the predicate keeps a join
        // with another table that also has deleted_at from being ambiguous.
        $column = $this->deletedAtColumn;
        if ($table !== null) {
            [$realTable, $qualifier] = self::splitTableReference($table);
            if (!$this->tableHasDeletedAtColumn($realTable)) {
                return;
            }
            if ($qualifier !== null) {
                $column = $qualifier . '.' . $this->deletedAtColumn;
            }
        }

        if ($this->onlyTrashed) {
            // Only show soft-deleted records
            $whereClause->whereNotNull($column);
        } elseif (!$this->withTrashed) {
            // Exclude soft-deleted records (default behavior)
            $whereClause->whereNull($column);
        }
        // If withTrashed is true, don't add any filter (show all records)
    }

    /**
     * {@inheritdoc}
     */
    public function softDelete(string $table, array $conditions, string $deletedAtColumn = 'deleted_at'): int
    {
        if (!$this->enabled) {
            throw new \RuntimeException('Soft delete is not enabled');
        }

        $data = [
            $deletedAtColumn => date('Y-m-d H:i:s')
        ];

        // Add condition to only update non-deleted records
        $conditions[$deletedAtColumn] = null;

        return $this->updateBuilder->update($table, $data, $conditions);
    }

    /**
     * {@inheritdoc}
     */
    public function restore(string $table, array $conditions, string $deletedAtColumn = 'deleted_at'): int
    {
        if (!$this->enabled) {
            throw new \RuntimeException('Soft delete is not enabled');
        }

        $data = [
            $deletedAtColumn => null
        ];

        // Ensure we're only restoring soft-deleted records
        // Since UpdateBuilder only accepts 3 params, we need to modify conditions
        $restoreConditions = $conditions;

        // Only restore records that are actually soft-deleted
        // We check if deleted_at is already in conditions to avoid overwriting
        if (!array_key_exists($deletedAtColumn, $restoreConditions)) {
            // We can't use IS NOT NULL in a simple array condition
            // This would need to be handled by the WhereClause in the QueryBuilder
            // For now, we'll document this limitation
        }

        return $this->updateBuilder->update($table, $data, $restoreConditions);
    }

    /**
     * {@inheritdoc}
     */
    public function getDeletedAtColumn(): string
    {
        return $this->deletedAtColumn;
    }

    /**
     * {@inheritdoc}
     */
    public function setDeletedAtColumn(string $column): void
    {
        $this->deletedAtColumn = $column;
    }

    /**
     * Reset the soft delete state
     */
    public function reset(): void
    {
        $this->withTrashed = false;
        $this->onlyTrashed = false;
    }

    /**
     * Check if the handler is including trashed records
     */
    public function isWithTrashed(): bool
    {
        return $this->withTrashed;
    }

    /**
     * Check if the handler is only showing trashed records
     */
    public function isOnlyTrashed(): bool
    {
        return $this->onlyTrashed;
    }

    /**
     * Force delete records (permanent deletion)
     *
     * @param  string $table      The table to delete from
     * @param  array  $conditions The WHERE conditions
     * @return int Number of deleted rows
     */
    /**
     * @param array<string, mixed> $conditions
     */
    public function forceDelete(string $table, array $conditions): int
    {
        $sql = "DELETE FROM {$this->driver->wrapIdentifier($table)}";
        $bindings = [];

        if (count($conditions) > 0) {
            $whereClause = $this->buildWhereClause($conditions, $bindings);
            $sql .= " WHERE $whereClause";
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($bindings);

        return $stmt->rowCount();
    }

    /**
     * Split a table reference into the real table name and the name to qualify columns with.
     * "users" gives ['users', 'users'], "users u" and "users as u" give ['users', 'u']. A
     * schema-qualified name without an alias ("public.users") or anything that is not a plain
     * `table [as] alias` reference gives a null qualifier, leaving the column unqualified.
     *
     * @return array{0: string, 1: ?string}
     */
    private static function splitTableReference(string $table): array
    {
        $reference = trim($table);
        if (preg_match('/^([A-Za-z_][\w.]*)(?:\s+(?:as\s+)?([A-Za-z_]\w*))?$/i', $reference, $m) !== 1) {
            return [$reference, null];
        }
        $realTable = $m[1];
        $alias = $m[2] ?? '';
        if ($alias !== '') {
            return [$realTable, $alias];
        }

        return [$realTable, str_contains($realTable, '.') ? null : $realTable];
    }

    /**
     * Check if a table has the deleted_at column
     */
    private function tableHasDeletedAtColumn(string $table): bool
    {
        try {
            // Cache the column check to avoid repeated queries. The cache is static so
            // it survives the per-query handler instances, so it is keyed by the owning
            // connection's namespace (+ table + column) to prevent cross-connection /
            // cross-database poisoning of the soft-vs-hard-delete decision.
            static $columnCache = [];

            $cacheKey = $this->cacheNamespace . "\0" . $table . "\0" . $this->deletedAtColumn;

            if (isset($columnCache[$cacheKey])) {
                return $columnCache[$cacheKey];
            }

            // Use database information schema to check if column exists
            $driverName = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);

            switch ($driverName) {
                case 'mysql':
                    $sql = "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS 
                           WHERE table_name = ? AND column_name = ? AND table_schema = DATABASE()";
                    $params = [$table, $this->deletedAtColumn];
                    break;

                case 'pgsql':
                    // Resolve the table exactly as the query will: the same quoted identifier
                    // (case kept, schema qualifier honoured) through the connection's
                    // search_path. information_schema matched the bare name in any schema, so a
                    // same-named table elsewhere decided for this one and a qualified name never
                    // matched; it was also about 6x slower. to_regclass() is NULL for a table
                    // that doesn't exist. The answer is cached per connection, so a
                    // search_path changed mid-connection is not seen.
                    $sql = "SELECT COUNT(*) FROM pg_attribute "
                        . "WHERE attrelid = to_regclass(?) AND attname = ? AND NOT attisdropped";
                    $params = [$this->driver->wrapIdentifier($table), $this->deletedAtColumn];
                    break;

                case 'sqlite':
                    // SQLite: Use PRAGMA table_info to get column information
                    $sql = "PRAGMA table_info(" . $this->driver->wrapIdentifier($table) . ")";
                    $stmt = $this->pdo->prepare($sql);
                    $stmt->execute();
                    $columns = $stmt->fetchAll(\PDO::FETCH_ASSOC);

                    foreach ($columns as $column) {
                        if ($column['name'] === $this->deletedAtColumn) {
                            $columnCache[$cacheKey] = true;
                            return true;
                        }
                    }
                    $columnCache[$cacheKey] = false;
                    return false;

                default:
                    // Fallback to the original method for unknown drivers
                    $sql = "SELECT 1 FROM " . $this->driver->wrapIdentifier($table) .
                       " WHERE " . $this->driver->wrapIdentifier($this->deletedAtColumn) . " IS NULL LIMIT 0";
                    $stmt = $this->pdo->prepare($sql);
                    $stmt->execute();
                    $columnCache[$cacheKey] = true;
                    return true;
            }

            // For MySQL and PostgreSQL
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $count = $stmt->fetchColumn();
            $hasColumn = $count > 0;
            $columnCache[$cacheKey] = $hasColumn;
            return $hasColumn;
        } catch (\PDOException) {
            // If query fails, assume column doesn't exist
            $columnCache[$cacheKey] = false;
            return false;
        }
    }

    /**
     * Build WHERE clause from conditions
     * @param array<string, mixed> $conditions
     * @param array<mixed> $bindings
     */
    private function buildWhereClause(array $conditions, array &$bindings): string
    {
        $clauses = [];

        foreach ($conditions as $column => $value) {
            $wrappedColumn = $this->driver->wrapIdentifier($column);

            if ($value === null) {
                $clauses[] = "$wrappedColumn IS NULL";
            } else {
                $clauses[] = "$wrappedColumn = ?";
                $bindings[] = $value;
            }
        }

        return implode(' AND ', $clauses);
    }
}
