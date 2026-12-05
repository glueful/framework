<?php

declare(strict_types=1);

namespace Glueful\Support\Documentation;

use Glueful\Routing\Route;
use Glueful\Validation\Attributes\Rule;
use Glueful\Validation\Attributes\Validate;
use Glueful\Validation\Contracts\RequestData;

/**
 * Builds an operation's OpenAPI `requestBody` from `#[ApiRequestBody]`, a typed
 * RequestData parameter, or `#[Validate]` rules.
 *
 * @internal Used by {@see RouteReflectionDocGenerator}.
 */
final class RequestBodyDocBuilder
{
    /**
     * Infer a JSON request body from the handler's typed input.
     *
     * Only body-bearing verbs (POST/PUT/PATCH) produce a request body. A
     * `#[ApiRequestBody]` attribute wins over everything else — it is the
     * deliberate escape hatch for non-JSON (multipart/file) bodies a typed DTO
     * cannot model. Otherwise a typed {@see RequestData} parameter takes
     * precedence: when the handler accepts one,
     * its constructor-promoted `#[Rule]` attributes plus the DTO's reflected shape
     * drive the body (see {@see buildRequestBodyFromRequestData()}). Otherwise a
     * `#[Validate]` attribute describes the JSON payload (on GET/DELETE that
     * attribute validates the query string, which is out of scope here). The
     * handler's {@see \ReflectionMethod} is resolved from `[Class, 'method']` or
     * `"Class::method"`; closures, invokables and unresolvable handlers are
     * skipped. All reflection is guarded so generation never throws.
     *
     * @return array<string, mixed>|null
     */
    public function build(Route $route, string $method): ?array
    {
        if (!in_array(strtoupper($method), ['POST', 'PUT', 'PATCH'], true)) {
            return null;
        }

        $apiRequestBody = HandlerReflector::apiRequestBody($route->getHandler());
        if ($apiRequestBody !== null) {
            // A DTO class is reflected to a raw object schema (request bodies are
            // NOT envelope-wrapped — same as buildRequestBodyFromRequestData uses
            // the DTO shape directly); an inlineSchema is emitted as-is (non-JSON).
            $bodySchema = $apiRequestBody->schema !== null
                ? ClassSchemaReflector::toSchema($apiRequestBody->schema)
                : $apiRequestBody->inlineSchema;

            $body = [
                'required' => $apiRequestBody->required,
                'content' => [
                    $apiRequestBody->contentType => ['schema' => $bodySchema],
                ],
            ];
            if ($apiRequestBody->description !== '') {
                $body['description'] = $apiRequestBody->description;
            }
            return $body;
        }

        $fromDto = $this->buildRequestBodyFromRequestData($route->getHandler());
        if ($fromDto !== null) {
            return $fromDto;
        }

        $rules = $this->validationRules($route->getHandler());
        if ($rules === null || $rules === []) {
            return null;
        }

        $schema = ValidationRuleSchema::toObjectSchema($rules);
        $example = (new ExampleDeriver())->fromValidationRules($rules);

        return [
            'required' => ($schema['required'] ?? []) !== [],
            'content' => [
                'application/json' => array_filter([
                    'schema' => $schema,
                    'example' => $example !== [] ? $example : null,
                ], static fn ($v): bool => $v !== null),
            ],
        ];
    }

