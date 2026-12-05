<?php

declare(strict_types=1);

namespace Glueful\Support\Documentation;

use Glueful\Routing\Attributes\QueryParam;
use Glueful\Routing\Route;
use Glueful\Validation\Attributes\ArrayOf;
use Glueful\Validation\Attributes\FromQuery;
use Glueful\Validation\Attributes\FromRoute;
use Glueful\Validation\Attributes\Rule;
use Glueful\Validation\Contracts\RequestData;

/**
 * Builds an operation's OpenAPI `parameters`: path params, field selection,
 * `#[QueryParam]` attributes and RequestData `#[FromQuery]`/`#[FromRoute]` sources.
 *
 * @internal Used by {@see RouteReflectionDocGenerator}.
 */
final class ParameterDocBuilder
{
    /**
     * All parameters for a route, deduped by (in, name).
     *
     * @return list<array<string, mixed>>
     */
    public function build(Route $route): array
    {
        $ordered = array_merge(
            $this->pathParameters($route),
            $this->buildFieldSelectionParameters($route),
            $this->buildQueryParamAttributes($route->getHandler()),
            $this->buildRequestDataSourceParameters($route),
        );
        // Dedupe by (in, name); later entries win, so an explicit #[QueryParam]
        // overrides a generated query param (e.g. field-selection) of the same
        // name, and a #[FromRoute] source param (appended last) replaces the
        // generic path param of the same name with its rule-derived schema.
        // Path params (in: path) never collide with query params.
        $byKey = [];
        foreach ($ordered as $param) {
            $byKey[($param['in'] ?? '') . ':' . ($param['name'] ?? '')] = $param;
        }

        return array_values($byKey);
    }

    /**
     * Build path parameter objects from the route's param names and constraints.
     *
     * Path parameters are always required. A `where()` constraint, if present,
     * is surfaced as the schema `pattern`.
     *
     * @return list<array<string, mixed>>
     */
    private function pathParameters(Route $route): array
    {
        $constraints = $route->getConstraints();
        $parameters = [];

        foreach ($route->getParamNames() as $param) {
            $schema = ['type' => 'string'];
            if (isset($constraints[$param]) && $constraints[$param] !== '') {
                $schema['pattern'] = $constraints[$param];
            }

            $parameters[] = [
                'name' => $param,
                'in' => 'path',
                'required' => true,
                'description' => '',
                'schema' => $schema,
            ];
        }

        return $parameters;
    }

    /**
     * Build `fields` and `expand` query parameters when the route advertises
     * GraphQL-style field selection via {@see Route::getFieldsConfig()}.
     *
     * When the config declares an `allowed` whitelist, the permitted field names
     * are listed in the `fields` parameter description.
     *
     * @return list<array<string, mixed>>
     */
    private function buildFieldSelectionParameters(Route $route): array
    {
        $config = $route->getFieldsConfig();
        if ($config === null) {
            return [];
        }

        $description = 'Comma-separated list of fields to include in the response.';
        $allowed = $config['allowed'] ?? null;
        if (is_array($allowed) && $allowed !== []) {
            $names = array_values(array_filter(
                array_map(static fn ($f): string => is_string($f) ? $f : '', $allowed),
                static fn (string $f): bool => $f !== '',
            ));
            if ($names !== []) {
                $description .= ' Allowed fields: ' . implode(', ', $names) . '.';
            }
        }

        return [
            [
                'name' => 'fields',
                'in' => 'query',
                'required' => false,
                'description' => $description,
                'schema' => ['type' => 'string'],
            ],
            [
                'name' => 'expand',
                'in' => 'query',
                'required' => false,
                'description' => 'Comma-separated list of related resources to expand.',
                'schema' => ['type' => 'string'],
            ],
        ];
    }

