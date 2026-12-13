<?php

declare(strict_types=1);

namespace Glueful\Http;

use Glueful\Bootstrap\ApplicationContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * Applies `security.trusted_proxies` (TRUSTED_PROXIES) to Symfony's Request, so X-Forwarded-*
 * headers are read from those proxies and ignored from anyone else.
 *
 * Symfony keeps the list in a static that a request reads when it is asked for the client's
 * address, so applying it once at boot covers every request, whoever builds it.
 */
final class TrustedProxies
{
    private const HEADERS = Request::HEADER_X_FORWARDED_FOR
        | Request::HEADER_X_FORWARDED_HOST
        | Request::HEADER_X_FORWARDED_PORT
        | Request::HEADER_X_FORWARDED_PROTO
        | Request::HEADER_X_FORWARDED_PREFIX;

    /**
     * Does nothing when no proxy is configured: an application may call
     * Request::setTrustedProxies() itself, with headers of its own choosing.
     */
    public static function apply(ApplicationContext $context): void
    {
        $proxies = self::configured($context);
        if ($proxies !== []) {
            Request::setTrustedProxies($proxies, self::HEADERS);
        }
    }

    /** Trust no proxy again. */
    public static function reset(): void
    {
        Request::setTrustedProxies([], self::HEADERS);
    }

    /** @return list<string> */
    private static function configured(ApplicationContext $context): array
    {
        $configured = config($context, 'security.trusted_proxies', []);
        if (is_string($configured)) {
            $configured = explode(',', $configured);
        }
        if (!is_array($configured)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn(mixed $proxy): string => trim((string) $proxy), $configured),
            static fn(string $proxy): bool => $proxy !== ''
        ));
    }
}
