<?php

declare(strict_types=1);

namespace Glueful\Support\FieldSelection;

use Glueful\Http\Contracts\ResponseData;
use Glueful\Support\Documentation\ClassSchemaReflector;

/**
 * The fields a handler can return, read from its declared ResponseData return type, so an unknown
 * `?fields=` path can be refused before the handler runs rather than after it has committed.
 *
 * The fields are the DTO's documented schema ({@see ClassSchemaReflector}, as in the generated
 * OpenAPI): public properties, nested DTOs, and `#[ArrayOf]` / `@var` list items. A field whose
 * shape is not declared (an untyped array, `mixed`, a plain object) accepts any child; a scalar,
 * enum or date accepts none. A handler with no single ResponseData return type, or whose DTO
 * shapes itself with `toArray()`, has no contract.
 */
final class ResponseFieldContract
{
    /** @var array<class-string, array<string, mixed>|null> */
    private static array $schemas = [];

    /**
     * @param array<string, mixed> $schema
     */
    private function __construct(private readonly array $schema)
    {
    }

    public static function forHandler(mixed $handler): ?self
    {
        $class = self::declaredResponseData($handler);
        if ($class === null) {
            return null;
        }

        if (!array_key_exists($class, self::$schemas)) {
            self::$schemas[$class] = method_exists($class, 'toArray')
                ? null
                : ClassSchemaReflector::toSchema($class);
        }
        $schema = self::$schemas[$class];

        return $schema === null ? null : new self($schema);
    }

    /**
     * The requested paths the contract does not have, as full dotted paths, sorted. `*` is
     * always known.
     *
     * @return list<string>
     */
    public function unknownPaths(FieldTree $tree): array
    {
        $unknown = [];
        $this->walk($tree->roots(), $this->schema, '', $unknown);
        sort($unknown);

        return $unknown;
    }

    /**
     * The top-level field names.
     *
     * @return list<string>
     */
    public function fieldNames(): array
    {
        $properties = $this->schema['properties'] ?? [];

        return \is_array($properties) ? array_map('strval', array_keys($properties)) : [];
    }

    /**
     * @param array<string, FieldNode> $nodes
     * @param array<string, mixed> $schema
     * @param list<string> $unknown
     */
    private function walk(array $nodes, array $schema, string $prefix, array &$unknown): void
    {
        // A list selects within its items.
        while (($schema['type'] ?? null) === 'array') {
            $items = $schema['items'] ?? [];
            $schema = \is_array($items) ? $items : [];
        }

        $properties = $schema['properties'] ?? null;
        if (!\is_array($properties)) {
            if (self::isOpen($schema)) {
                return;
            }
            // A scalar, enum or date: nothing below it can be selected.
            foreach ($nodes as $name => $node) {
                if ($name !== '*') {
                    $unknown[] = $prefix . $name;
                }
            }
            return;
        }

        foreach ($nodes as $name => $node) {
            if ($name === '*') {
                continue;
            }
            $child = $properties[$name] ?? null;
            if (!\is_array($child)) {
                $unknown[] = $prefix . $name;
                continue;
            }
            if ($node->children() !== []) {
                $this->walk($node->children(), $child, $prefix . $name . '.', $unknown);
            }
        }
    }

    /**
     * Whether a schema leaves its children undeclared: an object without properties (`mixed`, a
     * plain object, a DTO past the reflector's depth) or an empty item schema.
     *
     * @param array<string, mixed> $schema
     */
    private static function isOpen(array $schema): bool
    {
        $type = $schema['type'] ?? null;

        return $type === null || $type === 'object';
    }

    /**
     * The handler's declared return type, when it is a single ResponseData class (nullable or
     * not).
     *
     * @return class-string<ResponseData>|null
     */
    private static function declaredResponseData(mixed $handler): ?string
    {
        try {
            $reflection = self::reflect($handler);
        } catch (\ReflectionException) {
            return null;
        }
        $type = $reflection?->getReturnType();
        if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }
        $name = $type->getName();

        return is_a($name, ResponseData::class, true) ? $name : null;
    }

    /**
     * @throws \ReflectionException
     */
    private static function reflect(mixed $handler): \ReflectionFunction|\ReflectionMethod|null
    {
        if ($handler instanceof \Closure) {
            return new \ReflectionFunction($handler);
        }
        if (\is_array($handler) && isset($handler[0], $handler[1]) && \is_string($handler[1])) {
            return \is_object($handler[0]) || \is_string($handler[0])
                ? new \ReflectionMethod($handler[0], $handler[1])
                : null;
        }
        if (\is_string($handler) && str_contains($handler, '::')) {
            [$class, $method] = explode('::', $handler, 2);
            return new \ReflectionMethod($class, $method);
        }
        if (\is_string($handler) && class_exists($handler) && method_exists($handler, '__invoke')) {
            return new \ReflectionMethod($handler, '__invoke');
        }

        return null;
    }
}