    /**
     * Build query-parameter objects from a handler's `#[QueryParam]` attributes.
     *
     * Resolves the handler's {@see \ReflectionMethod} with the same guarded
     * resolver used for `#[Validate]`/`#[ApiResponse]`/`#[ApiOperation]`. Each
     * (repeatable) attribute becomes an `in: query` parameter; a description is
     * only emitted when non-empty, and `format`/`enum` only when set. Reflection
     * and attribute instantiation are fully guarded so generation never throws.
     *
     * @return list<array<string, mixed>>
     */
    private function buildQueryParamAttributes(mixed $handler): array
    {
        $reflection = HandlerReflector::reflect($handler);
        if ($reflection === null) {
            return [];
        }

        $parameters = [];
        foreach ($reflection->getAttributes(QueryParam::class) as $attribute) {
            try {
                $instance = $attribute->newInstance();
            } catch (\Throwable) {
                continue;
            }

            $schema = ['type' => $instance->type];
            if ($instance->format !== null) {
                $schema['format'] = $instance->format;
            }
            if ($instance->enum !== null) {
                $schema['enum'] = $instance->enum;
            }

            $parameter = [
                'name' => $instance->name,
                'in' => 'query',
                'required' => $instance->required,
            ];
            if ($instance->description !== '') {
                $parameter['description'] = $instance->description;
            }
            $parameter['schema'] = $schema;

            $parameters[] = $parameter;
        }

        return $parameters;
    }

    /**
     * Build `in: path` / `in: query` parameters from a handler's RequestData DTO
     * source attributes (`#[FromRoute]` / `#[FromQuery]`).
     *
     * For the route's typed {@see RequestData} parameter, each constructor param
     * carrying a source attribute becomes an OpenAPI parameter:
     *  - `#[FromRoute]` → `in: path`, always required; the field name MUST match a
     *    `{placeholder}` in the route path or generation fails loud.
     *  - `#[FromQuery]` → `in: query`, required when the field's `#[Rule]` declares
     *    `required` OR the constructor param has no default value.
     * The per-field schema is derived from the field's `#[Rule]` (carrying
     * `format`/`enum`/bounds), defaulting to `{type: string}`.
     *
     * Fails loud (throws {@see \LogicException}) on a field declaring BOTH source
     * attributes, a `#[FromRoute]` with no matching placeholder, or a source
     * attribute on a NESTED DTO reachable via `#[ArrayOf]`. Handlers without a
     * RequestData parameter (or with an unresolvable one) yield no parameters.
     *
     * @return list<array<string, mixed>>
     */
    private function buildRequestDataSourceParameters(Route $route): array
    {
        $reflection = HandlerReflector::reflect($route->getHandler());
        if ($reflection === null) {
            return [];
        }

        $dtoClass = HandlerReflector::requestDataParam($reflection);
        if ($dtoClass === null) {
            return [];
        }

        $dtoReflection = new \ReflectionClass($dtoClass);
        $ctor = $dtoReflection->getConstructor();
        if ($ctor === null) {
            return [];
        }

        $placeholders = $route->getParamNames();
        $parameters = [];

        foreach ($ctor->getParameters() as $param) {
            $hasFromRoute = $param->getAttributes(FromRoute::class) !== [];
            $hasFromQuery = $param->getAttributes(FromQuery::class) !== [];

            if ($hasFromRoute && $hasFromQuery) {
                throw new \LogicException(sprintf(
                    'RequestData field %s::$%s declares both #[FromRoute] and #[FromQuery]; pick one source.',
                    $dtoClass,
                    $param->getName(),
                ));
            }

            if (!$hasFromRoute && !$hasFromQuery) {
                continue;
            }

            $name = $param->getName();
            $schema = $this->sourceFieldSchema($param);

            if ($hasFromRoute) {
                if (!in_array($name, $placeholders, true)) {
                    throw new \LogicException(sprintf(
                        '#[FromRoute] field %s::$%s has no {%s} placeholder in route %s',
                        $dtoClass,
                        $name,
                        $name,
                        $route->getPath(),
                    ));
                }

                $fromRoute = $param->getAttributes(FromRoute::class)[0]->newInstance();
                if ($fromRoute->example !== null) {
                    $schema['example'] = $fromRoute->example;
                }

                $parameters[] = [
                    'name' => $name,
                    'in' => 'path',
                    'required' => true,
                    'description' => $fromRoute->description ?? '',
                    'schema' => $schema,
                ];
                continue;
            }

            $fromQuery = $param->getAttributes(FromQuery::class)[0]->newInstance();
            if ($fromQuery->example !== null) {
                $schema['example'] = $fromQuery->example;
            }

            $parameters[] = [
                'name' => $name,
                'in' => 'query',
                'required' => $this->fromQueryRequired($param),
                'description' => $fromQuery->description ?? '',
                'schema' => $schema,
            ];
        }

        // A source attribute on a nested DTO (reachable via #[ArrayOf]) is a
        // developer error — the hydrator only honours sources on the top-level DTO.
        $this->assertNoNestedSources($dtoClass, [$dtoClass]);

        return $parameters;
    }

