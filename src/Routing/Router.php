<?php

declare(strict_types=1);

namespace Glueful\Routing;

use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\{Request, Response, BinaryFileResponse};
use Glueful\Http\Response as ApiResponse;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Logging\FrameworkLogger;
use Glueful\Routing\Internal\CachedRouteHydrator;
use Glueful\Routing\Internal\HandlerInvoker;
use Glueful\Routing\Internal\MiddlewarePipeline;
use Glueful\Routing\Internal\PreflightCors;
use Glueful\Routing\Internal\ResponseNormalizer;

class Router
{
    /** @var array<string, Route> */
    private array $staticRoutes = [];     // O(1) lookup for static paths
    /** @var array<string, array<Route>> */
    private array $dynamicRoutes = [];    // Regex patterns for dynamic paths
    /** @var array<string, array<string, array<Route>>> */
    private array $routeBuckets = [];     // [METHOD][first|*] => Route[] for performance
    /** @var array<array<string, mixed>> */
    private array $groupStack = [];       // Track nested groups
    /** @var array<array<string>> */
    private array $middlewareStack = [];  // Track group middleware
    /** @var array<string, Route> */
    private array $namedRoutes = [];      // Route name => Route object
    private ?RouteCache $cache = null;
    private ContainerInterface $container;
    private ?AttributeRouteLoader $attributeLoader = null;
    private bool $warnUnprefixedRoutes = false;
    private bool $routesLoadedFromCache = false;
    private ?RouteSwitches $fallbackRouteSwitches = null;
    private readonly HandlerInvoker $invoker;
    private readonly MiddlewarePipeline $pipeline;
    private readonly ResponseNormalizer $normalizer;
    private readonly PreflightCors $preflightCors;

    public function __construct(ContainerInterface $container)
    {
        $this->container = $container;
        $this->invoker = new HandlerInvoker($container);
        $this->normalizer = new ResponseNormalizer();
        $this->pipeline = new MiddlewarePipeline($container, $this->normalizer);
        $this->preflightCors = new PreflightCors($container);
        if ($container->has(ApplicationContext::class)) {
            $this->cache = new RouteCache($container->get(ApplicationContext::class));
        } else {
            $this->cache = null;
        }

        // Try to load cached routes
        if ($this->cache !== null) {
            $cached = $this->cache->load();
            if ($cached !== null) {
                $hydrator = new CachedRouteHydrator();
                $this->staticRoutes = $hydrator->staticRoutes($this, $cached['static']);
                $this->dynamicRoutes = $hydrator->dynamicRoutes($this, $cached['dynamic']);
                $this->rebuildRouteBuckets();
                $this->routesLoadedFromCache = true;
            }
        }
    }

    // HTTP method shortcuts
    public function get(string $path, mixed $handler): Route
    {
        return $this->add('GET', $path, $handler);
    }

    public function post(string $path, mixed $handler): Route
    {
        return $this->add('POST', $path, $handler);
    }

    public function put(string $path, mixed $handler): Route
    {
        return $this->add('PUT', $path, $handler);
    }

    public function delete(string $path, mixed $handler): Route
    {
        return $this->add('DELETE', $path, $handler);
    }

    public function head(string $path, mixed $handler): Route
    {
        return $this->add('HEAD', $path, $handler);
    }

    public function patch(string $path, mixed $handler): Route
    {
        return $this->add('PATCH', $path, $handler);
    }

    // Registers an explicit OPTIONS handler. Note: by default dispatch() answers
    // OPTIONS automatically for CORS preflight; an explicit route registered here
    // takes precedence over that automatic handling for the matched path.
    public function options(string $path, mixed $handler): Route
    {
        return $this->add('OPTIONS', $path, $handler);
    }

