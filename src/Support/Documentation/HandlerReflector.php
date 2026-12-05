<?php

declare(strict_types=1);

namespace Glueful\Support\Documentation;

use Glueful\Routing\Attributes\ApiOperation;
use Glueful\Routing\Attributes\ApiRequestBody;
use Glueful\Validation\Contracts\RequestData;

/**
 * Resolves a route handler to its reflected controller method and reads the
 * documentation attributes on it. Shared by the reflect doc builders.
 *
 * @internal Used by {@see RouteReflectionDocGenerator}.
 */
final class HandlerReflector
{
    /**
     * Resolve a route handler to a `[class-string, method]` pair, or null.
     *
     * Handles `[Class::class, 'method']` arrays and `"Class::method"` strings.
     * Closures, invokables, bare class-strings, and handlers whose class or
     * method does not exist all return null.
     *
     * @return array{0: class-string, 1: string}|null
     */
    private static function resolveHandlerMethod(mixed $handler): ?array
    {
        $class = null;
        $method = null;

        if (is_array($handler) && isset($handler[0], $handler[1])) {
            $controller = $handler[0];
            $class = is_object($controller) ? $controller::class : (is_string($controller) ? $controller : null);
            $method = is_string($handler[1]) ? $handler[1] : null;
        } elseif (is_string($handler) && str_contains($handler, '::')) {
            [$class, $method] = explode('::', $handler, 2);
        }

        if ($class === null || $method === null || $method === '') {
            return null;
        }
        if (!class_exists($class) || !method_exists($class, $method)) {
            return null;
        }

        return [$class, $method];
    }

    /**
     * Resolve a route handler to its {@see \ReflectionMethod}, or null.
     *
     * Shared by request-body (`#[Validate]`) and response-body (`#[ApiResponse]`)
     * reflection. Builds on {@see resolveHandlerMethod()} and guards reflection
     * construction so an unresolvable handler or reflection failure yields null
     * rather than throwing.
     */
    public static function reflect(mixed $handler): ?\ReflectionMethod
    {
        $resolved = self::resolveHandlerMethod($handler);
        if ($resolved === null) {
            return null;
        }

        try {
            return new \ReflectionMethod($resolved[0], $resolved[1]);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Read the first `#[ApiOperation]` from a route handler, or null.
     *
     * Resolves the handler's {@see \ReflectionMethod} with the same guarded
     * resolver used for `#[Validate]`/`#[ApiResponse]`. Returns null when the
     * handler cannot be reflected, carries no `#[ApiOperation]`, or attribute
     * instantiation fails — so operation building never throws.
     */
    public static function apiOperation(mixed $handler): ?ApiOperation
    {
        $reflection = self::reflect($handler);
        if ($reflection === null) {
            return null;
        }

        try {
            $attributes = $reflection->getAttributes(ApiOperation::class);
            if ($attributes === []) {
                return null;
            }

            return $attributes[0]->newInstance();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Read the first `#[ApiRequestBody]` from a route handler, or null.
     *
     * Resolves the handler's {@see \ReflectionMethod} with the same guarded
     * resolver used for `#[ApiOperation]`/`#[Validate]`. Returns null when the
     * handler cannot be reflected or carries no `#[ApiRequestBody]`. The
     * attribute's OWN `InvalidArgumentException` (a misused `#[ApiRequestBody]` —
     * neither/both of `$schema`/`$inlineSchema`, or `inlineSchema` with
     * `application/json`) is deliberately NOT caught here — it must surface,
     * matching the fail-loud convention.
     */
    public static function apiRequestBody(mixed $handler): ?ApiRequestBody
    {
        $reflection = self::reflect($handler);
        if ($reflection === null) {
            return null;
        }

        $attributes = $reflection->getAttributes(ApiRequestBody::class);
        if ($attributes === []) {
            return null;
        }

        return $attributes[0]->newInstance();
    }

    /**
     * Find the first parameter whose type implements {@see RequestData}.
     *
     * @return class-string<RequestData>|null
     */
    public static function requestDataParam(\ReflectionMethod $method): ?string
    {
        foreach ($method->getParameters() as $param) {
            $type = $param->getType();
            if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
                continue;
            }

            $name = $type->getName();
            if (class_exists($name) && is_a($name, RequestData::class, true)) {
                /** @var class-string<RequestData> $name */
                return $name;
            }
        }

        return null;
    }
}
