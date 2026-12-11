<?php

declare(strict_types=1);

namespace Glueful\Http;

/**
 * Values of an error envelope's `error` block that must not depend on where the error was made:
 * `Response::error()` and the exception handler both use these, so the router's 404 and an
 * exception's 404 carry the same `error_code` and a UTC `timestamp`.
 */
final class ErrorEnvelope
{
    /** A stable SCREAMING_SNAKE_CASE code for the status; the bare status for one not listed. */
    public static function codeFor(int $status): string
    {
        return match ($status) {
            400 => 'BAD_REQUEST',
            401 => 'UNAUTHORIZED',
            403 => 'FORBIDDEN',
            404 => 'NOT_FOUND',
            405 => 'METHOD_NOT_ALLOWED',
            409 => 'CONFLICT',
            413 => 'PAYLOAD_TOO_LARGE',
            415 => 'UNSUPPORTED_MEDIA_TYPE',
            422 => 'UNPROCESSABLE_ENTITY',
            429 => 'TOO_MANY_REQUESTS',
            500 => 'INTERNAL_SERVER_ERROR',
            503 => 'SERVICE_UNAVAILABLE',
            504 => 'GATEWAY_TIMEOUT',
            default => (string) $status,
        };
    }

    /** The time of an error as the envelope reports it: ISO 8601 in UTC (`+00:00`). */
    public static function timestamp(): string
    {
        return gmdate('c');
    }
}
