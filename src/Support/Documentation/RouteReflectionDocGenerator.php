<?php

declare(strict_types=1);

namespace Glueful\Support\Documentation;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Routing\Route;
use Glueful\Routing\Router;

/**
 * Code-first OpenAPI path generator.
 *
 * Derives OpenAPI operations directly from the live {@see Router} route table
 * rather than from PHPDoc/JSON fragments. Each registered {@see Route} becomes a
 * single operation: security is computed from the route's middleware (via the
 * {@see SecuritySchemeRegistry}), path parameters from its param/constraint maps,
 * and a minimal-but-valid response set from its rate-limit/scope configuration.
 *
 * The result is a plain OpenAPI `paths` map that callers merge into a spec via
 * {@see DocGenerator::mergePaths()}. This class assembles each operation (id,
 * summary, tags, security, description) and delegates the rest:
 * {@see ParameterDocBuilder}, {@see RequestBodyDocBuilder}, {@see ResponseDocBuilder}.
 */
final class RouteReflectionDocGenerator
{
    private OperationIdGenerator $operationIds;
    private readonly ParameterDocBuilder $parameters;
    private readonly RequestBodyDocBuilder $requestBodies;
    private readonly ResponseDocBuilder $responses;

    public function __construct(
        private readonly SecuritySchemeRegistry $registry,
        private readonly ?ApplicationContext $context = null,
    ) {
        $this->operationIds = new OperationIdGenerator();
        $this->parameters = new ParameterDocBuilder();
        $this->requestBodies = new RequestBodyDocBuilder();
        $this->responses = new ResponseDocBuilder($context);
    }

    /**
     * Build an OpenAPI `paths` map from every route registered on the router.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function generate(Router $router): array
    {
        // Reset the operationId counters so calling generate() more than once on
        // the same instance does not carry collision suffixes across runs.
        $this->operationIds = new OperationIdGenerator();

        $paths = [];

        foreach ($this->collectRoutes($router) as $route) {
            if (!$this->shouldInclude($route)) {
                continue;
            }

            $path = $route->getPath();
            $verb = strtolower($route->getMethod());
            $paths[$path][$verb] = $this->buildOperation($route);
        }

        return $paths;
    }

    /**
     * Collect every Route object from the static and dynamic route tables.
     *
     * @return list<Route>
     */
    private function collectRoutes(Router $router): array
    {
        $routes = array_values($router->getStaticRoutes());

        foreach ($router->getDynamicRoutes() as $bucket) {
            foreach ($bucket as $route) {
                $routes[] = $route;
            }
        }

        return $routes;
    }

