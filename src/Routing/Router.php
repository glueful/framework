<?php

declare(strict_types=1);

namespace Glueful\Routing;

use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\{Request, Response, JsonResponse, StreamedResponse, BinaryFileResponse};
use Glueful\Auth\Attributes\{RequiresPermission, RequiresRole};
use Glueful\Routing\Internal\Psr15MiddlewareResolverTrait;
use Psr\Http\Server\MiddlewareInterface as Psr15Middleware;
use Glueful\Http\Cors;
use Glueful\Http\Response as ApiResponse;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Logging\FrameworkLogger;
use Glueful\Support\FieldSelection\FieldSelector;
use Glueful\Controllers\BaseController;

class Router
{
    use Psr15MiddlewareResolverTrait;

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
    /** @var array<int, array<string>> */
    private array $pipelineCache = [];    // spl_object_id(Route) => cached middleware
    /** @var array<string, \ReflectionFunction|\ReflectionMethod> */
    private array $reflectionCache = [];  // Cache reflection results
    private ?RouteCache $cache = null;
    private ContainerInterface $container;
    private ?AttributeRouteLoader $attributeLoader = null;
    private bool $warnUnprefixedRoutes = false;
    private bool $routesLoadedFromCache = false;
    private ?RouteSwitches $fallbackRouteSwitches = null;

