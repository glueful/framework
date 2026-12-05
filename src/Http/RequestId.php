<?php

declare(strict_types=1);

namespace Glueful\Http;

/**
 * The current request's id, as returned by request_id().
 *
 * It is generated once per request and cleared between requests by the request lifecycle.
 * It used to be a function-level static, so a long-running worker gave every request the
 * same id and log, trace and response correlation across requests was meaningless.
 */
final class RequestId
{
    private static ?string $current = null;

    public static function current(): string
    {
        return self::$current ??= uniqid('req_', true);
    }

    public static function reset(): void
    {
        self::$current = null;
    }
}
