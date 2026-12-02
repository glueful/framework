<?php

declare(strict_types=1);

namespace Glueful\Logging;

use Monolog\Handler\RotatingFileHandler;
use Monolog\Level;

/**
 * File rotation for every log file the framework writes.
 *
 * `logging.rotation.strategy` picks the period each file covers: 'daily' (app-2026-12-01.log) or
 * 'monthly' (app-2026-12.log). `logging.rotation.days` sets how many files are kept: the newest
 * `days` daily files (days with no log lines have no file, so history can reach further back), or
 * enough monthly files to cover `days`. 0 keeps every file. Monolog deletes the extra files when a
 * handler that started a new file closes, normally at the end of the request.
 *
 * Until 1.94.0 the framework channel (framework.log, where exceptions are logged) used a plain stream
 * and grew without limit, and the strategy setting was never read.
 */
final class LogRotation
{
    public const DAILY = 'daily';
    public const MONTHLY = 'monthly';

    public const DEFAULT_DAYS = 30;

    private function __construct(
        public readonly string $strategy,
        public readonly int $days,
    ) {
    }

    /**
     * Any strategy other than 'monthly' (including the old, never-implemented 'weekly' and 'size')
     * rotates daily. A negative or non-numeric day count falls back to the default.
     */
    public static function of(mixed $strategy, mixed $days): self
    {
        $strategy = is_string($strategy) && strtolower(trim($strategy)) === self::MONTHLY
            ? self::MONTHLY
            : self::DAILY;

        $days = is_numeric($days) && (int) $days >= 0 ? (int) $days : self::DEFAULT_DAYS;

        return new self($strategy, $days);
    }

    /** Monolog's date format for the file name. */
    public function dateFormat(): string
    {
        return $this->strategy === self::MONTHLY
            ? RotatingFileHandler::FILE_PER_MONTH
            : RotatingFileHandler::FILE_PER_DAY;
    }

    /**
     * How many files cover $days. A monthly file holds up to 31 days, and the current month's file
     * is partial, so one extra file keeps at least $days of history. 0 means keep every file.
     */
    public function maxFiles(): int
    {
        if ($this->days === 0) {
            return 0;
        }

        return $this->strategy === self::MONTHLY
            ? intdiv($this->days + 30, 31) + 1
            : $this->days;
    }

    /**
     * A handler writing $path as dated files: storage/logs/framework.log becomes
     * storage/logs/framework-2026-12-01.log.
     */
    public function handler(
        string $path,
        Level $level = Level::Debug,
        bool $bubble = true
    ): RotatingFileHandler {
        return new RotatingFileHandler($path, $this->maxFiles(), $level, $bubble, null, false, $this->dateFormat());
    }
}
