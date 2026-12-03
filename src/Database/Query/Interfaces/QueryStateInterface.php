<?php

declare(strict_types=1);

namespace Glueful\Database\Query\Interfaces;

/**
 * QueryState Interface
 *
 * Defines the contract for managing query builder state.
 * This interface ensures consistent state management across
 * different query builder implementations.
 */
interface QueryStateInterface
{
    /**
     * Set the primary table for the query
     */
    public function setTable(string $table): void;

    /**
     * Get the current table name
     */
    public function getTable(): ?string;

    /**
     * Get the table name or throw exception if not set
     *
     * @throws \InvalidArgumentException When no table is set
     */
    public function getTableOrFail(): string;

    /**
     * Set columns to select
     *
     * @param array<string|\Glueful\Database\RawExpression> $columns
     */
    public function setSelectColumns(array $columns): void;

    /**
     * Get select columns
     *
     * @return array<string|\Glueful\Database\RawExpression>
     */
    public function getSelectColumns(): array;

    /**
     * Append bindings for raw SELECT expressions
     *
     * @param array<mixed> $bindings
     */
    public function appendSelectRawBindings(array $bindings): void;

    /**
     * Get bindings for raw SELECT expressions
     *
     * @return array<mixed>
     */
    public function getSelectRawBindings(): array;

    /**
     * Clear bindings for raw SELECT expressions
     */
    public function clearSelectRawBindings(): void;

    /**
     * Set distinct flag
     */
    public function setDistinct(bool $distinct = true): void;

    /**
     * Check if query should be distinct
     */
    public function isDistinct(): bool;

    /**
     * Add join information
     *
     * @param array<string, mixed> $joinData
     */
    public function addJoin(array $joinData): void;

    /**
     * Get all joins
     *
     * @return array<array<string, mixed>>
     */
    public function getJoins(): array;

    /**
     * Set limit
     */
    public function setLimit(?int $limit): void;

    /**
     * Get limit
     */
    public function getLimit(): ?int;

    /**
     * Set offset
     */
    public function setOffset(?int $offset): void;

    /**
     * Get offset
     */
    public function getOffset(): ?int;

    /**
     * Set the row lock the SELECT takes (a RowLock::UPDATE / RowLock::SHARE mode, or null for none)
     *
     * @param 'update'|'share'|null $mode
     */
    public function setLock(?string $mode): void;

    /**
     * Get the row lock mode, or null for a plain read
     *
     * @return 'update'|'share'|null
     */
    public function getLock(): ?string;

    /**
     * Set GROUP BY columns
     *
     * @param array<string> $columns
     */
    public function setGroupBy(array $columns): void;

    /**
     * Get GROUP BY columns
     *
     * @return array<string>
     */
    public function getGroupBy(): array;

    /**
     * Set ORDER BY clauses
     *
     * @param array<array{column: string, direction: string}> $orderBy
     */
    public function setOrderBy(array $orderBy): void;

    /**
     * Get ORDER BY clauses
     *
     * @return array<array{column: string, direction: string}>
     */
    public function getOrderBy(): array;

    /**
     * Reset all state
     */
    public function reset(): void;

    /**
     * Clone the current state
     */
    public function clone(): QueryStateInterface;
}
