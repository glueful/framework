<?php

declare(strict_types=1);

namespace Glueful\Validation;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Validation\Attributes\ArrayOf;
use Glueful\Validation\Attributes\FromQuery;
use Glueful\Validation\Attributes\FromRoute;
use Glueful\Validation\Attributes\Rule;
use Glueful\Validation\Contracts\RequestData;
use Glueful\Validation\Contracts\ValidatesSelf;
use Glueful\Validation\Support\RuleParser;
use Glueful\Validation\Support\RuleRegistry;

/**
 * Hydrates request input into a validated, typed RequestData DTO (v2).
 *
 * v2 adds source resolution (#[FromRoute]/#[FromQuery], body default), array +
 * nested-DTO hydration via #[ArrayOf] (failing as 422, never TypeError/500), and
 * a post-hydration ValidatesSelf cross-field hook. Flat scalar DTOs behave as v1.
 */
final class RequestDataHydrator
{
    private const MAX_DEPTH = 5;

    /**
     * @param ApplicationContext|null $context Lets DB-backed rules (unique/exists) reach the Connection
     *                                         and context-registered custom rules resolve.
     */
    public function __construct(
        private readonly ?RuleRegistry $ruleRegistry = null,
        private readonly ?ApplicationContext $context = null,
    ) {
    }

    /**
     * @param  class-string<RequestData> $dtoClass
     * @param  array<string,mixed>       $body
     * @param  array<string,mixed>       $route
     * @param  array<string,mixed>       $query
     */
    public function hydrate(string $dtoClass, array $body, array $route = [], array $query = []): RequestData
    {
        [$instance, $errors] = $this->build($dtoClass, $body, $route, $query, depth: 0, nested: false);
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        /** @var RequestData $instance */
        return $instance;
    }