    // Core route registration
    private function add(string $method, string $path, mixed $handler): Route
    {
        // Normalize method and path once
        $method = strtoupper($method);
        $path = '/' . ltrim($path, '/');

        // Apply group prefixes
        $path = $this->applyGroupPrefix($path);
        $this->warnOnUnprefixedRoute($path);

        // Create route with back-reference for named route registration
        $route = new Route($this, $method, $path, $handler);

        // Apply group middleware
        $groupMiddleware = $this->getCurrentGroupMiddleware();
        if (count($groupMiddleware) > 0) {
            $route->middleware($groupMiddleware);
        }

        // Store efficiently based on type
        if (!str_contains($path, '{')) {
            // Static route - O(1) lookup with duplicate protection
            $key = $method . ':' . $path;
            if (isset($this->staticRoutes[$key])) {
                if ($this->routesLoadedFromCache) {
                    // Routes were pre-loaded from cache; allow extensions and
                    // route files to overwrite with the fresh definition.
                    $this->staticRoutes[$key] = $route;
                    return $route;
                }
                throw new \LogicException("Route already defined for {$key}");
            }
            $this->staticRoutes[$key] = $route;
        } else {
            // Dynamic route - requires pattern matching with bucketing
            if ($this->routesLoadedFromCache) {
                // Replace any cached route with the same method+path so the
                // fresh definition wins and no duplicates accumulate.
                $this->replaceDynamicRoute($method, $path, $route);
            } else {
                $this->dynamicRoutes[$method][] = $route;

                // Add to performance buckets
                $firstSegment = $this->firstSegment($path) ?? '*';
                $this->routeBuckets[$method][$firstSegment][] = $route;
            }
        }

        return $route;
    }

    public function enableUnprefixedRouteWarnings(bool $enabled): void
    {
        $this->warnUnprefixedRoutes = $enabled;
    }

    private function warnOnUnprefixedRoute(string $path): void
    {
        if (!$this->warnUnprefixedRoutes) {
            return;
        }

        if ((bool) config($this->getContext(), 'app.dev_mode', false) !== true) {
            return;
        }

        if (!function_exists('api_prefix')) {
            return;
        }

        $prefix = api_prefix($this->getContext());
        if ($prefix === '') {
            return;
        }

        if ($path === $prefix || str_starts_with($path, rtrim($prefix, '/') . '/')) {
            return;
        }

        if ((bool) config($this->getContext(), 'app.warn_unprefixed_routes', false) !== true) {
            return;
        }

        FrameworkLogger::for($this->getContext())->warning('[Router] Unprefixed route registered', [
            'path' => $path,
            'expected_prefix' => $prefix,
        ]);
    }

    // Apply group prefixes from nested groups
    private function applyGroupPrefix(string $path): string
    {
        $prefix = '';
        foreach ($this->groupStack as $group) {
            $groupPrefix = rtrim($group['prefix'] ?? '', '/');
            if ($groupPrefix !== '') {
                $prefix .= '/' . ltrim($groupPrefix, '/');
            }
        }
        $fullPath = '/' . ltrim($path, '/');
        $result = rtrim($prefix . $fullPath, '/');
        return $result !== '' ? $result : '/';
    }

    // Get current middleware stack from all nested groups
    /**
     * @return array<string>
     */
    private function getCurrentGroupMiddleware(): array
    {
        $middleware = [];
        foreach ($this->middlewareStack as $groupMiddleware) {
            $middleware = array_merge($middleware, (array) $groupMiddleware);
        }
        return $middleware;
    }

    /**
     * Replace a cached dynamic route with a fresh definition, or append if new.
     */
    private function replaceDynamicRoute(string $method, string $path, Route $route): void
    {
        $replaced = false;
        foreach ($this->dynamicRoutes[$method] ?? [] as $i => $existing) {
            if ($existing->getPath() === $path) {
                $this->dynamicRoutes[$method][$i] = $route;
                $replaced = true;
                break;
            }
        }
        if (!$replaced) {
            $this->dynamicRoutes[$method][] = $route;
        }

        // Rebuild the affected bucket
        $firstSegment = $this->firstSegment($path) ?? '*';
        if (isset($this->routeBuckets[$method][$firstSegment])) {
            $bucket = &$this->routeBuckets[$method][$firstSegment];
            $bucketReplaced = false;
            foreach ($bucket as $i => $existing) {
                if ($existing->getPath() === $path) {
                    $bucket[$i] = $route;
                    $bucketReplaced = true;
                    break;
                }
            }
            if (!$bucketReplaced) {
                $bucket[] = $route;
            }
        } else {
            $this->routeBuckets[$method][$firstSegment][] = $route;
        }
    }