    /**
     * Build a request body from a handler's typed {@see RequestData} parameter.
     *
     * The DTO's reflected shape (via {@see ClassSchemaReflector}) is authoritative
     * for property TYPES and structure (nested DTOs, enums, arrays). The DTO's
     * constructor-promoted `#[Rule]` strings (via {@see ValidationRuleSchema}) then
     * overlay validation constraints (`format`, `enum`, length/bounds/item counts)
     * and supply the rule-driven `required` list. When the handler has no
     * RequestData parameter — or any reflection fails — null is returned so the
     * caller falls through to the `#[Validate]` path.
     *
     * @return array<string, mixed>|null
     */
    private function buildRequestBodyFromRequestData(mixed $handler): ?array
    {
        $reflection = HandlerReflector::reflect($handler);
        if ($reflection === null) {
            return null;
        }

        try {
            $dtoClass = HandlerReflector::requestDataParam($reflection);
            if ($dtoClass === null) {
                return null;
            }

            $rules = $this->collectRuleStrings(new \ReflectionClass($dtoClass));

            $shape = ClassSchemaReflector::toSchema($dtoClass, requestMode: true);
            $rulesSchema = ValidationRuleSchema::toObjectSchema($rules);

            $merged = $this->mergeShapeWithRules($shape, $rulesSchema);
            $required = $rulesSchema['required'] ?? [];
            $example = (new ExampleDeriver())->fromValidationRules($rules);

            return [
                'required' => $required !== [],
                'content' => [
                    'application/json' => array_filter([
                        'schema' => $merged,
                        'example' => $example !== [] ? $example : null,
                    ], static fn ($v): bool => $v !== null),
                ],
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Collect a DTO's constructor-promoted `#[Rule]` strings, keyed by param name.
     *
     * Mirrors the hydrator: v1 reads `#[Rule]` only from constructor parameters
     * (promoted properties carry the attribute on the parameter).
     *
     * @template TDto of object
     * @param  \ReflectionClass<TDto> $dto
     * @return array<string, string>
     */
    private function collectRuleStrings(\ReflectionClass $dto): array
    {
        $ctor = $dto->getConstructor();
        if ($ctor === null) {
            return [];
        }

        $rules = [];
        foreach ($ctor->getParameters() as $param) {
            foreach ($param->getAttributes(Rule::class) as $attr) {
                $rules[$param->getName()] = $attr->newInstance()->rules;
            }
        }

        return $rules;
    }

    /**
     * Merge a reflected DTO shape with rule-derived constraints.
     *
     * Property TYPES/structure come from the shape (`type`, `items`, nested
     * objects win); validation constraint keys (`format`, `enum`, `minLength`,
     * `maxLength`, `minimum`, `maximum`, `minItems`, `maxItems`) are overlaid from
     * the rule schema. The rule schema's `required` list is authoritative for the
     * request body (property nullability is ignored — `required` is rule-driven).
     *
     * @param  array<string, mixed> $shape
     * @param  array{
     *     type: string,
     *     properties: array<string, array<string, mixed>>,
     *     required?: list<string>
     * } $rulesSchema
     * @return array<string, mixed>
     */
    private function mergeShapeWithRules(array $shape, array $rulesSchema): array
    {
        $constraintKeys = [
            'format',
            'enum',
            'minLength',
            'maxLength',
            'minimum',
            'maximum',
            'minItems',
            'maxItems',
        ];

        /** @var array<string, array<string, mixed>> $properties */
        $properties = is_array($shape['properties'] ?? null) ? $shape['properties'] : [];
        $ruleProperties = $rulesSchema['properties'];

        foreach ($properties as $field => $propertySchema) {
            $ruleProperty = $ruleProperties[$field] ?? null;
            if (!is_array($ruleProperty)) {
                continue;
            }
            foreach ($constraintKeys as $key) {
                if (array_key_exists($key, $ruleProperty)) {
                    $propertySchema[$key] = $ruleProperty[$key];
                }
            }
            $properties[$field] = $propertySchema;
        }

        $merged = [
            'type' => is_string($shape['type'] ?? null) ? $shape['type'] : 'object',
            'properties' => $properties,
        ];

        // Keep `required` ⊆ documented properties. `#[Rule]` is collected from ALL
        // constructor-promoted params, but ClassSchemaReflector only documents PUBLIC
        // properties — so a non-public promoted #[Rule] param would otherwise leave
        // `required` referencing a property that isn't there (invalid OpenAPI).
        $required = array_values(array_intersect(
            is_array($rulesSchema['required'] ?? null) ? $rulesSchema['required'] : [],
            array_keys($properties),
        ));
        if ($required !== []) {
            $merged['required'] = $required;
        }

        return $merged;
    }

    /**
     * Extract `#[Validate]` rules from a route handler, or null when absent.
     *
     * Resolves the handler to a {@see \ReflectionMethod} from an
     * `[Class, 'method']` pair or a `"Class::method"` string, guarding every
     * step (`class_exists`/`method_exists` + try/catch) so a missing class,
     * closure handler, or reflection failure simply yields null.
     *
     * @return array<string, string|list<string>>|null
     */
    private function validationRules(mixed $handler): ?array
    {
        $reflection = HandlerReflector::reflect($handler);
        if ($reflection === null) {
            return null;
        }

        try {
            $attributes = $reflection->getAttributes(Validate::class);
            if ($attributes === []) {
                return null;
            }

            $rules = $attributes[0]->newInstance()->rules;
            if (!is_array($rules)) {
                return null;
            }

            // Keep only string|list<string> rule values; drop Rule-object arrays
            // and other shapes the schema mapper cannot interpret.
            $clean = [];
            foreach ($rules as $field => $rule) {
                if (is_string($rule)) {
                    $clean[(string) $field] = $rule;
                } elseif (is_array($rule) && array_is_list($rule)) {
                    $stringParts = array_values(array_filter(
                        $rule,
                        static fn (mixed $r): bool => is_string($r),
                    ));
                    if (count($stringParts) === count($rule)) {
                        /** @var list<string> $stringParts */
                        $clean[(string) $field] = $stringParts;
                    }
                }
            }

            return $clean;
        } catch (\Throwable) {
            return null;
        }
    }
}
