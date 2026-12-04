<?php

declare(strict_types=1);

namespace Glueful\Database;

use Closure;
use Glueful\Database\Query\Interfaces\QueryBuilderInterface;
use Glueful\Database\Query\Interfaces\QueryStateInterface;
use Glueful\Database\Query\Interfaces\WhereClauseInterface;
use Glueful\Database\Query\Interfaces\SelectBuilderInterface;
use Glueful\Database\Query\Interfaces\InsertBuilderInterface;
use Glueful\Database\Query\Interfaces\UpdateBuilderInterface;
use Glueful\Database\Query\Interfaces\DeleteBuilderInterface;
use Glueful\Database\Query\Interfaces\JoinClauseInterface;
use Glueful\Database\Query\Interfaces\QueryModifiersInterface;
use Glueful\Database\Transaction\Interfaces\TransactionManagerInterface;
use Glueful\Database\Execution\Interfaces\QueryExecutorInterface;
use Glueful\Database\Execution\Interfaces\ResultProcessorInterface;
use Glueful\Database\Features\Interfaces\PaginationBuilderInterface;
use Glueful\Database\Features\Interfaces\SoftDeleteHandlerInterface;
use Glueful\Database\Features\Interfaces\QueryValidatorInterface;
use Glueful\Database\Features\Interfaces\QueryPurposeInterface;
use Glueful\Database\Query\RowLock;
use Glueful\Database\RawExpression;

/**
 * Modular QueryBuilder - Orchestrator Pattern
 *
 * This is the main QueryBuilder that coordinates all modular components
 * to provide a fluent interface while maintaining enterprise-level features.
 *
 * Replaces the monolithic 2,184-line QueryBuilder with a lightweight
 * orchestrator that delegates to focused components.
 */
class QueryBuilder implements QueryBuilderInterface
{
    private bool $cacheEnabled = false;
    private ?int $cacheTtl = null;
    /** @var array<int, string> */
    private array $cacheTags = [];
    private bool $debugEnabled = false;

    /**
     * Create a new QueryBuilder instance with all required dependencies
     *
     * The QueryBuilder is constructed with all necessary components through dependency injection,
     * enabling database-agnostic query building, execution, and result processing.
     *
     * @param QueryStateInterface         $state              Manages query state and metadata
     * @param WhereClauseInterface        $whereClause        Handles WHERE clause construction
     * @param SelectBuilderInterface      $selectBuilder      Builds SELECT queries and handles field selection
     * @param InsertBuilderInterface      $insertBuilder      Builds INSERT queries with data validation
     * @param UpdateBuilderInterface      $updateBuilder      Builds UPDATE queries with optimistic locking
     * @param DeleteBuilderInterface      $deleteBuilder      Builds DELETE queries with soft delete support
     * @param JoinClauseInterface         $joinClause         Handles table joins and relationship queries
     * @param QueryModifiersInterface     $queryModifiers     Manages ORDER BY, GROUP BY, HAVING, LIMIT
     * @param TransactionManagerInterface $transactionManager Handles database transactions and savepoints
     * @param QueryExecutorInterface      $queryExecutor      Executes queries and manages database connections
     * @param ResultProcessorInterface    $resultProcessor    Deprecated and unused (the executor fetches rows
     *                                                        itself); kept for BC, removed in the next major
     * @param PaginationBuilderInterface  $paginationBuilder  Handles query pagination and counting
     * @param SoftDeleteHandlerInterface  $softDeleteHandler  Manages soft delete functionality
     * @param QueryValidatorInterface     $queryValidator     Validates table names, fields, and SQL safety
     * @param QueryPurposeInterface       $queryPurpose       Tracks query purpose for logging and optimization
     */
    public function __construct(
        private QueryStateInterface $state,
        private WhereClauseInterface $whereClause,
        private SelectBuilderInterface $selectBuilder,
        private InsertBuilderInterface $insertBuilder,
        private UpdateBuilderInterface $updateBuilder,
        private DeleteBuilderInterface $deleteBuilder,
        private JoinClauseInterface $joinClause,
        private QueryModifiersInterface $queryModifiers,
        private TransactionManagerInterface $transactionManager,
        private QueryExecutorInterface $queryExecutor,
        // @phpstan-ignore property.onlyWritten (deprecated; stored only so clone() can forward it)
        private ResultProcessorInterface $resultProcessor,
        private PaginationBuilderInterface $paginationBuilder,
        private SoftDeleteHandlerInterface $softDeleteHandler,
        private QueryValidatorInterface $queryValidator,
        private QueryPurposeInterface $queryPurpose
    ) {
    }

