<?php

declare(strict_types=1);

namespace Glueful\Support\Documentation;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Http\Contracts\ResponseData;
use Glueful\Http\Responses\CollectionResponse;
use Glueful\Http\Responses\PaginatedResponse;
use Glueful\Routing\Attributes\ApiResponse;
use Glueful\Routing\Attributes\ResponseStatus;

/**
 * Builds an operation's OpenAPI `responses`: the defaults (200, 401/403, 429),
 * the success response inferred from a ResponseData return type, the 422 for
 * validated handlers, and the `#[ApiResponse]` overlay.
 *
 * @internal Used by {@see RouteReflectionDocGenerator}.
 */
final class ResponseDocBuilder
{
    public function __construct(
        private readonly ?ApplicationContext $context = null,
    ) {
    }

    /**
     * Overlay `#[ApiResponse]` attribute responses on top of the default set.
     *
     * The generator's defaults (200, plus 401/403 when secured and 429 when
     * rate-limited) form the base; each `#[ApiResponse]` then REPLACES the entry
     * for its status. So an explicit `#[ApiResponse(200, …)]` supplants the
     * minimal default 200 while the auto 401/403/429 remain unless an attribute
     * overrides them, and a handler with no attributes is left exactly as today.
     *
     * @param  array<int|string, mixed> $defaults
     * @return array<int|string, mixed>
     */
    public function mergeAttributeResponses(array $defaults, mixed $handler): array
    {
        foreach ($this->buildResponsesFromAttributes($handler) as $status => $response) {
            $defaults[(string) $status] = $response;
        }

        return $defaults;
    }

    /**
     * Build response objects from a handler method's `#[ApiResponse]` attributes.
     *
     * The handler's {@see \ReflectionMethod} is resolved with the same guarded
     * resolver used for `#[Validate]`. Each attribute becomes
     * `{description, content: {<contentType>: {schema}}}`, where the body schema
     * is reflected from the typed DTO via {@see ClassSchemaReflector} and then
     * optionally wrapped as a collection and/or Glueful's success envelope. A
     * schema-less attribute yields a description-only response, unless its
     * constrained `body` escape hatch is set (binary/text/object) — then it emits
     * a non-JSON content schema. Handler reflection is guarded (an unresolvable
     * handler yields no responses), but the attribute's OWN constructor validation
     * fails loud: a malformed `#[ApiResponse(body: 'video')]` surfaces its
     * `InvalidArgumentException` rather than being silently dropped (consistent
     * with `#[ApiRequestBody]`/`#[ResponseStatus]`).
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildResponsesFromAttributes(mixed $handler): array
    {
        $reflection = HandlerReflector::reflect($handler);
        if ($reflection === null) {
            return [];
        }

        $responses = [];
        foreach ($reflection->getAttributes(ApiResponse::class) as $attribute) {
            // Let attribute-author misuse (e.g. an invalid `body`) fail loud; only
            // tolerate genuinely-unresolvable reflection.
            try {
                $instance = $attribute->newInstance();
            } catch (\InvalidArgumentException $e) {
                throw $e;
            } catch (\Throwable) {
                continue;
            }

            $responses[$instance->status] = $this->buildResponseObject($instance);
        }

        return $responses;
    }

    /**
     * Assemble a single OpenAPI response object from one `#[ApiResponse]`.
     *
     * @return array<string, mixed>
     */
    private function buildResponseObject(ApiResponse $response): array
    {
        $object = [
            'description' => $response->description !== ''
                ? $response->description
                : self::reasonPhrase($response->status),
        ];

        if ($response->schema === null) {
            if ($response->body !== null) {
                $object['content'] = [
                    $response->contentType => ['schema' => match ($response->body) {
                        'binary' => ['type' => 'string', 'format' => 'binary'],
                        'text' => ['type' => 'string'],
                        'object' => ['type' => 'object'],
                    }],
                ];
            }
            return $object;
        }

        $body = ClassSchemaReflector::toSchema($response->schema);

        if ($response->collection) {
            $body = ['type' => 'array', 'items' => $body];
        }

        if ($response->envelope) {
            $body = $this->wrapInEnvelope($body);
        }

        $object['content'] = [
            $response->contentType => ['schema' => $body],
        ];

        return $object;
    }

