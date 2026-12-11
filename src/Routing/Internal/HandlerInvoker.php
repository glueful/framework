<?php

declare(strict_types=1);

namespace Glueful\Routing\Internal;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Controllers\BaseController;
use Glueful\Http\Contracts\ResponseData;
use Glueful\Http\Exceptions\Client\BadRequestException;
use Glueful\Http\Responses\CollectionResponse;
use Glueful\Http\Responses\PaginatedResponse;
use Glueful\Routing\Attributes\ResponseStatus;
use Glueful\Support\FieldSelection\FieldSelector;
use Glueful\Support\FieldSelection\Projector;
use Glueful\Validation\Contracts\RequestData;
use Glueful\Validation\RequestDataHydrator;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Invokes a matched route's handler: resolves its arguments (request, typed RequestData
 * DTOs, FieldSelector, container services, route params), points shared controllers at
 * the current request, and reads its #[ResponseStatus].
 *
 * @internal Used by {@see \Glueful\Routing\Router}.
 */
final class HandlerInvoker
{
    /** @var array<string, \ReflectionFunction|\ReflectionMethod> */
    private array $reflectionCache = [];

    public function __construct(private readonly ContainerInterface $container)
    {
    }

    /**
     * @param array<string, string> $params
     */
    public function invoker(mixed $handler, array $params, Request $request): callable
    {
        return function () use ($handler, $params, $request) {
            // Use cached reflection for performance - FIXED: now actually uses cache
            $reflection = $this->getReflection($handler);
            $args = $this->resolveMethodParameters($reflection, $request, $params);

            $result = $this->call($handler, $reflection, $args, $request);
            if ($result === null) {
                self::refuseNullTypedResponse($reflection);
            }

            return $result;
        };
    }

    /**
     * A handler that declares a typed response has promised one: a `null` from it (an unset
     * `?PostData`) is a server fault, a 500, not an empty 200. Handlers that declare no typed
     * response (untyped, `mixed`, `void`, `?array`, ...) keep returning an empty 200 for null.
     *
     * @throws \LogicException
     */
    private static function refuseNullTypedResponse(\ReflectionFunction|\ReflectionMethod $reflection): void
    {
        $type = $reflection->getReturnType();
        $types = $type instanceof \ReflectionUnionType ? $type->getTypes() : [$type];
        foreach ($types as $t) {
            if (!$t instanceof \ReflectionNamedType || $t->isBuiltin()) {
                continue;
            }
            $name = $t->getName();
            if (
                is_a($name, ResponseData::class, true)
                || is_a($name, CollectionResponse::class, true)
                || is_a($name, PaginatedResponse::class, true)
            ) {
                $where = $reflection instanceof \ReflectionMethod
                    ? $reflection->getDeclaringClass()->getName() . '::' . $reflection->getName()
                    : 'Closure at ' . $reflection->getFileName() . ':' . $reflection->getStartLine();
                throw new \LogicException(
                    "{$where} declares a {$name} response but returned null."
                );
            }
        }
    }

    /**
     * @param array<mixed> $args
     */
    private function call(
        mixed $handler,
        \ReflectionFunction|\ReflectionMethod $reflection,
        array $args,
        Request $request
    ): mixed {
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
    }

    /**
     * @return array{class:string,method?:string}|null
     */
    public static function meta(mixed $handler): ?array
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
    public function successStatus(mixed $handler): int
    {
        try {
            $reflection = $this->getReflection($handler);
        } catch (\Throwable) {
            return 200;
        }

        if ($reflection instanceof \ReflectionMethod) {
            $attributes = $reflection->getAttributes(ResponseStatus::class);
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
                if (is_a($typeName, RequestData::class, true)) {
                    $args[] = $this->requestDataHydrator()->hydrate(
                        $typeName,
                        self::jsonObjectBody($request),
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
                if ($typeName === Projector::class) {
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
    /**
     * A typed DTO's body: a JSON object, decoded to its fields. No body is no fields. Anything else
     * is a 400 in the error envelope before any field is checked: malformed JSON was a 422 under
     * `errors.body`, and a JSON array or bare value was accepted and read as if it were the fields.
     *
     * @return array<string, mixed>
     * @throws BadRequestException
     */
    private static function jsonObjectBody(Request $request): array
    {
        $raw = (string) $request->getContent();
        if ($raw === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BadRequestException('Malformed JSON body.');
        }
        // `{}` and `[]` both decode to an empty array, so only the text tells an object from a
        // list. An empty `[]` is still taken as no fields: it is what PHP's json_encode([]) sends
        // for an empty object, and refusing it would break such clients on all-optional DTOs.
        if (!is_array($decoded) || ($decoded !== [] && !str_starts_with(ltrim($raw), '{'))) {
            throw new BadRequestException('The request body must be a JSON object.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function requestDataHydrator(): RequestDataHydrator
    {
        if ($this->container->has(RequestDataHydrator::class)) {
            /** @var RequestDataHydrator $h */
            $h = $this->container->get(RequestDataHydrator::class);
            return $h;
        }

        return new RequestDataHydrator();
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
     * request object and user in a long-running worker. An [$instance, 'method'] handler
     * supplies its controller directly.
     */
    private function controllerFor(string|object $controller, Request $request): object
    {
        $instance = is_object($controller) ? $controller : $this->container->get($controller);
        if (!is_object($instance)) {
            throw new \RuntimeException("Controller {$controller} did not resolve to an object");
        }
        if ($instance instanceof BaseController) {
            $instance->useRequest($request);
        }

        return $instance;
    }
}