    /**
     * Build a single OpenAPI operation object for a route.
     *
     * @return array<string, mixed>
     */
    private function buildOperation(Route $route): array
    {
        $method = $route->getMethod();
        $path = $route->getPath();
        $name = $route->getName();

        $operationId = $this->operationIds->register(
            ($name !== null && $name !== '')
                ? $this->operationIds->fromRouteName($name)
                : $this->operationIds->fromMethodAndPath($method, $path)
        );

        $security = $this->buildSecurity($route);
        $isSecured = $security !== [];
        $rateLimited = $route->getRateLimitConfig() !== [];

        $apiOperation = HandlerReflector::apiOperation($route->getHandler());

        $summary = $this->deriveSummary($route);
        $tags = [$this->deriveTag($path)];

        if ($apiOperation !== null) {
            if ($apiOperation->summary !== '') {
                $summary = $apiOperation->summary;
            }
            if ($apiOperation->tags !== []) {
                $tags = $apiOperation->tags;
            }
            if ($apiOperation->operationId !== null) {
                $operationId = $apiOperation->operationId;
            }
        }

        $operation = [
            'operationId' => $operationId,
            'summary' => $summary,
            'tags' => $tags,
        ];

        $parameters = $this->parameters->build($route);
        if ($parameters !== []) {
            $operation['parameters'] = $parameters;
        }

        if ($isSecured) {
            $operation['security'] = $security;
        }

        $scopeDescription = $this->buildScopeDescription($route);
        $attributeDescription = $apiOperation !== null ? $apiOperation->description : '';

        // Lead with the hand-authored description; append the auto scope prose so
        // both survive when present. Either alone falls back to existing behavior.
        if ($attributeDescription !== '' && $scopeDescription !== '') {
            $description = $attributeDescription . "\n\n" . $scopeDescription;
        } elseif ($attributeDescription !== '') {
            $description = $attributeDescription;
        } else {
            $description = $scopeDescription;
        }

        if ($description !== '') {
            $operation['description'] = $description;
        }

        if ($apiOperation !== null && $apiOperation->deprecated) {
            $operation['deprecated'] = true;
        }

        $requestBody = $this->requestBodies->build($route, $method);
        if ($requestBody !== null) {
            $operation['requestBody'] = $requestBody;
        }

        $defaults = $this->responses->defaults($isSecured, $rateLimited);

        // Document the success response from a ResponseData return type, slotted
        // BETWEEN the defaults and the attribute overlay so an explicit
        // #[ApiResponse] (applied last) still wins at the same status.
        $inferred = $this->responses->fromReturnType($route->getHandler());
        if ($inferred !== null) {
            foreach ($inferred as $status => $response) {
                // A non-200 inferred success means there is no bare 200 at runtime —
                // drop the vestigial description-only 200 seeded by ResponseDocBuilder::defaults().
                // An explicit #[ApiResponse(200)] is re-added later by the attribute overlay.
                if ((string) $status !== '200') {
                    unset($defaults['200']);
                }
                $defaults[(string) $status] = $response;
            }
        }

        // A handler with a typed RequestData parameter runs validation, so a 422
        // is possible — auto-emit it. Slotted before the attribute overlay so an
        // explicit #[ApiResponse(422)] (applied last) still wins.
        $handlerReflection = HandlerReflector::reflect($route->getHandler());
        if ($handlerReflection !== null && HandlerReflector::requestDataParam($handlerReflection) !== null) {
            $defaults['422'] = $this->responses->validationError();
        }

        $operation['responses'] = $this->responses->mergeAttributeResponses($defaults, $route->getHandler());

        return $operation;
    }

    /**
     * Derive a readable one-line summary for an operation.
     */
    private function deriveSummary(Route $route): string
    {
        $name = $route->getName();
        if ($name !== null && $name !== '') {
            $words = preg_split('/[._\-\/]+/', $name) ?: [];
            $words = array_filter($words, static fn (string $w): bool => $w !== '');
            if ($words !== []) {
                return ucwords(implode(' ', $words));
            }
        }

        return $route->getMethod() . ' ' . $route->getPath();
    }

    /**
     * Derive an OpenAPI tag from the path's first meaningful segment.
     *
     * Skips the configured API prefix (`api.versioning.prefix`, default `/api`) when the path
     * starts with it, then a version segment (e.g. `v1`) and any path parameters, title-casing
     * the result. Without the prefix skip every route under the default `/api/v1` would be
     * tagged "Api". Falls back to "Default" when nothing remains.
     */
    private function deriveTag(string $path): string
    {
        $segments = self::pathSegments($path);

        $prefix = $this->apiPrefixSegments();
        if ($prefix !== [] && array_slice($segments, 0, count($prefix)) === $prefix) {
            $segments = array_slice($segments, count($prefix));
        }

        foreach ($segments as $segment) {
            // Skip path parameters like {id}.
            if (str_starts_with($segment, '{')) {
                continue;
            }
            // Skip a leading version segment like v1, v2, v10.
            if (preg_match('/^v\d+$/', $segment) === 1) {
                continue;
            }
            return ucwords(str_replace(['-', '_'], ' ', $segment));
        }

        return 'Default';
    }

    /** @return list<string> */
    private function apiPrefixSegments(): array
    {
        $prefix = '/api';
        if ($this->context !== null) {
            $configured = config($this->context, 'api.versioning.prefix', '/api');
            $prefix = is_string($configured) ? $configured : '/api';
        }

        return self::pathSegments($prefix);
    }

