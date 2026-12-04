<?php

declare(strict_types=1);

namespace Glueful\Database\Query;

use Glueful\Database\Driver\DatabaseDriver;

/**
 * The ON clause of one JOIN, built by the closure form of `join()`.
 *
 * Column-to-column conditions use on()/orOn(); conditions against a value use where()/orWhere()
 * (the value is bound, never interpolated) and the null checks. Every condition belongs to the
 * ON clause, so on a LEFT JOIN a row that fails one keeps the primary row and leaves the joined
 * columns NULL, where the same check in WHERE would drop the row:
 *
 * ```php
 * $db->table('sales s')
 *     ->leftJoin('member_profiles p', function (JoinConditions $join) {
 *         $join->on('p.member_id', '=', 's.cashier_id')->whereNull('p.deleted_at');
 *     })
 *     ->get();
 * ```
 */
final class JoinConditions
{
    /** @var list<array{boolean: string, sql: string}> */
    private array $conditions = [];

    /** @var list<mixed> */
    private array $bindings = [];

    public function __construct(private readonly DatabaseDriver $driver)
    {
    }

    /** Match a column against another column. */
    public function on(string $first, string $operator, string $second): self
    {
        return $this->addColumnCondition('AND', $first, $operator, $second);
    }

    /** OR-match a column against another column. */
    public function orOn(string $first, string $operator, string $second): self
    {
        return $this->addColumnCondition('OR', $first, $operator, $second);
    }

    /** Match a column against a bound value. */
    public function where(string $column, string $operator, mixed $value): self
    {
        return $this->addValueCondition('AND', $column, $operator, $value);
    }

    /** OR-match a column against a bound value. */
    public function orWhere(string $column, string $operator, mixed $value): self
    {
        return $this->addValueCondition('OR', $column, $operator, $value);
    }

    public function whereNull(string $column): self
    {
        return $this->add('AND', $this->wrap($column) . ' IS NULL');
    }

    public function orWhereNull(string $column): self
    {
        return $this->add('OR', $this->wrap($column) . ' IS NULL');
    }

    public function whereNotNull(string $column): self
    {
        return $this->add('AND', $this->wrap($column) . ' IS NOT NULL');
    }

    public function orWhereNotNull(string $column): self
    {
        return $this->add('OR', $this->wrap($column) . ' IS NOT NULL');
    }

    public function isEmpty(): bool
    {
        return $this->conditions === [];
    }

    /** The conditions joined with AND/OR, without the ON keyword. */
    public function toSql(): string
    {
        $sql = '';
        foreach ($this->conditions as $index => $condition) {
            $sql .= $index === 0 ? $condition['sql'] : " {$condition['boolean']} {$condition['sql']}";
        }

        return $sql;
    }

    /** @return list<mixed> */
    public function getBindings(): array
    {
        return $this->bindings;
    }

    private function addColumnCondition(string $boolean, string $first, string $operator, string $second): self
    {
        $operator = SqlOperators::assertOperator($operator);

        return $this->add($boolean, "{$this->wrap($first)} {$operator} {$this->wrap($second)}");
    }

    private function addValueCondition(string $boolean, string $column, string $operator, mixed $value): self
    {
        $operator = SqlOperators::assertOperator($operator, SqlOperators::COMPARISON_AND_LIKE);
        if ($value === null) {
            throw new \InvalidArgumentException('Use whereNull()/whereNotNull() to compare a join column with NULL.');
        }
        $this->bindings[] = $value;

        return $this->add($boolean, "{$this->wrap($column)} {$operator} ?");
    }

    private function add(string $boolean, string $sql): self
    {
        $this->conditions[] = ['boolean' => $boolean, 'sql' => $sql];

        return $this;
    }

    private function wrap(string $column): string
    {
        if (str_contains($column, '.')) {
            [$table, $name] = explode('.', $column, 2);

            return $this->driver->wrapIdentifier($table) . '.' . $this->driver->wrapIdentifier($name);
        }

        return $this->driver->wrapIdentifier($column);
    }
}
