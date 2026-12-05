<?php

declare(strict_types=1);

namespace Glueful\Routing\Internal;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Http\Cors;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * CORS headers for the router's automatic OPTIONS (preflight) response.
 *
 * @internal Used by {@see \Glueful\Routing\Router}.
 */
final class PreflightCors
{
    public function __construct(private readonly ContainerInterface $container)
    {
    }

    /**
     * Build comprehensive CORS headers from centralized configuration
     *
     * This method provides a single place to configure all CORS behavior,
     * making it easy to adjust for different environments and requirements.
     */
    /**
     * @param array<string> $allowedMethods
     * @return array<string, string>
     */
    public function headers(Request $request, array $allowedMethods): array
    {
        $config = $this->getCorsConfig();
        $headers = [];

        // Always include allowed methods
        $headers['Access-Control-Allow-Methods'] = implode(', ', $allowedMethods);

        // Handle Origin
        $origin = $request->headers->get('Origin');
        if ($origin !== null && $this->isOriginAllowed($origin, $config)) {
            $headers['Access-Control-Allow-Origin'] = $origin;
            $headers['Vary'] = 'Origin'; // Important for caching
        } elseif ((bool) $config['allow_all_origins']) {
            $headers['Access-Control-Allow-Origin'] = '*';
        }

        // Handle Credentials
        $wildcardListed = is_array($config['allowed_origins']) && in_array('*', $config['allowed_origins'], true);
        if ((bool) $config['allow_credentials'] && !(bool) $config['allow_all_origins'] && !$wildcardListed) {
            $headers['Access-Control-Allow-Credentials'] = 'true';
        }

        // Handle Headers
        if (isset($config['allow_headers']) && $config['allow_headers'] !== []) {
            $headers['Access-Control-Allow-Headers'] = is_array($config['allow_headers'])
                ? implode(', ', $config['allow_headers'])
                : $config['allow_headers'];
        }

        // Handle preflight cache
        if (isset($config['max_age'])) {
            $headers['Access-Control-Max-Age'] = (string) $config['max_age'];
        }

        // Handle exposed headers
        if (isset($config['expose_headers']) && $config['expose_headers'] !== []) {
            $headers['Access-Control-Expose-Headers'] = is_array($config['expose_headers'])
                ? implode(', ', $config['expose_headers'])
                : $config['expose_headers'];
        }

        return $headers;
    }

    /**
     * Get CORS configuration with sensible defaults
     */
    /**
     * @return array<string, mixed>
     */
    private function getCorsConfig(): array
    {
        $config = config($this->context(), 'cors', []);

        return array_merge([
            // Origins
            'allow_all_origins' => false,
            'allowed_origins' => ['http://localhost:3000', 'http://localhost:8080'],
            'allowed_origin_patterns' => ['/^https:\/\/.*\.yourdomain\.com$/'],

            // Headers
            'allow_headers' => [
                'Accept',
                'Authorization',
                'Content-Type',
                'DNT',
                'Origin',
                'User-Agent',
                'X-Requested-With'
            ],
            'expose_headers' => [],

            // Credentials & Caching
            'allow_credentials' => false,
            'max_age' => 86400, // 24 hours

            // Environment overrides
            'development_allow_all' => env('APP_ENV') === 'development'
        ], $config);
    }

    /**
     * Check if origin is allowed based on configuration
     */
    /**
     * @param array<string, mixed> $config
     */
    private function isOriginAllowed(string $origin, array $config): bool
    {
        // Same rule as the actual-response path (Application -> Cors::applyToResponse), so a
        // preflight-approved origin is never refused on the real request (or vice versa).
        return Cors::originMatches(
            $origin,
            is_array($config['allowed_origins'] ?? null) ? $config['allowed_origins'] : [],
            is_array($config['allowed_origin_patterns'] ?? null) ? $config['allowed_origin_patterns'] : [],
            (bool) ($config['development_allow_all'] ?? false)
        );
    }

    private function context(): ApplicationContext
    {
        return $this->container->get(ApplicationContext::class);
    }
}