    /**
     * Derive the OpenAPI schema for a source-attributed constructor param from its
     * `#[Rule]` (carrying `type`/`format`/`enum`/bounds). A param with no `#[Rule]`
     * defaults to `{type: string}`.
     *
     * @return array<string, mixed>
     */
    private function sourceFieldSchema(\ReflectionParameter $param): array
    {
        foreach ($param->getAttributes(Rule::class) as $attr) {
            $rule = $attr->newInstance()->rules;
            $schema = ValidationRuleSchema::toObjectSchema([$param->getName() => $rule]);
            $property = $schema['properties'][$param->getName()] ?? null;
            if (is_array($property)) {
                return $property;
            }
        }

        return ['type' => 'string'];
    }

    /**
     * A `#[FromQuery]` field is required when its `#[Rule]` declares `required` OR
     * the constructor param has no default value.
     */
    private function fromQueryRequired(\ReflectionParameter $param): bool
    {
        foreach ($param->getAttributes(Rule::class) as $attr) {
            $rule = $attr->newInstance()->rules;
            if (str_contains($rule, 'required')) {
                return true;
            }
        }

        return !$param->isDefaultValueAvailable();
    }

    /**
     * Recursively assert that no NESTED DTO (reachable via `#[ArrayOf]` class
     * fields) carries a `#[FromRoute]`/`#[FromQuery]` source attribute.
     *
     * Source attributes are only valid on the top-level injected DTO; finding one
     * on a nested element is a developer error and fails generation loud.
     *
     * @param class-string  $dtoClass
     * @param list<string>  $visited  classes already walked on this branch (cycle guard)
     */
    private function assertNoNestedSources(string $dtoClass, array $visited): void
    {
        $ctor = (new \ReflectionClass($dtoClass))->getConstructor();
        if ($ctor === null) {
            return;
        }

        foreach ($ctor->getParameters() as $param) {
            foreach ($param->getAttributes(ArrayOf::class) as $attr) {
                $nested = $attr->newInstance()->dtoClass();
                if ($nested === null || in_array($nested, $visited, true)) {
                    continue;
                }

                $this->assertNestedDtoHasNoSources($nested);
                $this->assertNoNestedSources($nested, [...$visited, $nested]);
            }
        }
    }

    /**
     * Throw when a nested DTO's constructor declares any source attribute.
     *
     * @param class-string $dtoClass
     */
    private function assertNestedDtoHasNoSources(string $dtoClass): void
    {
        $ctor = (new \ReflectionClass($dtoClass))->getConstructor();
        if ($ctor === null) {
            return;
        }

        foreach ($ctor->getParameters() as $param) {
            if (
                $param->getAttributes(FromRoute::class) !== []
                || $param->getAttributes(FromQuery::class) !== []
            ) {
                throw new \LogicException(sprintf(
                    'Nested RequestData %s::$%s declares a #[FromRoute]/#[FromQuery] source attribute; '
                    . 'source attributes are only valid on the top-level injected DTO.',
                    $dtoClass,
                    $param->getName(),
                ));
            }
        }
    }
}