    /**
     * @param  array<string,mixed> $body
     * @param  array<string,mixed> $route
     * @param  array<string,mixed> $query
     * @return array{0: ?RequestData, 1: array<string, list<string>>}
     */
    private function build(string $dtoClass, array $body, array $route, array $query, int $depth, bool $nested): array
    {
        if (!class_exists($dtoClass)) {
            throw new \InvalidArgumentException("Request DTO class does not exist: {$dtoClass}");
        }

        $ref  = new \ReflectionClass($dtoClass);
        $ctor = $ref->getConstructor();
        if ($ctor === null) {
            /** @var RequestData $instance */
            $instance = $ref->newInstance();
            return [$instance, []];
        }

        // 1. Resolve raw values by source + collect per-field #[Rule] strings.
        $raw   = [];
        $rules = [];
        $typeErrors = [];
        foreach ($ctor->getParameters() as $param) {
            $name = $param->getName();
            $hasRoute = $param->getAttributes(FromRoute::class) !== [];
            $hasQuery = $param->getAttributes(FromQuery::class) !== [];
            if ($hasRoute && $hasQuery) {
                throw new \LogicException(
                    "{$dtoClass}::\${$name} declares both #[FromRoute] and #[FromQuery]; "
                    . 'a field has exactly one source.'
                );
            }
            if ($hasRoute || $hasQuery) {
                if ($nested) {
                    throw new \LogicException(
                        "#[FromRoute]/#[FromQuery] are only valid on a top-level RequestData DTO; "
                        . "found on nested {$dtoClass}::\${$name}."
                    );
                }
                $source = $hasRoute ? $route : $query;
            } else {
                $source = $body;
            }
            if (array_key_exists($name, $source)) {
                $raw[$name] = $source[$name];
                // Route and query values are always strings: convert one to the declared
                // int/float/bool before the rules run (they check real types), or report it.
                if (($hasRoute || $hasQuery) && is_string($raw[$name])) {
                    $converted = $this->fromString($raw[$name], $param);
                    if ($converted['error'] === null) {
                        $raw[$name] = $converted['value'];
                    } else {
                        $typeErrors[$name] = [$converted['error']];
                        unset($raw[$name]);
                    }
                }
            }
            foreach ($param->getAttributes(Rule::class) as $attr) {
                $rules[$name] = $attr->newInstance()->rules;
            }
        }

        // 2. Parent-level field rules (prove container shape). Collect errors.
        $errors    = [];
        $validated = $raw;
        if ($rules !== []) {
            $validator = new Validator(
                (new RuleParser($this->context, $this->ruleRegistry))->parse($rules),
                $this->context
            );
            $errors    = $validator->validate($raw);
            $filtered  = array_intersect_key($validator->filtered(), $raw);
            $validated = $filtered + $raw;
        }

        // A route/query value that isn't its declared type reports only that (not "required").
        $errors = $typeErrors + $errors;

        // 3. Array element handling for #[ArrayOf] fields (scalar in this task).
        foreach ($ctor->getParameters() as $param) {
            $name    = $param->getName();
            $arrayOf = $param->getAttributes(ArrayOf::class);
            if (
                $arrayOf === [] || isset($errors[$name]) || !array_key_exists($name, $validated)
                || !is_array($validated[$name])
            ) {
                continue; // no #[ArrayOf], or parent rule already failed, or not an array
            }
            $of = $arrayOf[0]->newInstance();
            if ($of->isScalar()) {
                $coerced = [];
                foreach ($validated[$name] as $i => $element) {
                    $result = $this->coerceScalar($element, $of->type);
                    if ($result['ok']) {
                        $coerced[$i] = $result['value'];
                    } else {
                        $errors["{$name}.{$i}"][] = $result['error'] ?? self::expectedType($of->type);
                    }
                }
                $validated[$name] = $coerced;
            } else {
                $elementClass = $of->dtoClass();
                if ($elementClass === null) {
                    continue;
                }
                if (!is_a($elementClass, RequestData::class, true)) {
                    throw new \LogicException(
                        "#[ArrayOf] on request DTO property '{$name}' must target a class implementing RequestData; "
                        . "{$elementClass} does not."
                    );
                }
                if ($depth + 1 >= self::MAX_DEPTH) {
                    $errors[$name][] = "The {$name} field is nested too deeply (max " . self::MAX_DEPTH . ').';
                    continue;
                }
                $built = [];
                foreach ($validated[$name] as $i => $element) {
                    if (!is_array($element)) {
                        $errors["{$name}.{$i}"][] = "The {$name}.{$i} field must be an object.";
                        continue;
                    }
                    [$child, $childErrors] = $this->build($elementClass, $element, [], [], $depth + 1, nested: true);
                    foreach ($childErrors as $field => $messages) {
                        $errors["{$name}.{$i}.{$field}"] = $messages;
                    }
                    if ($childErrors === []) {
                        $built[$i] = $child;
                    }
                }
                $validated[$name] = $built;
            }
        }

        // 3b. Required presence — a param absent from input with no default and not
        //     nullable would TypeError at construction; make it a 422 instead.
        foreach ($ctor->getParameters() as $param) {
            $name = $param->getName();
            if (
                !array_key_exists($name, $validated)
                && !$param->isDefaultValueAvailable()
                && !$param->allowsNull()
                && !isset($errors[$name])
            ) {
                // The `required` rule's wording, so a missing field reads the same with or
                // without one, at any depth (the key, not the message, names the field).
                $errors[$name][] = 'This field is required.';
            }
        }

        // 3c. Declared type — a value PHP cannot convert to the parameter's type (after the
        //     conversions coerce() makes) would TypeError at construction, a 500 for a client's
        //     typo such as {"count": "abc"}; so would a null the parameter cannot hold. An integer
        //     outside PHP's range would be quietly capped at PHP_INT_MAX/MIN. Each is a 422 for
        //     that field instead.
        foreach ($ctor->getParameters() as $param) {
            $name = $param->getName();
            if (!array_key_exists($name, $validated) || isset($errors[$name])) {
                continue;
            }
            $value = $validated[$name];
            $typeError = match (true) {
                // An explicit null for a parameter that cannot hold one (its default does not apply).
                $value === null && !$param->allowsNull() => 'This field must not be null.',
                self::isIntParam($param) && self::outOfIntRange($value) => 'Value is out of range.',
                default => $this->typeError($this->coerce($value, $param), $param),
            };
            if ($typeError !== null) {
                $errors[$name][] = $typeError;
            }
        }

        // 4. Errors before construction → 422, never construct.
        if ($errors !== []) {
            return [null, array_map('array_values', $errors)];
        }

        // 5. Construct. (After the gate above, an absent param here is always either
        //    defaultable or nullable — so a bare null is safe.)
        $args = [];
        foreach ($ctor->getParameters() as $param) {
            $name = $param->getName();
            if (array_key_exists($name, $validated)) {
                $args[] = $this->coerce($validated[$name], $param);
            } elseif ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();
            } else {
                $args[] = null; // nullable + absent + no default
            }
        }
        /** @var RequestData $instance */
        $instance = $ref->newInstanceArgs($args);

        // 6. Cross-field validation hook.
        if ($instance instanceof ValidatesSelf) {
            $selfErrors = $instance->validate();
            if ($selfErrors !== []) {
                return [null, $selfErrors];
            }
        }

