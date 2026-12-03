<?php

declare(strict_types=1);

namespace Glueful\Bindings;

use InvalidArgumentException;

/**
 * An opaque binding: the owner a bound API key or webhook subscription belongs to.
 *
 * Core stores it, compares it for equality and passes it on; it never interprets it. The
 * {@see Contracts\BindingProvider} that owns `$type` gives it meaning (for example the tenancy
 * extension owns type `tenant`, and `$id` is a tenant uuid).
 *
 * `$type` is 1-32 bytes and `$id` is 1-64 bytes, matching the `binding_type` / `binding_id`
 * columns. `$type` may not contain a colon, so the `type:id` string form is unambiguous.
 */
final readonly class Binding
{
    public const MAX_TYPE_LENGTH = 32;
    public const MAX_ID_LENGTH = 64;

    public function __construct(public string $type, public string $id)
    {
        if ($type === '' || strlen($type) > self::MAX_TYPE_LENGTH) {
            throw new InvalidArgumentException(
                'A binding type must be 1-' . self::MAX_TYPE_LENGTH . ' characters.'
            );
        }
        if (str_contains($type, ':')) {
            throw new InvalidArgumentException('A binding type may not contain ":".');
        }
        if ($id === '' || strlen($id) > self::MAX_ID_LENGTH) {
            throw new InvalidArgumentException(
                'A binding id must be 1-' . self::MAX_ID_LENGTH . ' characters.'
            );
        }
    }

    /**
     * Parse the `type:id` form (the CLI's `--binding` value). Splits on the first colon.
     *
     * @throws InvalidArgumentException when the value is not `type:id` or either part is invalid
     */
    public static function fromString(string $value): self
    {
        $pos = strpos($value, ':');
        if ($pos === false) {
            throw new InvalidArgumentException('A binding must be written as type:id.');
        }

        return new self(substr($value, 0, $pos), substr($value, $pos + 1));
    }

    /**
     * Build from `['type' => ..., 'id' => ...]`.
     *
     * @param array<mixed> $value
     * @throws InvalidArgumentException when either key is missing or not a valid string
     */
    public static function fromArray(array $value): self
    {
        $type = $value['type'] ?? null;
        $id = $value['id'] ?? null;
        if (!is_string($type) || !is_string($id)) {
            throw new InvalidArgumentException('A binding needs string "type" and "id" values.');
        }

        return new self($type, $id);
    }

    /**
     * Build from stored `binding_type` / `binding_id` column values. Both null (or empty) is
     * "unbound" and gives null; a half-set or invalid pair throws.
     *
     * @throws InvalidArgumentException when only one column is set or a value is invalid
     */
    public static function fromColumns(mixed $type, mixed $id): ?self
    {
        $typeEmpty = $type === null || $type === '';
        $idEmpty = $id === null || $id === '';
        if ($typeEmpty && $idEmpty) {
            return null;
        }
        if (!is_string($type) || !is_string($id) || $typeEmpty || $idEmpty) {
            throw new InvalidArgumentException('A stored binding must have both a type and an id.');
        }

        return new self($type, $id);
    }

    public function equals(self $other): bool
    {
        return $this->type === $other->type && $this->id === $other->id;
    }

    /** @return array{type: string, id: string} */
    public function toArray(): array
    {
        return ['type' => $this->type, 'id' => $this->id];
    }

    public function __toString(): string
    {
        return $this->type . ':' . $this->id;
    }
}