    /**
     * Set the primary table for the query
     *
     * @param  string $table The name of the table to query
     * @return $this Returns this QueryBuilder instance for method chaining
     */
    public function from(string $table): static
    {
        $this->queryValidator->validateTableName($table);
        $this->state->setTable($table);
        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * @param array<string|RawExpression> $columns
     */
    public function select(array $columns = ['*']): static
    {
        $this->queryValidator->validateColumnNames($columns);
        $this->state->setSelectColumns($columns);
        // select() replaces the column list, dropping any prior selectRaw()
        // RawExpression — clear its bindings so they don't outlive their placeholder.
        $this->state->clearSelectRawBindings();
        return $this;
    }

    /**
     * Add a raw SELECT expression to the query, with optional parameter bindings.
     *
     * Use `?` placeholders in the expression and pass their values via $bindings;
     * they are bound positionally ahead of JOIN/WHERE/HAVING bindings.
     *
     * ⚠️ **SECURITY**: bindings protect dynamic *values* only — never identifiers,
     * operators, sort directions, function names, or SQL fragments. The expression
     * string itself is NOT escaped, so never interpolate user input into it; put
     * dynamic values in $bindings and allowlist anything that cannot be bound.
     *
     * ```php
     * // Safe: values bound via placeholders
     * $query->selectRaw('CASE WHEN age > ? THEN ? ELSE ? END AS band', [$limit, 'adult', 'minor']);
     *
     * // UNSAFE: user input concatenated into the expression
     * $query->selectRaw("CASE WHEN age > {$userInput} THEN 1 ELSE 0 END AS band");
     * ```
     *
     * @param  string      $expression Raw SQL expression to add to the SELECT clause
     * @param  array<mixed> $bindings  Values for `?` placeholders in $expression
     * @return static Returns this QueryBuilder instance for method chaining
     */
    public function selectRaw(string $expression, array $bindings = []): static
    {
        $columns = $this->state->getSelectColumns();

        // If the only column is the default '*', replace it with the raw expression
        // to avoid "SELECT *, COUNT(*)" which violates SQL standard GROUP BY rules
        // (all non-aggregated columns must appear in GROUP BY)
        if ($columns === ['*']) {
            $columns = [new RawExpression($expression)];
        } else {
            $columns[] = new RawExpression($expression);
        }

        $this->state->setSelectColumns($columns);

        if ($bindings !== []) {
            $this->state->appendSelectRawBindings($bindings);
        }

        return $this;
    }

    /**
     * Make the query SELECT DISTINCT
     *
     * @param  bool $distinct Whether to use DISTINCT (default: true)
     * @return $this Returns this QueryBuilder instance for method chaining
     */
    public function distinct(bool $distinct = true): static
    {
        $this->selectBuilder->setDistinct($distinct);
        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * @param string|array<string,mixed>|callable $column
     * @param mixed $operator
     * @param mixed $value
     */
    public function where($column, $operator = null, $value = null): static
    {
        if (is_array($column)) {
            foreach ($column as $key => $val) {
                $this->whereClause->add((string) $key, '=', $val);
            }
        } else {
            // Normalize 2-argument form: where('id', 5) => where('id', '=', 5)
            if (
                $value === null && !is_callable($column)
                && $operator !== null && !is_string($operator)
            ) {
                $value = $operator;
                $operator = '=';
            }
            // Pass parameters to whereClause (callables supported by implementation)
            $this->whereClause->add($column, $operator, $value);
        }
        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * @param string|array<string,mixed>|callable $column
     * @param mixed $operator
     * @param mixed $value
     */
    public function orWhere($column, $operator = null, $value = null): static
    {
        if (is_array($column)) {
            foreach ($column as $key => $val) {
                $this->whereClause->orWhere((string) $key, '=', $val);
            }
        } else {
            // Normalize 2-argument form: orWhere('id', 5) => orWhere('id', '=', 5)
            if (
                $value === null && !is_callable($column)
                && $operator !== null && !is_string($operator)
            ) {
                $value = $operator;
                $operator = '=';
            }
            $this->whereClause->orWhere($column, $operator, $value);
        }
        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $values
     */
    public function whereIn(string $column, array $values): static
    {
        $this->whereClause->whereIn($column, $values);
        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $values
     */
    public function whereNotIn(string $column, array $values): static
    {
        $this->whereClause->whereNotIn($column, $values);
        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function whereNull(string $column): static
    {
        $this->whereClause->whereNull($column);
        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function whereNotNull(string $column): static
    {
        $this->whereClause->whereNotNull($column);
        return $this;
    }

    /**
     * Add OR WHERE NULL condition
     */
    public function orWhereNull(string $column): static
    {
        $this->whereClause->orWhereNull($column);
        return $this;
    }

    /**
     * Add OR WHERE NOT NULL condition
     */
    public function orWhereNotNull(string $column): static
    {
        $this->whereClause->orWhereNotNull($column);
        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * @param mixed $min
     * @param mixed $max
     */
    public function whereBetween(string $column, mixed $min, mixed $max): static
    {
        $this->whereClause->whereBetween($column, $min, $max);
        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function whereLike(string $column, string $pattern): static
    {
        $this->whereClause->whereLike($column, $pattern);
        return $this;
    }

    /**
     * Case-insensitive substring match on every driver; `%` and `_` in the term are literal.
     */
    public function whereContains(string $column, string $text): static
    {
        $this->whereClause->whereContains($column, $text);
        return $this;
    }

    /** OR form of whereContains(). */
    public function orWhereContains(string $column, string $text): static
    {
        $this->whereClause->orWhereContains($column, $text);
        return $this;
    }

    /** Case-insensitive prefix match; the term is literal. */
    public function whereStartsWith(string $column, string $text): static
    {
        $this->whereClause->whereStartsWith($column, $text);
        return $this;
    }

    /** Case-insensitive suffix match; the term is literal. */
    public function whereEndsWith(string $column, string $text): static
    {
        $this->whereClause->whereEndsWith($column, $text);
        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $bindings
     */
    public function whereRaw(string $condition, array $bindings = []): static
    {
        $this->whereClause->whereRaw($condition, $bindings);
        return $this;
    }

    /**
     * Whether the query has any JOIN clauses
     */
    public function hasJoins(): bool
    {
        return $this->joinClause->hasJoins();
    }

    /**
     * Add raw WHERE condition joined with OR
     *
     * @param array<mixed> $bindings
     */
    public function orWhereRaw(string $condition, array $bindings = []): static
    {
        $this->whereClause->orWhereRaw($condition, $bindings);
        return $this;
    }

    /**
     * Add JSON contains WHERE condition (database-agnostic)
     *
     * Searches for a value within a JSON column using database-specific JSON functions.
     * The implementation varies by database engine:
     * - MySQL: Uses JSON_CONTAINS() function
     * - PostgreSQL: Uses @> (contains) operators
     * - SQLite: Uses JSON_EXTRACT() and LIKE operations
     *
     * **Usage examples:**
     * ```php
     * // Search for exact value in JSON array
     * $query->whereJsonContains('tags', 'php');
     *
     * // Search within nested JSON path
     * $query->whereJsonContains('metadata', 'active', '$.status');
     *
     * // Search for object in JSON array
     * $query->whereJsonContains('settings', '{"theme": "dark"}');
     * ```
     *
     * @param  string      $column      Name of the JSON column to search
     * @param  string      $searchValue Value to search for within the JSON
     * @param  string|null $path        Optional JSON path to search within (e.g., '$.address.city')
     * @return static Returns this QueryBuilder instance for method chaining
     * @throws \InvalidArgumentException If column name is invalid or path syntax is malformed
     * @throws \Glueful\Http\Exceptions\Domain\DatabaseException If JSON operations are not supported by database
     * @throws \RuntimeException If the JSON search query cannot be constructed
     */
    public function whereJsonContains(string $column, string $searchValue, ?string $path = null): static
    {
        $this->whereClause->whereJsonContains($column, $searchValue, $path);
        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function join(
        string $table,
        string|Closure $first,
        ?string $operator = null,
        ?string $second = null,
        string $type = 'INNER'
    ): static {
        $this->queryValidator->validateTableName($table);

        if ($first instanceof Closure) {
            if ($operator !== null || $second !== null) {
                throw new \InvalidArgumentException(
                    'A join built with a closure takes no operator or second column.'
                );
            }
            $conditions = $this->joinClause->newConditions();
            $first($conditions);
            $this->joinClause->addWithConditions($table, $conditions, $type);

            return $this;
        }

        if ($operator === null || $second === null) {
            throw new \InvalidArgumentException('join() requires both an operator and a second column.');
        }
        $this->joinClause->add($table, $first, $operator, $second, $type);

        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function leftJoin(
        string $table,
        string|Closure $first,
        ?string $operator = null,
        ?string $second = null
    ): static {
        return $this->join($table, $first, $operator, $second, 'LEFT');
    }

    /**
     * {@inheritdoc}
     */
    public function rightJoin(
        string $table,
        string|Closure $first,
        ?string $operator = null,
        ?string $second = null
    ): static {
        return $this->join($table, $first, $operator, $second, 'RIGHT');
    }

    /**
     * {@inheritdoc}
     *
     * @param string|array<string> $columns
     */
    public function groupBy($columns): static
    {
        $columnArray = is_array($columns) ? $columns : [$columns];
        $this->queryValidator->validateColumnNames($columnArray);
        $this->queryModifiers->groupBy($columnArray);
        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * @param array<string,mixed> $conditions
     */
    public function having(array $conditions): static
    {
        foreach ($conditions as $column => $value) {
            $this->queryModifiers->having($column, '=', $value);
        }
        return $this;
    }

    /**
     * Add raw HAVING condition
     *
     * @param array<mixed> $bindings
     */
    public function havingRaw(string $condition, array $bindings = []): static
    {
        $this->queryModifiers->havingRaw($condition, $bindings);
        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * @param string|array<string,string> $column
     */
    public function orderBy($column, string $direction = 'ASC'): static
    {
        if (is_array($column)) {
            $this->queryModifiers->orderBy($column, $direction);
        } else {
            $this->queryValidator->validateColumnNames([$column]);
            $this->queryModifiers->orderBy($column, $direction);
        }
        return $this;
    }

    /**
     * Add raw ORDER BY expression
     */
    public function orderByRaw(string $expression): static
    {
        $this->queryModifiers->orderByRaw($expression);
        return $this;
    }

    /**
     * Order by random
     */
    public function orderByRandom(): static
    {
        $this->queryModifiers->orderByRandom();
        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function limit(int $count): static
    {
        $this->queryValidator->validatePagination($count, null);
        $this->state->setLimit($count);
        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function offset(int $count): static
    {
        $this->queryValidator->validatePagination($this->state->getLimit(), $count);
        $this->state->setOffset($count);
        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * Only holds the lock inside a transaction; outside one each statement commits on its own.
     */
    public function lockForUpdate(): static
    {
        $this->state->setLock(RowLock::UPDATE);
        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * Only holds the lock inside a transaction; outside one each statement commits on its own.
     */
    public function sharedLock(): static
    {
        $this->state->setLock(RowLock::SHARE);
        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * @return list<array<string,mixed>>
     */
    public function get(): array
    {
        $this->queryValidator->validateSelect($this->state);

        $this->applySoftDeleteFilters();

        // Build complete SQL using components
        $sql = $this->buildSelectQuery();
        $bindings = $this->getAllBindings();

        $result = $this->queryExecutor->executeQuery(
            $sql,
            $bindings,
            $this->cacheTtl,
            $this->cacheTags,
            // A cached result would skip the read, and with it the lock.
            $this->cacheEnabled && $this->state->getLock() === null
        );

        // Rows originate from PDO fetchAll (a list); the cache round-trip widens
        // the inferred key type but never re-keys.
        /** @var list<array<string, mixed>> $result */
        return $result;
    }

    /**
     * {@inheritdoc}
     *
     * @return array<string,mixed>|null
     */
    public function first(): ?array
    {
        $originalLimit = $this->state->getLimit();
        $this->state->setLimit(1);

        $results = $this->get();

        // Restore original limit
        $this->state->setLimit($originalLimit);

        return $results === [] ? null : $results[0];
    }

    /**
     * {@inheritdoc}
     */
    public function count(): int
    {
        $this->applySoftDeleteFilters();

        // Build count query
        $countSql = $this->buildCountQuery();
        $bindings = $this->getJoinAndWhereBindings();

        $result = $this->queryExecutor->executeQuery(
            $countSql,
            $bindings,
            $this->cacheTtl,
            $this->cacheTags,
            $this->cacheEnabled
        );
        return (int) ($result[0]['count'] ?? 0);
    }

    /**
     * Check if any results exist
     */
    public function exists(): bool
    {
        return $this->count() > 0;
    }

    /**
     * Get the maximum value of a column
     *
     * @param  string $column The column to get max value from
     * @return mixed The maximum value or null if no records
     */
    public function max(string $column): mixed
    {
        $this->queryValidator->validateColumnNames([$column]);
        $this->applySoftDeleteFilters();

        // Build max query
        $maxSql = $this->buildMaxQuery($column);
        $bindings = $this->getJoinAndWhereBindings();

        $result = $this->queryExecutor->executeQuery(
            $maxSql,
            $bindings,
            $this->cacheTtl,
            $this->cacheTags,
            $this->cacheEnabled
        );
        return $result[0]['max_value'] ?? null;
    }

    /**
     * Get a flat array of column values
     *
     * @return array<mixed>
     */
    public function pluck(string $column, ?string $key = null): array
    {
        $this->queryValidator->validateColumnNames([$column]);
        if ($key !== null) {
            $this->queryValidator->validateColumnNames([$key]);
        }

        $results = $this->get();
        $plucked = [];

        foreach ($results as $row) {
            if ($key !== null && isset($row[$key])) {
                $plucked[$row[$key]] = $row[$column] ?? null;
            } else {
                $plucked[] = $row[$column] ?? null;
            }
        }

        return $plucked;
    }

    /**
     * {@inheritdoc}
     *
     * @return array{
     *   data: list<array<string,mixed>>,
     *   current_page: int,
     *   per_page: int,
     *   total: int,
     *   last_page: int,
     *   has_more: bool,
     *   from: int,
     *   to: int,
     *   execution_time_ms: int
     * }
     */
    public function paginate(int $page = 1, int $perPage = 10): array
    {
        $this->queryValidator->validatePagination($perPage, ($page - 1) * $perPage);

        // Build the SQL query and get bindings
        $sql = $this->toSql();
        $bindings = $this->getBindings();

        // Use paginateQuery with the built SQL and bindings
        return $this->paginationBuilder->paginateQuery($sql, $bindings, $page, $perPage);
    }

    /**
     * {@inheritdoc}
     *
     * @param array<string,mixed> $data
     */
    public function insert(array $data): int
    {
        $table = $this->state->getTableOrFail();
        $data = Connection::applyInsertHooks($table, $data);
        $this->queryValidator->validateInsert($table, $data);

        return $this->insertBuilder->insert($table, $data);
    }

    /**
     * {@inheritdoc}
     *
     * @param array<string,mixed> $data
     */
    public function insertGetId(array $data): int|string|null
    {
        $table = $this->state->getTableOrFail();
        $data = Connection::applyInsertHooks($table, $data);
        $this->queryValidator->validateInsert($table, $data);

        return $this->insertBuilder->insertGetId($table, $data);
    }

    /**
     * {@inheritdoc}
     *
     * @param array<array<string,mixed>> $rows
     */
    public function insertBatch(array $rows): int
    {
        $table = $this->state->getTableOrFail();

        if ($rows === []) {
            throw new \InvalidArgumentException('No rows provided for batch insert');
        }

        $rows = array_map(
            static fn (array $row): array => Connection::applyInsertHooks($table, $row),
            $rows,
        );

        // The insert builder assumes a uniform column set across a batch and binds values
        // positionally against the first row's columns. Compare each row's columns as a SET
        // (order-independent); a hook adding a column to only some rows is an error, so fail
        // loudly here before SQL generation.
        $reference = array_keys($rows[0]);
        $referenceSet = $reference;
        sort($referenceSet);

        foreach ($rows as $i => $row) {
            $keys = array_keys($row);
            sort($keys);
            if ($keys !== $referenceSet) {
                throw new \UnexpectedValueException(sprintf(
                    'Insert hooks produced an inconsistent column set for batch insert into "%s" at row %d.',
                    $table,
                    $i,
                ));
            }
        }

        // Every row has exactly the reference columns (set equality above), so normalize each
        // row's key ORDER to the first row's, so a hook returning the same columns in a
        // different order cannot misalign the insert builder's positional binding.
        $template = array_fill_keys($reference, null);
        $rows = array_map(static fn (array $row): array => array_replace($template, $row), $rows);

        return $this->insertBuilder->insertBatch($table, $rows);
    }

    /**
     * Insert or update on duplicate key (database-agnostic upsert)
     *
     * Performs an "upsert" operation - attempts to insert a record, but updates
     * it if a duplicate key conflict occurs. The implementation varies by database:
     * - MySQL: Uses INSERT ... ON DUPLICATE KEY UPDATE
     * - PostgreSQL: Uses INSERT ... ON CONFLICT DO UPDATE
     * - SQLite: Uses INSERT OR REPLACE INTO (with limitations)
     *
     * **Database compatibility notes:**
     * - MySQL: Requires PRIMARY KEY or UNIQUE index for conflict detection
     * - PostgreSQL: Can specify exact conflict columns for more control
     * - SQLite: Updates ALL columns on conflict, may not preserve some data
     *
     * **Usage examples:**
     * ```php
     * // Insert new user or update email if username exists
     * $affected = $query->from('users')->upsert(
     *     ['username' => 'john', 'email' => 'john@example.com', 'age' => 30],
     *     ['email', 'age']  // Only update these columns on conflict
     * );
     *
     * // Upsert with increment counter
     * $affected = $query->from('page_views')->upsert(
     *     ['page' => '/home', 'views' => 1],
     *     ['views' => 'views + 1']  // Custom update expression
     * );
     * ```
     *
     * @param  array<string,mixed> $data Data to insert/update
     * @param  array<int,string>|array<string,mixed> $updateColumns Update columns
     * @return int Number of affected rows (1 for insert, 2 for update in MySQL)
     * @throws \InvalidArgumentException If data array is empty or contains invalid columns
     * @throws \Glueful\Http\Exceptions\Domain\DatabaseException If no table is set or database operation fails
     * @throws \RuntimeException If upsert is not supported by the current database driver
     */
    public function upsert(array $data, array $updateColumns): int
    {
        $table = $this->state->getTableOrFail();
        $data = Connection::applyInsertHooks($table, $data);
        $this->queryValidator->validateInsert($table, $data);

        return $this->insertBuilder->upsert($table, $data, array_values(array_map('strval', $updateColumns)));
    }

    /**
     * {@inheritdoc}
     *
     * @param array<string,mixed> $data
     */
    public function update(array $data): int
    {
        $table = $this->state->getTableOrFail();
        $conditions = $this->whereClause->getConditionsArray();

        $this->queryValidator->validateUpdate($table, $data, $conditions);

        return $this->updateBuilder->update($table, $data, $conditions);
    }

    /**
     * {@inheritdoc}
     */
    public function delete(): int
    {
        $table = $this->state->getTableOrFail();
        $conditions = $this->whereClause->getConditionsArray();

        $this->queryValidator->validateDelete($table, $conditions);

        // Soft-delete only when it actually applies to this table (enabled AND a deleted_at
        // column exists). Mirrors the column-aware read path (applyToWhereClause). When it does
        // not apply (no deleted_at column, or disabled), force a real DELETE — note DeleteBuilder
        // has its own softDeleteEnabled flag, so plain delete() would otherwise still soft-delete.
        if ($this->softDeleteHandler->appliesTo($table)) {
            return $this->softDeleteHandler->softDelete($table, $conditions);
        }

        return $this->deleteBuilder->forceDelete($table, $conditions);
    }

    /**
     * Permanently delete the matching rows, bypassing soft-delete even when the table is
     * soft-deletable (has a `deleted_at` column).
     *
     * Use when a row must physically go — e.g. to re-insert the same unique key (an upsert),
     * or to purge. {@see delete()} is the soft-delete-aware default and should be preferred
     * unless a hard delete is specifically required.
     */
    public function forceDelete(): int
    {
        $table = $this->state->getTableOrFail();
        $conditions = $this->whereClause->getConditionsArray();

        $this->queryValidator->validateDelete($table, $conditions);

        return $this->deleteBuilder->forceDelete($table, $conditions);
    }

    /**
     * Restore soft-deleted records
     */
    public function restore(): int
    {
        $table = $this->state->getTableOrFail();
        $conditions = $this->whereClause->getConditionsArray();

        return $this->softDeleteHandler->restore($table, $conditions);
    }

    /**
     * Include soft-deleted records
     */
    public function withTrashed(): static
    {
        $this->softDeleteHandler->withTrashed();
        return $this;
    }

    /**
     * Only show soft-deleted records
     */
    public function onlyTrashed(): static
    {
        $this->softDeleteHandler->onlyTrashed();
        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * Delegates to the captured manager/PDO and does not support connection-loss replay.
     * Use {@see Connection::transaction()} for replay capability.
     *
     * @return mixed
     */
    public function transaction(callable $callback): mixed
    {
        return $this->transactionManager->transaction($callback);
    }

    /**
     * {@inheritdoc}
     *
     * @param array<int, string> $tags Invalidation tags stored with the cached result
     *                                 (alongside automatic per-table tags)
     */
    public function cache(?int $ttl = null, array $tags = []): static
    {
        $this->cacheEnabled = true;
        $this->cacheTtl = $ttl;
        $this->cacheTags = array_values($tags);
        return $this;
    }

    /**
     * No-op: nothing ever consumed the optimize flag, and no automatic query
     * rewriting is applied. Returns the builder unchanged.
     *
     * @deprecated Has never had any effect. Remove the call; for SQL analysis use
     *             Glueful\Database\QueryOptimizer::optimizeQuery() explicitly.
     */
    public function optimize(): static
    {
        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function withPurpose(string $purpose): static
    {
        $this->queryPurpose->setPurpose($purpose);
        // The executor is what logs each statement; without this the purpose never reached it.
        $this->queryExecutor->withPurpose($purpose);
        return $this;
    }

    /**
     * Enable debug mode
     */
    public function enableDebug(bool $debug = true): static
    {
        $this->debugEnabled = $debug;
        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function toSql(): string
    {
        return $this->buildSelectQuery();
    }

    /**
     * {@inheritdoc}
     *
     * @return array<mixed>
     */
    public function getBindings(): array
    {
        return $this->getAllBindings();
    }

    /**
     * Get the query execution plan.
     *
     * Driver-aware: MySQL and PostgreSQL prepend `EXPLAIN`; SQLite uses
     * `EXPLAIN QUERY PLAN` because plain `EXPLAIN` on SQLite returns a
     * raw opcode dump that isn't useful for debugging. The returned rows
     * follow each driver's native EXPLAIN output shape — callers should
     * treat the result as an array of associative arrays keyed by the
     * driver's column names (e.g. `id, select_type, table` on MySQL;
     * `id, parent, notused, detail` on SQLite).
     *
     * @return array<int, array<string, mixed>>
     */
    public function explain(): array
    {
        $prefix = $this->queryExecutor->getDriverName() === 'sqlite'
            ? 'EXPLAIN QUERY PLAN '
            : 'EXPLAIN ';

        $sql = $prefix . $this->buildSelectQuery();
        $bindings = $this->getAllBindings();

        return $this->queryExecutor->executeQuery($sql, $bindings);
    }

    /**
     * {@inheritdoc}
     */
    public function raw(string $expression): RawExpression
    {
        return new RawExpression($expression);
    }

    /**
     * Execute a raw SQL query and return all results
     *
     * ⚠️ **CRITICAL SECURITY WARNING**: This method executes raw SQL directly against
     * the database with NO input validation or escaping. This creates a HIGH RISK of
     * SQL injection attacks if used with untrusted input.
     *
     * **ONLY use this method when:**
     * - You have complete control over the SQL string
     * - All user input is properly bound via $bindings parameter
     * - The SQL is static/hardcoded in your application
     *
     * **Example - SAFE usage:**
     * ```php
     * // Safe: Static SQL with parameter bindings
     * $results = $query->executeRaw(
     *     'SELECT * FROM users WHERE status = ? AND created_at > ?',
     *     ['active', '2024-01-01']
     * );
     *
     * // Safe: Using named bindings
     * $results = $query->executeRaw(
     *     'SELECT COUNT(*) as total FROM orders WHERE user_id = :userId',
     *     ['userId' => $userId]
     * );
     * ```
     *
     * **Example - DANGEROUS usage:**
     * ```php
     * // NEVER DO THIS - SQL injection vulnerability
     * $results = $query->executeRaw("SELECT * FROM users WHERE name = '$userName'");
     * ```
     *
     * @param  string $sql      Raw SQL query to execute
     * @param  array<mixed>  $bindings Parameter bindings for placeholders in the SQL
     * @return array<mixed> Array of result rows as associative arrays
     * @throws \Glueful\Http\Exceptions\Domain\DatabaseException If query execution fails
     * @throws \PDOException If database connection or SQL syntax errors occur
     * @throws \InvalidArgumentException If SQL is empty or bindings are malformed
     */
    public function executeRaw(string $sql, array $bindings = []): array
    {
        return $this->queryExecutor->executeQuery($sql, $bindings);
    }

    /**
     * Execute a raw SQL query and return the first result row
     *
     * ⚠️ **CRITICAL SECURITY WARNING**: This method executes raw SQL directly against
     * the database with NO input validation or escaping. See executeRaw() for detailed
     * security considerations and safe usage examples.
     *
     * This is a convenience method that executes the query and returns only the first
     * row, or null if no results are found.
     *
     * @param  string $sql      Raw SQL query to execute
     * @param  array<mixed>  $bindings Parameter bindings for placeholders in the SQL
     * @return array<string,mixed>|null First result row as associative array, or null if no results
     * @throws \Glueful\Http\Exceptions\Domain\DatabaseException If query execution fails
     * @throws \PDOException If database connection or SQL syntax errors occur
     * @throws \InvalidArgumentException If SQL is empty or bindings are malformed
     * @see    executeRaw() For detailed security warnings and usage examples
     */
    public function executeRawFirst(string $sql, array $bindings = []): ?array
    {
        $results = $this->queryExecutor->executeQuery($sql, $bindings);
        return $results === [] ? null : $results[0];
    }

    /**
     * Execute a raw modification query (INSERT, UPDATE, DELETE, DDL)
     *
     * ⚠️ **CRITICAL SECURITY WARNING**: This method executes raw SQL directly against
     * the database with NO input validation or escaping. This creates a HIGH RISK of
     * SQL injection attacks if used with untrusted input.
     *
     * Use this method for INSERT, UPDATE, DELETE, or DDL operations that return
     * an affected row count rather than result data.
     *
     * **Example - SAFE usage:**
     * ```php
     * // Safe: UPDATE with parameter bindings
     * $affected = $query->executeModification(
     *     'UPDATE users SET last_login = ? WHERE id = ?',
     *     [now(), $userId]
     * );
     *
     * // Safe: DELETE with named bindings
     * $deleted = $query->executeModification(
     *     'DELETE FROM sessions WHERE expires_at < :now',
     *     ['now' => time()]
     * );
     * ```
     *
     * @param  string $sql      Raw SQL modification query to execute
     * @param  array<mixed>  $bindings Parameter bindings for placeholders in the SQL
     * @return int Number of affected rows
     * @throws \Glueful\Http\Exceptions\Domain\DatabaseException If query execution fails
     * @throws \PDOException If database connection or SQL syntax errors occur
     * @throws \InvalidArgumentException If SQL is empty or bindings are malformed
     * @see    executeRaw() For detailed security warnings and more examples
     */
    public function executeModification(string $sql, array $bindings = []): int
    {
        return $this->queryExecutor->executeModification($sql, $bindings);
    }

    /**
     * Clone the query builder
     */
    public function clone(): self
    {
        $clone = new self(
            $this->state->clone(),
            clone $this->whereClause,
            $this->selectBuilder,
            $this->insertBuilder,
            $this->updateBuilder,
            $this->deleteBuilder,
            clone $this->joinClause,
            clone $this->queryModifiers,
            $this->transactionManager,
            // The executor carries the query purpose; a shared one let a clone's withPurpose() tag
            // the original's queries. It holds the connection by reference, so this is cheap.
            clone $this->queryExecutor,
            $this->resultProcessor,
            $this->paginationBuilder,
            $this->softDeleteHandler,
            $this->queryValidator,
            clone $this->queryPurpose
        );

        // Copy private properties using reflection or setter methods
        $cloneReflection = new \ReflectionObject($clone);
        $cacheEnabledProp = $cloneReflection->getProperty('cacheEnabled');
        $cacheTtlProp = $cloneReflection->getProperty('cacheTtl');
        $cacheTagsProp = $cloneReflection->getProperty('cacheTags');
        $debugEnabledProp = $cloneReflection->getProperty('debugEnabled');

        $cacheEnabledProp->setValue($clone, $this->cacheEnabled);
        $cacheTtlProp->setValue($clone, $this->cacheTtl);
        $cacheTagsProp->setValue($clone, $this->cacheTags);
        $debugEnabledProp->setValue($clone, $this->debugEnabled);

        return $clone;
    }

    /**
     * Apply soft delete filters if enabled
     */
    private function applySoftDeleteFilters(): void
    {
        $table = $this->state->getTable();
        if ($this->softDeleteHandler->isEnabled()) {
            $this->softDeleteHandler->applyToWhereClause($this->whereClause, $table);
        }
    }

    /**
     * Build complete SELECT query using all components
     */
    private function buildSelectQuery(): string
    {
        $sql = $this->selectBuilder->buildSelectClause($this->state);
        $sql .= $this->joinClause->toSql();
        $sql .= $this->whereClause->toSql();
        $sql .= $this->queryModifiers->buildGroupByClause();
        $sql .= $this->queryModifiers->buildHavingClause();
        $sql .= $this->queryModifiers->buildOrderByClause();

        $limit = $this->state->getLimit();
        if ($limit !== null) {
            $sql .= " LIMIT {$limit}";
        }

        $offset = $this->state->getOffset();
        if ($offset !== null) {
            $sql .= " OFFSET {$offset}";
        }

        // The locking clause comes last on both PostgreSQL and MySQL, after LIMIT/OFFSET.
        $sql .= $this->selectBuilder->buildLockClause($this->state);

        return $sql;
    }

    /**
     * Build COUNT query
     */
    private function buildCountQuery(): string
    {
        $table = $this->state->getTableOrFail();
        $sql = "SELECT COUNT(*) as count FROM {$table}";
        $sql .= $this->joinClause->toSql();
        $sql .= $this->whereClause->toSql();

        return $sql;
    }

    /**
     * Build MAX query
     */
    private function buildMaxQuery(string $column): string
    {
        $table = $this->state->getTableOrFail();
        $sql = "SELECT MAX({$column}) as max_value FROM {$table}";
        $sql .= $this->joinClause->toSql();
        $sql .= $this->whereClause->toSql();

        return $sql;
    }

    /**
     * Get all parameter bindings from components
     *
     * @return array<mixed>
     */
    private function getAllBindings(): array
    {
        // Return bindings in SQL clause order so positional `?` placeholders line up:
        // SELECT -> JOIN -> WHERE -> HAVING (matches buildSelectQuery()).
        // Closure-built joins bind values (JoinConditions::where()), so JOIN comes before WHERE.
        $bindings = [];
        $bindings = array_merge($bindings, $this->state->getSelectRawBindings());
        $bindings = array_merge($bindings, $this->joinClause->getBindings());
        $bindings = array_merge($bindings, $this->whereClause->getBindings());
        $bindings = array_merge($bindings, $this->queryModifiers->getHavingBindings());

        return $bindings;
    }

    /**
     * Bindings for the COUNT/MAX queries, which carry the JOIN and WHERE clauses but no select list
     *
     * @return array<mixed>
     */
    private function getJoinAndWhereBindings(): array
    {
        return array_merge($this->joinClause->getBindings(), $this->whereClause->getBindings());
    }
}