    /**
     * Wrap a body schema in Glueful's standard success envelope.
     *
     * Mirrors the runtime envelope (`{success, message, data}`) the router
     * applies to a returned {@see ResponseData}. Shared by the `#[ApiResponse]`
     * path and the return-type inference path so both render identically.
     *
     * @param  array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function wrapInEnvelope(array $schema): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'success' => ['type' => 'boolean'],
                'message' => ['type' => 'string'],
                'data' => $schema,
            ],
            'required' => ['success', 'message', 'data'],
        ];
    }

    /**
     * Infer the success response from a handler's {@see ResponseData} return type.
     *
     * When the handler's return type is a single, non-builtin class implementing
     * {@see ResponseData}, document the success response as the envelope-wrapped
     * schema of that DTO (via {@see ClassSchemaReflector}) at the status declared
     * by `#[ResponseStatus]` (default 200). A nullable `?Dto` return type still
     * infers from `Dto`; union/intersection types, builtins, and non-ResponseData
     * classes yield null. Reflection is guarded so generation never throws — but
     * a malformed `#[ResponseStatus]` is allowed to surface (fail-loud), matching
     * the attribute's own load-time contract.
     *
     * @return array<int, array<string, mixed>>|null
     */
    public function fromReturnType(mixed $handler): ?array
    {
        $reflection = HandlerReflector::reflect($handler);
        if ($reflection === null) {
            return null;
        }

        $returnType = $reflection->getReturnType();
        if (!$returnType instanceof \ReflectionNamedType || $returnType->isBuiltin()) {
            return null;
        }

        $class = $returnType->getName();

        // Collection / pagination return types document a list of items; the
        // item class comes from the `@return Type<Item>` docblock when present.
        if ($class === CollectionResponse::class) {
            $status = $this->returnStatus($reflection);
            $schema = $this->wrapInEnvelope([
                'type' => 'array',
                'items' => $this->collectionItemSchema($reflection),
            ]);
            return [$status => [
                'description' => self::reasonPhrase($status),
                'content' => ['application/json' => ['schema' => $schema]],
            ]];
        }

        if ($class === PaginatedResponse::class) {
            // Pagination always renders at 200 (ApiResponse::paginated()).
            $schema = $this->wrapInPaginatedEnvelope($this->collectionItemSchema($reflection));
            return [200 => [
                'description' => self::reasonPhrase(200),
                'content' => ['application/json' => ['schema' => $schema]],
            ]];
        }

        if (!class_exists($class) || !is_subclass_of($class, ResponseData::class)) {
            return null;
        }

        $status = $this->returnStatus($reflection);
        $envelope = $this->wrapInEnvelope(ClassSchemaReflector::toSchema($class));

        return [$status => [
            'description' => self::reasonPhrase($status),
            'content' => ['application/json' => ['schema' => $envelope]],
        ]];
    }

    /**
     * The success status for a return-type-inferred response: the method's
     * #[ResponseStatus] value, or 200 when absent. The attribute constructor's
     * own validation is intentionally NOT caught — a malformed #[ResponseStatus]
     * must surface (consistent with the runtime fail-loud rule).
     */
    private function returnStatus(\ReflectionMethod $reflection): int
    {
        $statusAttributes = $reflection->getAttributes(ResponseStatus::class);
        if ($statusAttributes !== []) {
            return $statusAttributes[0]->newInstance()->status;
        }
        return 200;
    }