    // Get first segment for route bucketing performance optimization
    private function firstSegment(string $path): ?string
    {
        $trimmed = trim($path, '/');
        if ($trimmed === '') {
            return null;
        }

        $segment = strtok($trimmed, '/');
        // Parameterized first segment goes to wildcard bucket
        return (str_contains($segment, '{') ? '*' : $segment);
    }

    /**
     * Rebuild dynamic route buckets from current dynamic routes.
     */
    private function rebuildRouteBuckets(): void
    {
        $this->routeBuckets = [];

        foreach ($this->dynamicRoutes as $method => $routes) {
            foreach ($routes as $route) {
                $firstSegment = $this->firstSegment($route->getPath()) ?? '*';
                $this->routeBuckets[$method][$firstSegment][] = $route;
            }
        }
    }

    // Fast route matching with proper HTTP semantics
    /**
     * @return array{route: Route, params: array<string, string>}|array{
     *     route: null,
     *     params: array{},
     *     allowed_methods: array<string>
     * }|null
     */
    public function match(Request $request): ?array
    {
        $path = $request->getPathInfo();
        $method = strtoupper($request->getMethod());

        // Normalize path
        $path = '/' . ltrim(rawurldecode($path), '/');
        $path = rtrim($path, '/');
        $path = $path !== '' ? $path : '/';

        // 1. Try static routes first (fastest)
        $key = $method . ':' . $path;
        if (isset($this->staticRoutes[$key])) {
            return [
                'route' => $this->staticRoutes[$key],
                'params' => []
            ];
        }

        // 2. No exact static hit — try dynamic routes, bucketed by first segment.
        // Precedence is NOT a specificity sort; it comes from two things:
        //   (a) Static routes already won above (step 1), so e.g. a static
        //       /users/me beats a dynamic /users/{id} regardless of order.
        //   (b) Routes whose first segment is a literal live in that segment's
        //       bucket; routes whose first segment is a parameter live in the
        //       '*' bucket. We try the literal-segment bucket before '*', so
        //       /users/{id} beats /{resource}/{id} for a request to /users/5.
        // WITHIN a single bucket there is NO ranking — routes are tried in
        // registration order, so for two overlapping dynamic patterns with the
        // same first segment (e.g. /posts/{id}/edit vs /posts/{id}/{action}),
        // register the more specific one FIRST or it will not be reached.
        $segments = explode('/', trim($path, '/'));
        $firstSegment = $segments[0] ?? '';

        $candidates = array_merge(
            $this->routeBuckets[$method][$firstSegment] ?? [],
            $this->routeBuckets[$method]['*'] ?? [] // Parameter-first-segment bucket
        );

        foreach ($candidates as $route) {
            $params = $route->match($path);
            if ($params !== null) {
                return [
                    'route' => $route,
                    'params' => $params
                ];
            }
        }

        // 3. Check if path exists with different method (for 405 response)
        $allowedMethods = $this->getAllowedMethods($path);
        if (count($allowedMethods) > 0) {
            return [
                'route' => null,
                'params' => [],
                'allowed_methods' => $allowedMethods
            ];
        }

        return null;
    }