    /** @return list<string> */
    private static function pathSegments(string $path): array
    {
        return array_values(array_filter(
            explode('/', $path),
            static fn (string $s): bool => $s !== '',
        ));
    }

    /**
     * Compute the OpenAPI security requirement for a route from its middleware.
     *
     * Route middleware may carry runtime parameters (e.g.
     * `require_content_scope:read:content`, `rate_limit:60,1`); these are
     * stripped to their bare name before the registry lookup, which keys on
     * exact middleware names.
     *
     * @return list<array<string, list<string>>>
     */
    private function buildSecurity(Route $route): array
    {
        $bareNames = [];
        foreach ($route->getMiddleware() as $middleware) {
            $bareNames[] = explode(':', $middleware, 2)[0];
        }

        return $this->registry->securityFor($bareNames);
    }

    /**
     * Render the route's required-scope configuration as a description sentence.
     *
     * OpenAPI apiKey schemes cannot carry scopes natively, so required scopes
     * are documented in prose. The outer list is AND; each inner list is OR.
     */
    private function buildScopeDescription(Route $route): string
    {
        $groups = $route->getRequireScopeConfig();
        if ($groups === []) {
            return '';
        }

        $rendered = [];
        foreach ($groups as $orGroup) {
            $scopes = array_values(array_filter($orGroup, static fn (string $s): bool => $s !== ''));
            if ($scopes === []) {
                continue;
            }
            $rendered[] = count($scopes) === 1
                ? $scopes[0]
                : '(' . implode(' OR ', $scopes) . ')';
        }

        if ($rendered === []) {
            return '';
        }

        return 'Requires scope: ' . implode(' AND ', $rendered) . '.';
    }

    /**
     * Decide whether a route should be documented, honouring origin scoping.
     *
     * App routes are always included. Framework routes (`Glueful\…`) require
     * `documentation.sources.include_framework_routes`; extension/vendor routes
     * require `documentation.options.include_extensions`. Both default to true
     * (including when no context is available).
     */
    private function shouldInclude(Route $route): bool
    {
        $origin = self::originOf($this->handlerClass($route->getHandler()));

        return match ($origin) {
            'framework' => $this->flag('documentation.sources.include_framework_routes'),
            'extension' => $this->flag('documentation.options.include_extensions'),
            default => true,
        };
    }

    /**
     * Resolve a fully-qualified controller class name from a route handler, if any.
     *
     * Returns null for closures or handlers whose class cannot be determined.
     */
    private function handlerClass(mixed $handler): ?string
    {
        if (is_array($handler) && isset($handler[0])) {
            $controller = $handler[0];
            if (is_object($controller)) {
                return $controller::class;
            }
            if (is_string($controller)) {
                return $controller;
            }
            return null;
        }

        if (is_string($handler)) {
            // "Class::method" or an invokable class-string.
            return str_contains($handler, '::')
                ? explode('::', $handler, 2)[0]
                : $handler;
        }

        return null;
    }

    /**
     * Classify a handler class by origin: app, framework, or extension.
     *
     * Pure function (no state) so it is directly unit-testable. A null or
     * unresolvable class (e.g. a closure handler) is treated as an app route
     * and therefore included.
     *
     * @return 'app'|'framework'|'extension'
     */
    public static function originOf(?string $handlerClass): string
    {
        if ($handlerClass === null || $handlerClass === '') {
            return 'app';
        }

        $class = ltrim($handlerClass, '\\');

        if (str_starts_with($class, 'App\\')) {
            return 'app';
        }
        if (str_starts_with($class, 'Glueful\\')) {
            return 'framework';
        }

        return 'extension';
    }

    /**
     * Read a boolean documentation flag from config, defaulting to true.
     */
    private function flag(string $key): bool
    {
        if ($this->context === null) {
            return true;
        }

        return (bool) $this->context->getConfig($key, true);
    }
}