    /**
     * Wrap an item schema in Glueful's flat pagination envelope, mirroring the
     * runtime keys produced by {@see \Glueful\Http\Response::paginated()} — which
     * always emits every key, so all are marked `required`. (This is a DISTINCT
     * shape from {@see PaginationSchemaBuilder::envelopeFor()}, the Resource-path
     * envelope, which carries `from`/`to`/`links` and no `message`.)
     *
     * @param  array<string, mixed> $itemSchema
     * @return array<string, mixed>
     */
    private function wrapInPaginatedEnvelope(array $itemSchema): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'success' => ['type' => 'boolean'],
                'message' => ['type' => 'string'],
                'data' => ['type' => 'array', 'items' => $itemSchema],
                'current_page' => ['type' => 'integer'],
                'per_page' => ['type' => 'integer'],
                'total' => ['type' => 'integer'],
                'total_pages' => ['type' => 'integer'],
                'has_next_page' => ['type' => 'boolean'],
                'has_previous_page' => ['type' => 'boolean'],
            ],
            'required' => [
                'success', 'message', 'data', 'current_page', 'per_page',
                'total', 'total_pages', 'has_next_page', 'has_previous_page',
            ],
        ];
    }

    /**
     * Resolve the item schema for a CollectionResponse/PaginatedResponse return.
     * The item class comes from a `@return Type<Item>` docblock; absent or
     * unresolvable, the items fall back to a generic object schema.
     *
     * @return array<string, mixed>
     */
    private function collectionItemSchema(\ReflectionMethod $reflection): array
    {
        $itemClass = $this->itemClassFromReturnDocblock($reflection);
        if ($itemClass !== null && class_exists($itemClass)) {
            return ClassSchemaReflector::toSchema($itemClass);
        }
        return ['type' => 'object'];
    }

    /**
     * Parse a `@return CollectionResponse<Item>` / `@return PaginatedResponse<Item>`
     * docblock and resolve the item class. A fully-qualified name is used as-is; a
     * short name is resolved against the method's declaring-class namespace (same
     * approach as ClassSchemaReflector for `@var` array item types). Returns null
     * when there is no such docblock or the name doesn't resolve. (Use-statement
     * aliases on the item type are not resolved — write the FQCN or a same-namespace
     * name, or document explicitly with #[ApiResponse].)
     */
    private function itemClassFromReturnDocblock(\ReflectionMethod $reflection): ?string
    {
        $doc = $reflection->getDocComment();
        if ($doc === false) {
            return null;
        }
        if (preg_match('/@return\s+\\\\?(?:CollectionResponse|PaginatedResponse)<\\\\?([\\\\\w]+)>/', $doc, $m) !== 1) {
            return null;
        }
        $name = $m[1];
        if (class_exists($name)) {
            return $name;
        }
        $fqcn = $reflection->getDeclaringClass()->getNamespaceName() . '\\' . $name;
        return class_exists($fqcn) ? $fqcn : null;
    }

    /**
     * Map an HTTP status code to a short reason phrase for a default description.
     */
    private static function reasonPhrase(int $status): string
    {
        return match ($status) {
            200 => 'Successful response',
            201 => 'Created',
            202 => 'Accepted',
            204 => 'No Content',
            400 => 'Bad Request',
            401 => 'Unauthenticated',
            403 => 'Forbidden',
            404 => 'Not Found',
            409 => 'Conflict',
            422 => 'Unprocessable Entity',
            429 => 'Too Many Requests',
            500 => 'Internal Server Error',
            default => 'Response',
        };
    }

    /**
     * Build a minimal but valid responses object.
     *
     * Always includes a 200. Secured routes add 401/403. Rate-limited routes
     * add a 429 carrying the standard rate-limit headers. Inferred error
     * responses carry a configured JSON body schema.
     *
     * @return array<int|string, mixed>
     */
    public function defaults(bool $isSecured, bool $rateLimited): array
    {
        $errors = $this->errorConfig();
        $body = $this->buildDefaultErrorBody($errors);
        $descriptions = $errors['descriptions'];

        $responses = [
            '200' => ['description' => 'Successful response'],
        ];

        $statuses = [];
        if ($isSecured) {
            $statuses[] = 401;
            $statuses[] = 403;
        }
        foreach ($errors['always'] as $status) {
            $statuses[] = $status;
        }

        foreach (array_unique($statuses) as $status) {
            $responses[(string) $status] = [
                'description' => $descriptions[$status] ?? self::reasonPhrase($status),
            ] + $body;
        }

        if ($rateLimited) {
            $responses['429'] = [
                'description' => $descriptions[429] ?? 'Too Many Requests',
                'headers' => [
                    'Retry-After' => [
                        'description' => 'Seconds to wait before retrying.',
                        'schema' => ['type' => 'integer'],
                    ],
                    'X-RateLimit-Limit' => [
                        'description' => 'Request quota for the current window.',
                        'schema' => ['type' => 'integer'],
                    ],
                    'X-RateLimit-Remaining' => [
                        'description' => 'Requests remaining in the current window.',
                        'schema' => ['type' => 'integer'],
                    ],
                ],
            ] + $body;
        }

        return $responses;
    }

    /**
     * Resolved `documentation.errors` config merged over built-in defaults.
     *
     * @return array{schema: ?string, envelope: bool, always: list<int>, descriptions: array<int, string>}
     */
    private function errorConfig(): array
    {
        $defaults = [
            'schema' => null,
            'envelope' => false,
            'always' => [],
            'descriptions' => [
                401 => 'Unauthenticated.',
                403 => 'Forbidden.',
                429 => 'Too Many Requests.',
                500 => 'Unexpected server error.',
            ],
        ];

        $configured = $this->context?->getConfig('documentation.errors', []) ?? [];
        if (!is_array($configured)) {
            $configured = [];
        }

        $merged = array_merge($defaults, $configured);
        $configuredDescriptions = is_array($configured['descriptions'] ?? null)
            ? $configured['descriptions']
            : [];

        $descriptions = [];
        foreach ($defaults['descriptions'] as $status => $description) {
            $descriptions[$status] = $description;
        }
        foreach ($configuredDescriptions as $status => $description) {
            if (is_numeric($status) && is_string($description)) {
                $descriptions[(int) $status] = $description;
            }
        }

        $always = [];
        foreach ((array) ($merged['always'] ?? []) as $status) {
            if (is_numeric($status)) {
                $status = (int) $status;
                if ($status >= 400 && $status <= 599) {
                    $always[] = $status;
                }
            }
        }

        $schema = $merged['schema'] ?? null;

        return [
            'schema' => is_string($schema) && $schema !== '' ? $schema : null,
            'envelope' => (bool) ($merged['envelope'] ?? false),
            'always' => array_values(array_unique($always)),
            'descriptions' => $descriptions,
        ];
    }

    /**
     * The shared JSON body attached to every inferred error response: a reflected
     * DTO when `documentation.errors.schema` names one, else a slim inline shape.
     *
     * @param  array{schema: ?string, envelope: bool, always: list<int>, descriptions: array<int, string>} $errors
     * @return array{content: array<string, mixed>}
     */
    private function buildDefaultErrorBody(array $errors): array
    {
        $schema = $errors['schema'];
        if (is_string($schema) && $schema !== '' && class_exists($schema)) {
            $bodySchema = ClassSchemaReflector::toSchema($schema);
            if ($errors['envelope']) {
                $bodySchema = $this->wrapInEnvelope($bodySchema);
            }
        } else {
            $bodySchema = [
                'type' => 'object',
                'properties' => [
                    'success' => ['type' => 'boolean', 'example' => false],
                    'message' => ['type' => 'string'],
                ],
                'required' => ['success', 'message'],
            ];
        }

        return ['content' => ['application/json' => ['schema' => $bodySchema]]];
    }

    /**
     * The auto-derived 422 response for a handler that takes a RequestData param.
     * Mirrors the runtime body of
     * {@see \Glueful\Http\Exceptions\Handler::renderValidationException()}:
     * `{success:false, message:string, errors:{<field>:[string]}}`.
     *
     * @return array<string, mixed>
     */
    public function validationError(): array
    {
        return [
            'description' => 'Validation failed',
            'content' => ['application/json' => ['schema' => [
                'type' => 'object',
                'properties' => [
                    'success' => ['type' => 'boolean', 'example' => false],
                    'message' => ['type' => 'string', 'example' => 'The given data was invalid.'],
                    'errors' => [
                        'type' => 'object',
                        'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                ],
                'required' => ['success', 'message', 'errors'],
            ]]],
        ];
    }
}