    // Get allowed methods for a path (for 405 responses)
    /**
     * @return array<string>
     */
    private function getAllowedMethods(string $path): array
    {
        $allowed = [];

        // Check static routes
        foreach ($this->staticRoutes as $key => $route) {
            [$method, $routePath] = explode(':', $key, 2);
            if ($routePath === $path) {
                $allowed[] = $method;
            }
        }

        // Check dynamic routes
        foreach ($this->dynamicRoutes as $method => $routes) {
            foreach ($routes as $route) {
                if ($route->match($path) !== null) {
                    $allowed[] = $method;
                }
            }
        }

        // Auto-map HEAD to GET
        if (in_array('GET', $allowed, true) && !in_array('HEAD', $allowed, true)) {
            $allowed[] = 'HEAD';
        }

        return array_unique($allowed);
    }

    // Whether an explicit OPTIONS route is registered for this request. When one
    // exists, dispatch() lets it handle the request instead of returning the
    // automatic CORS preflight response.
    private function hasExplicitOptionsRoute(Request $request): bool
    {
        $match = $this->match($request);

        return $match !== null && ($match['route'] ?? null) !== null;
    }

    // Group support with middleware
    /**
     * @param array<string, mixed> $attributes
     */
    public function group(array $attributes, callable $callback): void
    {
        $this->groupStack[] = $attributes;

        // Track middleware for this group
        if (isset($attributes['middleware'])) {
            $this->middlewareStack[] = (array)$attributes['middleware'];
        } else {
            $this->middlewareStack[] = [];
        }

        try {
            $callback($this);
        } finally {
            array_pop($this->groupStack);
            array_pop($this->middlewareStack);
        }
    }

    /**
     * Create a versioned API route group
     *
     * Routes defined within this group will be prefixed with the API version
     * (e.g., /api/v1/users) and have the version negotiation middleware applied.
     *
     * @param string $version API version (e.g., '1', '2', 'v1')
     * @param callable $routes Route definition callback
     * @param array<string, mixed> $options Additional group options (prefix, middleware, etc.)
     */
    public function apiVersion(string $version, callable $routes, array $options = []): void
    {
        $version = ltrim($version, 'vV');

        $config = function_exists('config') ? (array) config($this->getContext(), 'api.versioning', []) : [];
        $strategy = (string) ($config['strategy'] ?? 'url_prefix');
        $apiPrefix = (string) ($config['prefix'] ?? '/api');

        $groupAttributes = $options;

        // Apply version prefix based on strategy
        if ($strategy === 'url_prefix') {
            $existingPrefix = isset($options['prefix']) ? rtrim((string) $options['prefix'], '/') : '';
            $groupAttributes['prefix'] = rtrim($apiPrefix, '/') . '/v' . $version . $existingPrefix;
        } else {
            // For other strategies (header, query, accept), just use the base prefix
            $groupAttributes['prefix'] = $options['prefix'] ?? $apiPrefix;
        }

        // Add version negotiation middleware
        $existingMiddleware = isset($options['middleware']) ? (array) $options['middleware'] : [];
        $groupAttributes['middleware'] = array_merge(['api_version'], $existingMiddleware);

        // Store version metadata for the group
        $groupAttributes['_api_version'] = $version;

        $this->group($groupAttributes, $routes);
    }

    /**
     * Get API version from current route group stack
     *
     * @return string|null The API version or null if not in a versioned group
     */
    public function getCurrentApiVersion(): ?string
    {
        foreach (array_reverse($this->groupStack) as $group) {
            if (isset($group['_api_version'])) {
                return (string) $group['_api_version'];
            }
        }
        return null;
    }