        return [$instance, []];
    }

    private function coerce(mixed $value, \ReflectionParameter $param): mixed
    {
        $type = $param->getType();
        if (!$type instanceof \ReflectionNamedType || !$type->isBuiltin() || $value === null) {
            return $value;
        }
        return match ($type->getName()) {
            'int'    => is_numeric($value) ? (int) $value : $value,
            'float'  => is_numeric($value) ? (float) $value : $value,
            'bool'   => is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOL),
            'string' => is_scalar($value) ? (string) $value : $value,
            default  => $value,
        };
    }

    /**
     * The message for a value that is not of a PHP type, in the JSON names clients know: one
     * wording whether the value came from the body, the path or the query string.
     */
    private static function expectedType(string $phpType): string
    {
        $name = match ($phpType) {
            'int' => 'integer',
            'float' => 'number',
            'bool' => 'boolean',
            default => $phpType,
        };

        return "Expected type {$name}.";
    }

    private static function isIntParam(\ReflectionParameter $param): bool
    {
        $type = $param->getType();
        return $type instanceof \ReflectionNamedType && $type->getName() === 'int';
    }

    /**
     * Whether a numeric value lies outside PHP's int range, where a cast would quietly saturate.
     * A non-numeric value is left to the type check.
     */
    private static function outOfIntRange(mixed $value): bool
    {
        if (is_string($value) && preg_match('/^\s*([+-]?)(\d+)\s*$/', $value, $m) === 1) {
            return self::intFromDigits(($m[1] === '-' ? '-' : '') . $m[2]) === null;
        }
        if (is_string($value) && is_numeric($value)) {
            $value = (float) $value; // a fraction or exponent form, e.g. "1e20"
        }
        if (is_float($value)) {
            // 2^63 is the first float above PHP_INT_MAX; -2^63 is PHP_INT_MIN exactly.
            return !is_finite($value) || $value >= 2.0 ** 63 || $value < -(2.0 ** 63);
        }

        return false;
    }

    /**
     * The int an optionally signed run of digits denotes, or null when it is outside PHP's range
     * (where (int) saturates instead of failing).
     */
    private static function intFromDigits(string $digits): ?int
    {
        $negative = str_starts_with($digits, '-');
        $magnitude = ltrim($negative ? substr($digits, 1) : $digits, '0');
        if ($magnitude === '') {
            return 0;
        }
        $int = (int) $digits;

        return (string) $int === ($negative ? '-' : '') . $magnitude ? $int : null;
    }

    /**
     * Why a value (already through coerce()) cannot be passed to the parameter, or null when it can.
     * Only builtin scalar and array types are checked: their failures are client input, while a
     * class-typed or union parameter is left to construction as before. Null is not judged here.
     */
    private function typeError(mixed $value, \ReflectionParameter $param): ?string
    {
        $type = $param->getType();
        if ($value === null || !$type instanceof \ReflectionNamedType || !$type->isBuiltin()) {
            return null;
        }

        // coerce() has turned numeric values into int/float and scalars into strings; what is
        // left is accepted only as PHP's own argument conversion would (a bool for a number).
        return match ($type->getName()) {
            'int' => is_int($value) || is_bool($value) ? null : self::expectedType('int'),
            'float' => is_float($value) || is_int($value) || is_bool($value) ? null : self::expectedType('float'),
            'string' => is_string($value) ? null : self::expectedType('string'),
            'array' => is_array($value) ? null : self::expectedType('array'),
            default => null,
        };
    }

    /**
     * Convert a route/query string to the parameter's declared scalar type.
     *
     * @return array{value: mixed, error: string|null}
     */
    private function fromString(string $value, \ReflectionParameter $param): array
    {
        $type = $param->getType();
        if (!$type instanceof \ReflectionNamedType || !$type->isBuiltin()) {
            return ['value' => $value, 'error' => null];
        }

        switch ($type->getName()) {
            case 'int':
                if (preg_match('/^-?\d+$/', $value) !== 1) {
                    return ['value' => null, 'error' => self::expectedType('int')];
                }
                $int = self::intFromDigits($value);
                return $int !== null
                    ? ['value' => $int, 'error' => null]
                    : ['value' => null, 'error' => 'Value is out of range.'];
            case 'float':
                return is_numeric($value)
                    ? ['value' => (float) $value, 'error' => null]
                    : ['value' => null, 'error' => self::expectedType('float')];
            case 'bool':
                $bool = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
                return $bool !== null
                    ? ['value' => $bool, 'error' => null]
                    : ['value' => null, 'error' => self::expectedType('bool')];
            default:
                return ['value' => $value, 'error' => null];
        }
    }

    /** @return array{ok: bool, value: mixed, error?: string} */
    private function coerceScalar(mixed $value, string $type): array
    {
        if ($type === 'int' && is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            $int = self::intFromDigits($value);
            return $int !== null
                ? ['ok' => true, 'value' => $int]
                : ['ok' => false, 'value' => null, 'error' => 'Value is out of range.'];
        }

        return match ($type) {
            'int'    => is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1)
                            ? ['ok' => true, 'value' => (int) $value] : ['ok' => false, 'value' => null],
            'float'  => is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))
                            ? ['ok' => true, 'value' => (float) $value] : ['ok' => false, 'value' => null],
            'bool'   => is_bool($value) ? ['ok' => true, 'value' => $value] : ['ok' => false, 'value' => null],
            'string' => is_string($value) ? ['ok' => true, 'value' => $value] : ['ok' => false, 'value' => null],
            default  => ['ok' => false, 'value' => null],
        };
    }
}