    public function __construct(ContainerInterface $container)
    {
        $this->container = $container;
        if ($container->has(ApplicationContext::class)) {
            $this->cache = new RouteCache($container->get(ApplicationContext::class));
        } else {
            $this->cache = null;
        }

        // Try to load cached routes
        if ($this->cache !== null) {
            $cached = $this->cache->load();
            if ($cached !== null) {
                $this->staticRoutes = $this->reconstructStaticRoutes($cached['static']);
                $this->dynamicRoutes = $this->reconstructDynamicRoutes($cached['dynamic']);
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
    private function buildCorsHeaders(Request $request, array $allowedMethods): array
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
        $config = config($this->getContext(), 'cors', []);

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
                $corsHeaders = $this->buildCorsHeaders($request, $allowedMethods);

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
        $handlerMeta = $this->handlerMeta($route->getHandler());
        if ($handlerMeta !== null) {
            $request->attributes->set('handler_meta', $handlerMeta);
        }

        // Build middleware pipeline (with caching)
        $pipeline = $this->buildMiddlewarePipeline($route);

        // Create controller invoker with proper parameter resolution
        $invoker = $this->createControllerInvoker($route->getHandler(), $params, $request);

        // Status used when enveloping a ResponseData return value (200 unless #[ResponseStatus]).
        $successStatus = $this->responseStatusFor($route->getHandler());

        // Execute through middleware or directly
        if ($pipeline !== []) {
            $response = $this->executeWithMiddleware($request, $pipeline, $invoker, $successStatus);
        } else {
            $response = $this->normalizeResponse($invoker(), $successStatus);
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

    /**
     * @param array<string, string> $params
     */
    private function createControllerInvoker(mixed $handler, array $params, Request $request): callable
    {
        return function () use ($handler, $params, $request) {
            // Use cached reflection for performance - FIXED: now actually uses cache
            $reflection = $this->getReflection($handler);
            $args = $this->resolveMethodParameters($reflection, $request, $params);

            // Array controller [Class, 'method']
            if (is_array($handler)) {
                [$class, $method] = $handler;
                $instance = $this->controllerFor($class, $request);
                return $reflection->invokeArgs($instance, $args);
            }

            // Closure (fixed invocation)
            if ($handler instanceof \Closure) {
                return $reflection->invokeArgs($args);
            }

            // String callable "Class::method"
            if (is_string($handler) && str_contains($handler, '::')) {
                [$class, $method] = explode('::', $handler, 2);
                $instance = $this->controllerFor($class, $request);
                return $reflection->invokeArgs($instance, $args);
            }

            // Invokable class
            if (is_string($handler) && class_exists($handler)) {
                $instance = $this->controllerFor($handler, $request);
                return $reflection->invokeArgs($instance, $args);
            }

            throw new \RuntimeException('Invalid handler type: ' . gettype($handler));
        };
    }

    /**
     * @return array{class:string,method?:string}|null
     */
    private function handlerMeta(mixed $handler): ?array
    {
        if (is_array($handler) && isset($handler[0], $handler[1]) && is_string($handler[1])) {
            $class = is_object($handler[0]) ? $handler[0]::class : $handler[0];
            if (is_string($class) && $class !== '') {
                return ['class' => $class, 'method' => $handler[1]];
            }
        }

        if (is_string($handler) && str_contains($handler, '::')) {
            [$class, $method] = explode('::', $handler, 2);
            if ($class !== '' && $method !== '') {
                return ['class' => $class, 'method' => $method];
            }
        }

        if (is_string($handler) && class_exists($handler)) {
            return ['class' => $handler, 'method' => '__invoke'];
        }

        return null;
    }

    // Cached reflection lookup for performance
    private function getReflection(mixed $handler): \ReflectionFunction|\ReflectionMethod
    {
        $key = match (true) {
            // $handler[0] may be an object (instance handler); derive its class for the
            // cache key rather than stringifying the object (which would throw).
            is_array($handler) => (is_object($handler[0]) ? $handler[0]::class : $handler[0]) . '::' . $handler[1],
            is_string($handler) && str_contains($handler, '::') => $handler,
            is_string($handler) && class_exists($handler) => $handler . '::__invoke',
            // Prefixed: a bare numeric-string key would be silently cast to int by PHP.
            default => 'closure_' . spl_object_id($handler) // For closures and other callables
        };

        if (isset($this->reflectionCache[$key])) {
            return $this->reflectionCache[$key];
        }

        if (is_array($handler)) {
            [$class, $method] = $handler;
            return $this->reflectionCache[$key] = new \ReflectionMethod($class, $method);
        }

        if ($handler instanceof \Closure) {
            return $this->reflectionCache[$key] = new \ReflectionFunction($handler);
        }

        if (is_string($handler) && str_contains($handler, '::')) {
            [$class, $method] = explode('::', $handler, 2);
            return $this->reflectionCache[$key] = new \ReflectionMethod($class, $method);
        }

        if (is_string($handler) && class_exists($handler)) {
            return $this->reflectionCache[$key] = new \ReflectionMethod($handler, '__invoke');
        }

        throw new \RuntimeException("Unable to reflect handler: " . gettype($handler));
    }

    /**
     * Resolve the success HTTP status used to envelope a ResponseData return value.
     *
     * Returns 200 unless the handler method declares a #[ResponseStatus]. Only the
     * reflection resolution is guarded (a closure/unresolvable handler → 200); the
     * attribute's own 2xx validation is allowed to throw (fail loud for that route).
     */
    private function responseStatusFor(mixed $handler): int
    {
        try {
            $reflection = $this->getReflection($handler);
        } catch (\Throwable) {
            return 200;
        }

        if ($reflection instanceof \ReflectionMethod) {
            $attributes = $reflection->getAttributes(\Glueful\Routing\Attributes\ResponseStatus::class);
            if ($attributes !== []) {
                // newInstance() runs the attribute constructor: a malformed (non-2xx)
                // #[ResponseStatus] throws InvalidArgumentException here, by design.
                return $attributes[0]->newInstance()->status;
            }
        }

        return 200;
    }

    // Robust parameter resolution with type casting and DI
    /**
     * @param array<string, string> $params
     * @return array<mixed>
     */
    private function resolveMethodParameters(
        \ReflectionFunction|\ReflectionMethod $reflection,
        Request $request,
        array $params
    ): array {
        $args = [];

        foreach ($reflection->getParameters() as $param) {
            $type = $param->getType();
            $name = $param->getName();

            // Try type-based injection first (DI)
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                $typeName = $type->getName();

                // Inject Request and related objects
                if ($typeName === Request::class || is_subclass_of($typeName, Request::class)) {
                    $args[] = $request;
                    continue;
                }

                // Hydrate + validate a typed request DTO from the JSON body (BEFORE container
                // resolution, so a RequestData class is never treated as a service).
                // v1: JSON body only, no form fallback.
                if (is_a($typeName, \Glueful\Validation\Contracts\RequestData::class, true)) {
                    $raw = (string) $request->getContent();
                    if ($raw === '') {
                        $body = [];
                    } else {
                        $decoded = json_decode($raw, true);
                        if (!is_array($decoded)) {
                            throw \Glueful\Validation\ValidationException::forField('body', 'Invalid JSON body.');
                        }
                        $body = $decoded;
                    }
                    $args[] = $this->requestDataHydrator()->hydrate(
                        $typeName,
                        $body,
                        $params,
                        $request->query->all(),
                    );
                    continue;
                }

                // Inject FieldSelector from request attributes or create from request
                if ($typeName === FieldSelector::class) {
                    $selector = $request->attributes->get(FieldSelector::class);
                    if ($selector === null) {
                        // No field_selection middleware on this route: build one with the app's limits.
                        $selector = $this->defaultFieldSelector($request);
                    }
                    $args[] = $selector;
                    continue;
                }

                // Inject Projector from container
                if ($typeName === \Glueful\Support\FieldSelection\Projector::class) {
                    $args[] = $this->container->get($typeName);
                    continue;
                }

                // Inject from container
                if ($this->container->has($typeName)) {
                    $args[] = $this->container->get($typeName);
                    continue;
                }

                // Try to instantiate if it's a concrete class
                if (class_exists($typeName)) {
                    try {
                        $args[] = $this->container->get($typeName);
                        continue;
                    } catch (\Exception) {
                        // Fall through to parameter injection
                    }
                }
            }

            // Try route parameter injection by name
            if (isset($params[$name])) {
                $value = $params[$name];

                // Cast to declared type
                if ($type instanceof \ReflectionNamedType && $type->isBuiltin()) {
                    $value = $this->castParameter($value, $type);
                }

                $args[] = $value;
                continue;
            }

            // Use default value if available
            if ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();
                continue;
            }

            // Parameter couldn't be resolved
            throw new \RuntimeException("Cannot resolve parameter '{$name}' for handler");
        }

        return $args;
    }

    /**
     * Resolve the request DTO hydrator (from the container if registered, else construct it).
     * The hydrator is stateless, so a fresh instance is safe.
     */
    private function requestDataHydrator(): \Glueful\Validation\RequestDataHydrator
    {
        if ($this->container->has(\Glueful\Validation\RequestDataHydrator::class)) {
            /** @var \Glueful\Validation\RequestDataHydrator $h */
            $h = $this->container->get(\Glueful\Validation\RequestDataHydrator::class);
            return $h;
        }

        return new \Glueful\Validation\RequestDataHydrator();
    }

    // Cast parameter values to declared types
    private function castParameter(mixed $value, \ReflectionType $type): mixed
    {
        $typeName = $type instanceof \ReflectionNamedType ? $type->getName() : 'mixed';

        return match ($typeName) {
            'int' => (int) $value,
            'float' => (float) $value,
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'string' => (string) $value,
            default => $value // Keep as-is for objects and other types
        };
    }

    // Build middleware pipeline with caching
    /**
     * @return array<string>
     */
    private function buildMiddlewarePipeline(Route $route): array
    {
        $routeId = spl_object_id($route);

        if (isset($this->pipelineCache[$routeId])) {
            return $this->pipelineCache[$routeId];
        }

        $middleware = $route->getMiddleware();

        // A route-level rate limit (->rateLimit() builder or #[RateLimit]) is only enforced by
        // the rate limiter middleware; attach it once unless the route already carries it under
        // any of its names (incl. "rate_limit:..." string params, which the stored config overrides).
        if (
            $route->getRateLimitConfig() !== []
            && !$this->pipelineHasMiddleware($middleware, [
                'rate_limit',
                'enhanced_rate_limit',
                \Glueful\Api\RateLimiting\Middleware\EnhancedRateLimiterMiddleware::class,
            ])
        ) {
            $middleware[] = 'rate_limit';
        }

        // #[Fields] (route fields config) is only applied by the field selection middleware.
        if (
            $route->getFieldsConfig() !== null
            && !$this->pipelineHasMiddleware($middleware, [
                'field_selection',
                \Glueful\Routing\Middleware\FieldSelectionMiddleware::class,
            ])
        ) {
            $middleware[] = 'field_selection';
        }

        if (!in_array('gate_permissions', $middleware, true) && $this->handlerHasGateAttributes($route->getHandler())) {
            $middleware[] = 'gate_permissions';
        }

        $this->pipelineCache[$routeId] = $middleware;

        return $middleware;
    }

    /**
     * True when the pipeline already contains one of $names (compared on the bare name, so
     * "rate_limit:100,60" matches "rate_limit").
     *
     * @param array<mixed> $middleware
     * @param array<string> $names
     */
    private function pipelineHasMiddleware(array $middleware, array $names): bool
    {
        foreach ($middleware as $entry) {
            if (is_string($entry) && in_array(explode(':', $entry, 2)[0], $names, true)) {
                return true;
            }
        }

        return false;
    }

    private function handlerHasGateAttributes(mixed $handler): bool
    {
        $meta = $this->handlerMeta($handler);
        if ($meta === null) {
            return false;
        }

        $metaClass = $meta['class'];
        if (!is_string($metaClass) || !class_exists($metaClass)) {
            return false;
        }

        $class = new \ReflectionClass($metaClass);

        $methodName = $meta['method'] ?? null;
        $seenMethods = [];

        do {
            foreach ([RequiresPermission::class, RequiresRole::class] as $attribute) {
                if (count($class->getAttributes($attribute)) > 0) {
                    return true;
                }
            }

            if ($methodName !== null && $class->hasMethod($methodName)) {
                $method = $class->getMethod($methodName);
                $methodKey = $method->getDeclaringClass()->getName() . '::' . $method->getName();
                if (!isset($seenMethods[$methodKey])) {
                    $seenMethods[$methodKey] = true;
                    foreach ([RequiresPermission::class, RequiresRole::class] as $attribute) {
                        if (count($method->getAttributes($attribute)) > 0) {
                            return true;
                        }
                    }
                }
            }

            $class = $class->getParentClass();
        } while ($class !== false);

        return false;
    }

    // Execute request through middleware pipeline
    /**
     * @param array<string> $middlewareStack
     */
    private function executeWithMiddleware(
        Request $request,
        array $middlewareStack,
        callable $core,
        int $successStatus = 200
    ): Response {
        $next = $core;

        // Build pipeline inside-out to minimize allocations
        for ($i = count($middlewareStack) - 1; $i >= 0; $i--) {
            $middleware = $this->resolveMiddleware($middlewareStack[$i]);
            $next = fn(Request $req) => $middleware($req, $next);
        }

        return $this->normalizeResponse($next($request), $successStatus);
    }

    // Resolve middleware from container with parameter support
    private function resolveMiddleware(string|callable $middleware): callable
    {
        // Only pass through closures/array callables. String names (e.g., 'auth')
        // should be resolved via the container, even if a global function exists.
        if (is_callable($middleware) && !is_string($middleware)) {
            return $middleware;
        }

        // Support "name:param1,param2" format
        [$name, $args] = array_pad(explode(':', $middleware, 2), 2, null);
        if (!is_string($name) || $name === '') {
            throw new \RuntimeException("Invalid middleware reference: {$middleware}");
        }
        $params = $args !== null && $args !== '' ? array_map('trim', explode(',', $args)) : [];

        // Get middleware instance from container
        $instance = $this->container->get($name);

        // Attempt PSR-15 auto-adaptation if enabled
        $httpConfig = (array) config($this->getContext(), 'http', []);
        $maybe = $this->maybeWrapPsr15Middleware($instance, $httpConfig);

        if (is_callable($maybe)) {
            // PSR-15 adapted: wrapper expects only (Request, callable)
            return function (Request $req, callable $next) use ($maybe) {
                return $maybe($req, $next);
            };
        }

        // If PSR-15 was detected but not wrapped (auto_detect disabled or missing bridge),
        // decide based on strict flag: no-op passthrough in non-strict mode, otherwise error.
        if ($maybe instanceof Psr15Middleware) {
            $strict = (bool) (($httpConfig['psr15']['throw_on_missing_bridge'] ?? true));
            if (!$strict) {
                return function (Request $req, callable $next) {
                    return $next($req);
                };
            }
            throw new \RuntimeException(
                'Encountered PSR-15 middleware without adapter. ' .
                'Enable http.psr15.auto_detect or install the PSR-7 bridge.'
            );
        }

        // Fallback: Glueful-native middleware signature with params
        return function (Request $request, callable $next) use ($maybe, $params) {
            // Expect handle(Request $req, callable $next, ...$params): mixed
            return $maybe->handle($request, $next, ...$params);
        };
    }

    private function normalizeResponse(mixed $result, int $successStatus = 200): Response
    {
        // Pass through all Response types unchanged
        if ($result instanceof Response) {
            return $result;
        }

        if (is_string($result)) {
            return new Response($result);
        }

        // A returned response object may carry its own envelope message via
        // HasResponseMessage; otherwise the existing per-status defaults are used.
        $message = $result instanceof \Glueful\Http\Contracts\HasResponseMessage
            ? $result->responseMessage()
            : null;

        // A paginated list renders the flat Glueful pagination envelope. Always 200,
        // matching ApiResponse::paginated() (which has no status parameter) — a
        // #[ResponseStatus] on a PaginatedResponse-returning handler has no effect
        // (a paginated GET is 200 by nature). Use CollectionResponse for a non-200
        // collection success status.
        if ($result instanceof \Glueful\Http\Responses\PaginatedResponse) {
            return ApiResponse::paginated(
                array_values($this->serializeResponseItems($result->items)),
                $result->total,
                $result->page,
                $result->perPage,
                null,
                $message ?? 'Data retrieved successfully',
            );
        }

        // A plain collection renders {success, message, data: [...]} at the success status.
        if ($result instanceof \Glueful\Http\Responses\CollectionResponse) {
            $data = $this->serializeResponseItems($result->items);
            return match ($successStatus) {
                200 => ApiResponse::success($data, $message ?? 'Success'),
                201 => ApiResponse::created($data, $message ?? 'Created successfully'),
                default => new ApiResponse(
                    ['success' => true, 'message' => $message ?? 'Success', 'data' => $data],
                    $successStatus
                ),
            };
        }

        // Envelope a ResponseData DTO into the standard Glueful response with the
        // declared success status. Must precede the generic array/object fallback.
        if ($result instanceof \Glueful\Http\Contracts\ResponseData) {
            $data = (new \Glueful\Serialization\ResponseDataSerializer())->toArray($result);
            return match ($successStatus) {
                200 => ApiResponse::success($data, $message ?? 'Success'),
                201 => ApiResponse::created($data, $message ?? 'Created successfully'),
                // Build the envelope with its final status in one place (preferred
                // over mutating success()).
                default => new ApiResponse(
                    ['success' => true, 'message' => $message ?? 'Success', 'data' => $data],
                    $successStatus
                ),
            };
        }

        // Auto-normalize a returned framework API Resource through its OWN toResponse().
        // The Resource owns its envelope/semantics — do NOT re-wrap it in the
        // ResponseData envelope. Must precede the generic object/array fallback (a
        // ResourceCollection is an iterable object that would otherwise be JSON-encoded
        // raw). Only the known framework Resource types are matched — never an arbitrary
        // object that merely has a toResponse() method. A Resource the controller already
        // turned into a Response is caught by the Response passthrough above. Unlike the
        // PaginatedResponse DTO branch above (always 200), a PaginatedResourceResponse
        // Resource DOES honor #[ResponseStatus] via its own toResponse($status) — the
        // asymmetry is intentional (the Resource owns its status semantics).
        if (
            $result instanceof \Glueful\Http\Resources\JsonResource
            || $result instanceof \Glueful\Http\Resources\ResourceCollection
            || $result instanceof \Glueful\Http\Resources\PaginatedResourceResponse
        ) {
            return $result->toResponse($successStatus);
        }

        if (is_array($result) || is_object($result)) {
            return new JsonResponse($result);
        }

        return new Response((string) $result);
    }

    /**
     * Serialize a list of response items: each ResponseData DTO becomes an array
     * via the serializer; arrays and scalars pass through unchanged. A plain
     * (non-ResponseData) object also passes through as-is and is later encoded by
     * json_encode — so it does NOT get the serializer's enum/DateTime/cycle
     * handling. Wrap such values in a ResponseData DTO if you need that.
     *
     * @param  array<int, mixed> $items
     * @return array<int, mixed>
     */
    private function serializeResponseItems(array $items): array
    {
        $serializer = new \Glueful\Serialization\ResponseDataSerializer();
        return array_map(
            static fn (mixed $item): mixed => $item instanceof \Glueful\Http\Contracts\ResponseData
                ? $serializer->toArray($item)
                : $item,
            $items,
        );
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

    /**
     * Reconstruct Route objects from cached array data
     * @param array<string, array<int, array<string, mixed>>> $cachedDynamic
     * @return array<string, array<int, Route>>
     */
    private function reconstructDynamicRoutes(array $cachedDynamic): array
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
                $route = new Route($this, $method, $path, $handler);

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

    /**
     * Reconstruct static routes from cached array data
     * @param array<string, array<string, mixed>> $cachedStatic
     * @return array<string, Route>
     */
    private function reconstructStaticRoutes(array $cachedStatic): array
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

            $route = new Route($this, $method, $path, $handler);

            if (isset($data['middleware']) && is_array($data['middleware']) && count($data['middleware']) > 0) {
                $route->middleware($data['middleware']);
            }

            $this->applyCachedRouteConfig($route, $data);

            $reconstructed[$key] = $route;
        }

        return $reconstructed;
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

    /**
     * A FieldSelector for a controller that type-hints one on a route without the
     * field_selection middleware. Uses the api.field_selection limits, like the middleware,
     * so an app that lowers maxDepth/maxFields/maxItems is protected here too.
     */
    private function defaultFieldSelector(Request $request): FieldSelector
    {
        $cfg = [];
        if ($this->container->has(ApplicationContext::class)) {
            $context = $this->container->get(ApplicationContext::class);
            if ($context instanceof ApplicationContext) {
                $cfg = (array) config($context, 'api.field_selection', []);
            }
        }

        return FieldSelector::fromRequest(
            $request,
            (bool) ($cfg['strict'] ?? false),
            (int) ($cfg['maxDepth'] ?? 6),
            (int) ($cfg['maxFields'] ?? 200),
            (int) ($cfg['maxItems'] ?? 1000),
        );
    }

    /**
     * Resolve a controller and point it at the request being dispatched. Controllers are
     * shared services, so a BaseController would otherwise keep the first request's
     * request object and user in a long-running worker.
     */
    private function controllerFor(string $class, Request $request): object
    {
        $instance = $this->container->get($class);
        if (!is_object($instance)) {
            throw new \RuntimeException("Controller {$class} did not resolve to an object");
        }
        if ($instance instanceof BaseController) {
            $instance->useRequest($request);
        }

        return $instance;
    }
}