    public function dispatch(Request $request): Response
    {
        $originalMethod = $request->getMethod();

        // Handle OPTIONS for CORS (before any processing). An explicitly
        // registered OPTIONS route takes precedence: if one matches this path,
        // skip the automatic CORS responder and let the route's handler run.
        if ($originalMethod === 'OPTIONS' && !$this->hasExplicitOptionsRoute($request)) {
            $path = '/' . ltrim(rawurldecode($request->getPathInfo()), '/');
            $path = rtrim($path, '/');
            $path = $path !== '' ? $path : '/';
            $allowedMethods = $this->getAllowedMethods($path);

            if (count($allowedMethods) > 0) {
                // Get comprehensive CORS headers from centralized configuration
                $corsHeaders = $this->preflightCors->headers($request, $allowedMethods);

                return new Response('', 204, array_merge([
                    'Allow' => implode(', ', $allowedMethods),
                    'Content-Type' => 'text/plain'
                ], $corsHeaders));
            }
        }

        // Handle HEAD requests by mapping to GET
        if ($originalMethod === 'HEAD') {
            $request = $request->duplicate();
            $request->setMethod('GET');
        }

        // Match route
        $match = $this->match($request);

        if ($match === null) {
            // Standardize 404 as JSON error response
            return ApiResponse::error('Not Found', ApiResponse::HTTP_NOT_FOUND);
        }

        // Handle 405 Method Not Allowed
        if ($match['route'] === null && isset($match['allowed_methods'])) {
            // Standardize 405 as JSON error and include Allow header
            $resp = ApiResponse::error(
                'Method Not Allowed',
                ApiResponse::HTTP_METHOD_NOT_ALLOWED,
                ['allowed_methods' => $match['allowed_methods']]
            );
            $resp->headers->set('Allow', implode(', ', $match['allowed_methods']));
            return $resp;
        }

        $route = $match['route'];
        $params = $match['params'];

        // Expose the matched route and params to middleware via the request
        // attributes bag, so middleware can read route-level metadata (e.g.
        // #[RequireScope] config, #[RateLimit] config) without re-resolving.
        $request->attributes->set('_route', $route);
        $request->attributes->set('_route_params', $params);
        $handlerMeta = HandlerInvoker::meta($route->getHandler());
        if ($handlerMeta !== null) {
            $request->attributes->set('handler_meta', $handlerMeta);
        }

        // Build middleware pipeline (with caching)
        $pipeline = $this->pipeline->for($route);

        // Create controller invoker with proper parameter resolution
        $invoker = $this->invoker->invoker($route->getHandler(), $params, $request);

        // Status used when enveloping a ResponseData return value (200 unless #[ResponseStatus]).
        $successStatus = $this->invoker->successStatus($route->getHandler());

        // Execute through middleware or directly
        if ($pipeline !== []) {
            $response = $this->pipeline->run($request, $pipeline, $invoker, $successStatus);
        } else {
            $response = $this->normalizer->normalize($invoker(), $successStatus);
        }

        // Handle HEAD requests (remove body but keep headers). BinaryFileResponse rejects
        // setContent() with anything but null, so swap it for a body-less Response that
        // preserves the status and headers — HEAD must never 500 or stream a body.
        if ($originalMethod === 'HEAD') {
            if ($response instanceof BinaryFileResponse) {
                $stripped = new Response('', $response->getStatusCode());
                $stripped->headers->replace($response->headers->all());
                $response = $stripped;
            } else {
                $response->setContent('');
            }
        }

        return $response;
    }

    // URL Generation

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $query
     */
    public function url(string $name, array $params = [], array $query = []): string
    {
        if (!isset($this->namedRoutes[$name])) {
            throw new \InvalidArgumentException("Route '{$name}' not found");
        }

        return $this->namedRoutes[$name]->generateUrl($params, $query);
    }

    // Register named route (called automatically when Route::name() is used)
    public function registerNamedRoute(string $name, Route $route): void
    {
        if (isset($this->namedRoutes[$name])) {
            throw new \InvalidArgumentException("Route name '{$name}' already exists");
        }

        $this->namedRoutes[$name] = $route;
    }

    // Get all routes (for cache/compiler)
    /**
     * @return array<string, Route>
     */
    public function getStaticRoutes(): array
    {
        return $this->staticRoutes;
    }
    /**
     * @return array<string, array<Route>>
     */
    public function getDynamicRoutes(): array
    {
        return $this->dynamicRoutes;
    }
    /**
     * @return array<string, Route>
     */
    public function getNamedRoutes(): array
    {
        return $this->namedRoutes;
    }

