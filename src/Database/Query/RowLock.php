<?php

declare(strict_types=1);

namespace Glueful\Database\Query;

/**
 * The locking-read clause for each database, in one place.
 *
 * PostgreSQL and MySQL take row locks: ` FOR UPDATE` for an exclusive lock, and for a shared one
 * ` FOR SHARE` on PostgreSQL and ` LOCK IN SHARE MODE` on MySQL (MySQL's ` FOR SHARE` needs 8.0+;
 * 5.7 and 8.x both accept ` LOCK IN SHARE MODE`). Every other driver gets no clause: SQLite has
 * none (appending one is a syntax error) and needs none, because a write transaction holds a
 * database-wide write lock, which is strictly stronger. It is an allowlist rather than a SQLite
 * exclusion, so an unknown driver falls back to an unlocked read instead of a syntax error.
 *
 * Query builders use it through lockForUpdate() / sharedLock(); hand-written SQL appends
 * clause() itself:
 *
 *     $sql .= RowLock::clause(db($context)->getDriverName(), RowLock::UPDATE);
 */
final class RowLock
{
    /** Exclusive locking read. */
    public const UPDATE = 'update';

    /** Shared locking read. */
    public const SHARE = 'share';

    /**
     * A locking clause at the end of a SELECT: the ones clause() writes, plus PostgreSQL's
     * NO KEY UPDATE / KEY SHARE strengths and an OF / NOWAIT / SKIP LOCKED tail.
     */
    private const TRAILING = '/\s+(?:FOR\s+(?:NO\s+KEY\s+UPDATE|UPDATE|KEY\s+SHARE|SHARE)'
        . '(?:\s+OF\s+[^;]+?)?(?:\s+(?:NOWAIT|SKIP\s+LOCKED))?|LOCK\s+IN\s+SHARE\s+MODE)\s*$/i';

    private function __construct()
    {
    }

    /**
     * The clause to append to a SELECT on `$driver` for `$mode` (null: a plain read, no clause).
     *
     * @param string $driver a getDriverName() value: pgsql, mysql or sqlite
     * @param 'update'|'share'|null $mode the UPDATE or SHARE constant, or null
     */
    public static function clause(string $driver, ?string $mode): string
    {
        return match (true) {
            $mode === self::UPDATE && self::locksRows($driver) => ' FOR UPDATE',
            $mode === self::SHARE && $driver === 'pgsql' => ' FOR SHARE',
            $mode === self::SHARE && $driver === 'mysql' => ' LOCK IN SHARE MODE',
            default => '',
        };
    }

    /** Whether `$driver` takes row locks (PostgreSQL, MySQL), i.e. whether a locking read needs a clause. */
    public static function locksRows(string $driver): bool
    {
        return in_array($driver, ['pgsql', 'mysql'], true);
    }

    /**
     * Splits a SELECT into its body and its trailing locking clause ('' when it has none), so
     * LIMIT/OFFSET can be placed before the lock and a count query can drop it.
     *
     * @return array{0: string, 1: string}
     */
    public static function split(string $sql): array
    {
        if (preg_match(self::TRAILING, $sql, $match) !== 1) {
            return [$sql, ''];
        }

        // The pattern is anchored at the end, so the body is everything before the match.
        return [substr($sql, 0, strlen($sql) - strlen($match[0])), ' ' . trim($match[0])];
    }

    /** Whether the SELECT ends in a locking clause. */
    public static function isLocking(string $sql): bool
    {
        return preg_match(self::TRAILING, $sql) === 1;
    }
}
