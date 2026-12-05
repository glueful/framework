<?php

declare(strict_types=1);

namespace Glueful\Routing\Internal;

use Glueful\Routing\Route;
use Glueful\Routing\Router;

/**
 * Rebuilds Route objects from the compiled route cache.
 *
 * @internal Used by {@see Router}.
 */
final class CachedRouteHydrator
{
    /**
     * Reconstruct static routes from cached array data
     * @param array<string, array<string, mixed>> $cachedStatic
     * @return array<string, Route>
     */
    public function staticRoutes(Router $router, array $cachedStatic): array
    {
        $reconstructed = [];

        foreach ($cachedStatic as $key => $data) {
            // Key format is METHOD:/path
            [$method, $path] = explode(':', (string) $key, 2);
            $handler = isset($data['handler']) && is_array($data['handler'])
                ? $this->reconstructHandler($data['handler'])
                : ($data['handler'] ?? null);

            if ($handler === null) {
                // Skip invalid entries
                continue;
            }

            $route = new Route($router, $method, $path, $handler);

            if (isset($data['middleware']) && is_array($data['middleware']) && count($data['middleware']) > 0) {
                $route->middleware($data['middleware']);
            }

            $this->applyCachedRouteConfig($route, $data);

            $reconstructed[$key] = $route;
        }

        return $reconstructed;
    }

    /**
     * Reconstruct Route objects from cached array data
     * @param array<string, array<int, array<string, mixed>>> $cachedDynamic
     * @return array<string, array<int, Route>>
     */
    public function dynamicRoutes(Router $router, array $cachedDynamic): array
    {
        $reconstructed = [];

        foreach ($cachedDynamic as $method => $routes) {
            $reconstructed[$method] = [];
            foreach ($routes as $routeData) {
                // Reconstruct the handler from cached metadata
                $handler = $this->reconstructHandler($routeData['handler']);

                // Reconstruct from the authoritative original path + constraints.
                // Falling back to reverse-engineering the path from the compiled
                // pattern (patternToPath) is lossy when a constraint contains
                // parentheses — a non-capturing '(?:…)' group is mistaken for the
                // param's capture group, desyncing the group count from the param
                // names and raising a ValueError from array_combine() on match.
                $paramNames = is_array($routeData['params'] ?? null) ? $routeData['params'] : [];
                $path = is_string($routeData['path'] ?? null)
                    ? $routeData['path']
                    : $this->patternToPath($routeData['pattern'], $paramNames);
                $route = new Route($router, $method, $path, $handler);

                // Re-apply constraints so the pattern recompiles identically to
                // registration (with the correct capture-group/param-name count).
                $where = $routeData['where'] ?? null;
                if (is_array($where) && count($where) > 0) {
                    $route->where($where);
                }

                // Apply middleware if present
                if (isset($routeData['middleware']) && count($routeData['middleware']) > 0) {
                    $route->middleware($routeData['middleware']);
                }

                $this->applyCachedRouteConfig($route, $routeData);

                $reconstructed[$method][] = $route;
            }
        }

        return $reconstructed;
    }

    /**
     * Restore the per-route config the middleware pipeline reads off the Route object
     * (see RouteCompiler::compileRouteConfig) onto a cache-hydrated route.
     *
     * @param array<string, mixed> $data
     */
    private function applyCachedRouteConfig(Route $route, array $data): void
    {
        if (isset($data['rate_limit']) && is_array($data['rate_limit']) && $data['rate_limit'] !== []) {
            $route->setRateLimitConfig($data['rate_limit']);
        }
        if (isset($data['rate_limit_cost']) && is_int($data['rate_limit_cost'])) {
            $route->setRateLimitCost($data['rate_limit_cost']);
        }
        // An empty array is meaningful here (bare #[Fields]); only null means "no policy".
        if (isset($data['fields']) && is_array($data['fields'])) {
            $route->setFieldsConfig($data['fields']);
        }
        if (isset($data['require_scope']) && is_array($data['require_scope']) && $data['require_scope'] !== []) {
            $route->setRequireScopeConfig($data['require_scope']);
        }
        if (isset($data['version']) && is_array($data['version'])) {
            $route->setVersionConfig($data['version']);
        }
    }

    /**
     * Convert regex pattern back to original path for Route constructor
     *
     * @param string $pattern The regex pattern to convert
     * @param array<int, string> $paramNames Parameter names in order
     * @return string The reconstructed path
     */
    private function patternToPath(string $pattern, array $paramNames = []): string
    {
        // Strip regex delimiters and anchors produced by compiler (e.g. #^...$#u)
        if ($pattern !== '' && $pattern[0] === '#') {
            $last = strrpos($pattern, '#');
            if ($last !== false && $last > 0) {
                $pattern = substr($pattern, 1, $last - 1);
            }
        }
        $pattern = ltrim($pattern, '^');
        $pattern = rtrim($pattern, '$');

        // Replace each capturing group with the corresponding {paramName}
        $index = 0;
        $result = preg_replace_callback('/\((?:[^()]+)\)/', function () use (&$index, $paramNames) {
            $name = $paramNames[$index] ?? ('param' . $index);
            $index++;
            return '{' . $name . '}';
        }, $pattern) ?? $pattern;

        return $result;
    }

    /**
     * Reconstruct handler from cached metadata
     * @param array<string, mixed> $handlerMeta
     * @return mixed
     */
    private function reconstructHandler(array $handlerMeta): mixed
    {
        $type = $handlerMeta['type'];
        $target = $handlerMeta['target'];

        switch ($type) {
            case 'array_callable':
                if (is_array($target) && isset($target['class'], $target['method'])) {
                    return [$target['class'], $target['method']];
                }
                return $target;

            case 'static_method':
            case 'invokable_class':
            case 'callable':
                return $target;

            case 'closure':
                // For closures, return a simple placeholder that indicates caching limitation
                // This prevents the error and allows tests to continue
                return function () {
                    throw new \RuntimeException(
                        'Closure handlers cannot be reconstructed from cache. ' .
                        'Please disable route caching for closures.'
                    );
                };

            default:
                return $target;
        }
    }
}