    /**
     * Whether the route table was reconstructed from the compiled route cache.
     *
     * Routes hydrated from cache lose closure handlers and their route name
     * (per-route rate limit / fields / scope / version config is restored), which is why add()
     * lets a later registration of the same method+path overwrite the hydrated
     * entry instead of rejecting it as a duplicate.
     */
    public function wasLoadedFromCache(): bool
    {
        return $this->routesLoadedFromCache;
    }

    // Get all routes for CLI RouteListCommand
    /**
     * @return array<array<string, mixed>>
     */
    public function getAllRoutes(): array
    {
        $allRoutes = [];

        // Add static routes
        foreach ($this->staticRoutes as $key => $route) {
            [$method, $path] = explode(':', $key, 2);
            $allRoutes[] = [
                'method' => $method,
                'path' => $path,
                'handler' => $route->getHandler(),
                'middleware' => $route->getMiddleware(),
                'name' => $route->getName(),
                'type' => 'static'
            ];
        }

        // Add dynamic routes
        foreach ($this->dynamicRoutes as $method => $routes) {
            foreach ($routes as $route) {
                $allRoutes[] = [
                    'method' => $method,
                    'path' => $route->getPath(),
                    'handler' => $route->getHandler(),
                    'middleware' => $route->getMiddleware(),
                    'name' => $route->getName(),
                    'type' => 'dynamic'
                ];
            }
        }

        // Sort by path for consistent CLI output
        usort($allRoutes, fn($a, $b) => $a['path'] <=> $b['path']);

        return $allRoutes;
    }

    /**
     * Scan directory for attribute-based routes
     *
     * @param string|array<string> $directories
     */
    public function discover(string|array $directories): self
    {
        if ($this->attributeLoader === null) {
            $this->attributeLoader = new AttributeRouteLoader($this);
        }

        foreach ((array) $directories as $directory) {
            $this->attributeLoader->scanDirectory($directory);
        }

        return $this;
    }

    /**
     * Register a specific controller class
     */
    public function controller(string $controllerClass): self
    {
        if ($this->attributeLoader === null) {
            $this->attributeLoader = new AttributeRouteLoader($this);
        }

        $this->attributeLoader->processClass($controllerClass);

        return $this;
    }

    public function getContext(): ApplicationContext
    {
        return $this->container->get(ApplicationContext::class);
    }

    /**
     * Register the routes in `$routes` only when the route switch `$configKey` is on
     * ({@see RouteSwitches}). The switch must have been declared, normally with
     * ServiceProvider::declareRouteSwitch() in register().
     *
     * @param callable(Router): void $routes
     * @throws \LogicException when `$configKey` is not a declared route switch
     */
    public function whenEnabled(string $configKey, callable $routes): void
    {
        if ($this->routeSwitchEnabled($configKey)) {
            $routes($this);
        }
    }

    /**
     * Whether the declared route switch `$configKey` is on; for route files that need the value
     * itself (an `if` around several groups).
     *
     * @throws \LogicException when `$configKey` is not a declared route switch
     */
    public function routeSwitchEnabled(string $configKey): bool
    {
        return $this->routeSwitches()->enabled($configKey);
    }

    /**
     * The container's registry; a container without one (a hand-built container, as in tests)
     * gets a private registry with the framework's and the application's switches. That fallback is resolved
     * after this Router was built, so its values are not part of a cached table's signature:
     * applications always resolve the Router from the container, whose factory freezes the
     * shared registry first.
     */
    private function routeSwitches(): RouteSwitches
    {
        if ($this->container->has(RouteSwitches::class)) {
            return $this->container->get(RouteSwitches::class);
        }

        return $this->fallbackRouteSwitches ??= RouteSwitches::forContext($this->getContext());
    }
}
