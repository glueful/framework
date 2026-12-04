<?php

declare(strict_types=1);

namespace Glueful\Database\Query;

use Glueful\Database\Driver\DatabaseDriver;
use Glueful\Database\Query\Interfaces\JoinClauseInterface;

/**
 * JoinClause
 *
 * Handles JOIN clause construction and management.
 * Extracted from the monolithic QueryBuilder to follow
 * Single Responsibility Principle.
 */
class JoinClause implements JoinClauseInterface
{
    /**
     * A join is either a single column comparison (first/operator/second) or a closure-built
     * ON clause (conditions).
     *
     * @var array<array{
     *   type: string,
     *   table: string,
     *   first?: string,
     *   operator?: string,
     *   second?: string,
     *   conditions?: JoinConditions
     * }>
     */
    protected array $joins = [];
    protected DatabaseDriver $driver;

    public function __construct(DatabaseDriver $driver)
    {
        $this->driver = $driver;
    }

    /**
     * Add INNER JOIN
     */
    public function inner(string $table, string $first, string $operator, string $second): void
    {
        $this->addJoin('INNER', $table, $first, $operator, $second);
    }

    /**
     * Add LEFT JOIN
     */
    public function left(string $table, string $first, string $operator, string $second): void
    {
        $this->addJoin('LEFT', $table, $first, $operator, $second);
    }

    /**
     * Add RIGHT JOIN
     */
    public function right(string $table, string $first, string $operator, string $second): void
    {
        $this->addJoin('RIGHT', $table, $first, $operator, $second);
    }

    /**
     * Add FULL OUTER JOIN
     */
    public function fullOuter(string $table, string $first, string $operator, string $second): void
    {
        $this->addJoin('FULL OUTER', $table, $first, $operator, $second);
    }

    /**
     * Add custom JOIN with specified type
     */
    public function custom(string $type, string $table, string $first, string $operator, string $second): void
    {
        $this->addJoin(strtoupper($type), $table, $first, $operator, $second);
    }

    /**
     * Build all JOIN clauses as SQL
     */
    public function toSql(): string
    {
        if (count($this->joins) === 0) {
            return '';
        }

        return ' ' . implode(' ', array_map([$this, 'buildJoinClause'], $this->joins));
    }

    /**
     * Get all join data
     */
    public function getJoins(): array
    {
        return $this->joins;
    }

    /**
     * Check if there are any joins
     */
    public function hasJoins(): bool
    {
        return count($this->joins) > 0;
    }

    /**
     * Reset all joins
     */
    public function reset(): void
    {
        $this->joins = [];
    }

    /**
     * Add a join clause
     */
    public function add(string $table, string $first, string $operator, string $second, string $type = 'INNER'): void
    {
        $this->addJoin(strtoupper($type), $table, $first, $operator, $second);
    }

    /**
     * A fresh, empty ON clause for the closure form of join().
     */
    public function newConditions(): JoinConditions
    {
        return new JoinConditions($this->driver);
    }

    /**
     * Add a join whose ON clause was built with JoinConditions.
     */
    public function addWithConditions(string $table, JoinConditions $conditions, string $type = 'INNER'): void
    {
        if ($conditions->isEmpty()) {
            throw new \InvalidArgumentException("The join on '{$table}' has no ON conditions.");
        }

        $this->joins[] = [
            'type' => SqlOperators::assertJoinType(strtoupper($type)),
            'table' => $table,
            'conditions' => $conditions,
        ];
    }

    /**
     * Get parameter bindings for joins, in join order
     *
     * @return list<mixed>
     */
    public function getBindings(): array
    {
        $bindings = [];
        foreach ($this->joins as $join) {
            if (isset($join['conditions'])) {
                $bindings = array_merge($bindings, $join['conditions']->getBindings());
            }
        }

        return $bindings;
    }

    /**
     * Add a join to the collection
     */
    protected function addJoin(string $type, string $table, string $first, string $operator, string $second): void
    {
        // Type and operator are interpolated raw into the JOIN SQL (not bound), so they
        // must come from a fixed allow-list -- never arbitrary request input.
        $this->joins[] = [
            'type' => SqlOperators::assertJoinType($type),
            'table' => $table,
            'first' => $first,
            'operator' => SqlOperators::assertOperator($operator),
            'second' => $second
        ];
    }

    /**
     * Build a single JOIN clause
     *
     * @param array{
     *   type: string,
     *   table: string,
     *   first?: string,
     *   operator?: string,
     *   second?: string,
     *   conditions?: JoinConditions
     * } $join
     */
    protected function buildJoinClause(array $join): string
    {
        $type = $join['type'];
        $table = $this->driver->wrapIdentifier($join['table']);
        if (isset($join['conditions'])) {
            return "{$type} JOIN {$table} ON {$join['conditions']->toSql()}";
        }
        $first = $this->formatJoinColumn($join['first'] ?? '');
        $operator = $join['operator'] ?? '=';
        $second = $this->formatJoinColumn($join['second'] ?? '');

        return "{$type} JOIN {$table} ON {$first} {$operator} {$second}";
    }

    /**
     * Format column name in JOIN condition
     */
    protected function formatJoinColumn(string $column): string
    {
        if (strpos($column, '.') !== false) {
            [$table, $col] = explode('.', $column, 2);
            return $this->driver->wrapIdentifier($table) . '.' . $this->driver->wrapIdentifier($col);
        }

        return $this->driver->wrapIdentifier($column);
    }
}
