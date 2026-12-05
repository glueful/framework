<?php

declare(strict_types=1);

namespace Glueful\Routing\Internal;

use Glueful\Api\RateLimiting\Middleware\EnhancedRateLimiterMiddleware;
use Glueful\Auth\Attributes\RequiresPermission;
use Glueful\Auth\Attributes\RequiresRole;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Routing\Middleware\FieldSelectionMiddleware;
use Glueful\Routing\Route;
use Psr\Container\ContainerInterface;
use Psr\Http\Server\MiddlewareInterface as Psr15Middleware;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Builds (and caches) a route's middleware list and runs a request through it.
 *
 * @internal Used by {@see \Glueful\Routing\Router}.
 */
final class MiddlewarePipeline
{
    use Psr15MiddlewareResolverTrait;

    /** @var array<int, array<string>> */
    private array $pipelineCache = [];    // spl_object_id(Route) => cached middleware

    public function __construct(
        private readonly ContainerInterface $container,
        private readonly ResponseNormalizer $normalizer,
    ) {
    }

    /**
     * @return array<string>
     */
    public function for(Route $route): array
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
                EnhancedRateLimiterMiddleware::class,
            ])
        ) {
            $middleware[] = 'rate_limit';
        }

        // #[Fields] (route fields config) is only applied by the field selection middleware.
        if (
            $route->getFieldsConfig() !== null
            && !$this->pipelineHasMiddleware($middleware, [
                'field_selection',
                FieldSelectionMiddleware::class,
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
        $meta = HandlerInvoker::meta($handler);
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
    public function run(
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

        return $this->normalizer->normalize($next($request), $successStatus);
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
        $httpConfig = (array) config($this->context(), 'http', []);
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

    private function context(): ApplicationContext
    {
        return $this->container->get(ApplicationContext::class);
    }
}
