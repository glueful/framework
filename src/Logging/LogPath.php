<?php

declare(strict_types=1);

namespace Glueful\Logging;

/**
 * Resolves a configured log path against the project root.
 *
 * The skeleton's .env sets LOG_FILE_PATH=storage/logs. Left relative, PHP resolves it from the
 * working directory, which under PHP-FPM is public/. Web requests then wrote their logs to
 * public/storage/logs, where the web server served them to anyone, while console commands wrote
 * to the real storage/logs (found 1 Dec 2026). Every place that opens a log file goes through here.
 */
final class LogPath
{
    /**
     * Return $path unchanged when it is absolute or a stream (php://stderr), else $root/$path.
     */
    public static function resolve(string $path, string $root): string
    {
        if ($path === '') {
            return $path;
        }

        if (self::isAbsolute($path)) {
            return $path;
        }

        return rtrim($root, '/\\') . DIRECTORY_SEPARATOR . ltrim($path, '/\\');
    }

    private static function isAbsolute(string $path): bool
    {
        return $path[0] === '/'
            || $path[0] === '\\'
            || preg_match('~^[a-zA-Z]:[/\\\\]~', $path) === 1
            || preg_match('~^[a-zA-Z][a-zA-Z0-9+.-]*://~', $path) === 1;
    }
}
