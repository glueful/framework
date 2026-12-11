<?php

declare(strict_types=1);

namespace Glueful\Support\FieldSelection\Exceptions;

use Glueful\Http\Exceptions\Contracts\RenderableException;
use Glueful\Http\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

/**
 * A `?fields=` selection that cannot be served: a `400` in the standard error envelope, with the
 * reason and its members (`position`, `max`, `got`, `unknown`, ...) in `error.details`. Rendered
 * the same by FieldSelectionMiddleware and, when thrown elsewhere, by the exception handler.
 */
final class InvalidFieldSelectionException extends RuntimeException implements RenderableException
{
    /** @param array<string,mixed> $meta */
    private function __construct(string $message, private array $meta = [])
    {
        parent::__construct($message);
    }

    /**
     * The selection cannot be read, for example its parentheses do not pair up (`author(name`,
     * `name)`). $position is the zero-based byte offset in the selection where reading failed:
     * a `)` with no `(` before it, or the end of the selection when a `(` is never closed.
     */
    public static function invalidSyntax(int $position): self
    {
        return new self("Invalid field selection at position {$position}.", [
            'reason' => 'INVALID_SYNTAX',
            'position' => $position,
        ]);
    }

    public static function depthExceeded(int $max): self
    {
        return new self("Maximum field selection depth exceeded (max={$max}).", [
            'reason' => 'DEPTH_EXCEEDED',
            'max' => $max,
        ]);
    }

    public static function tooManyFields(int $max, int $got): self
    {
        return new self("Too many selected fields: {$got} (max={$max}).", [
            'reason' => 'FIELDS_LIMIT',
            'max' => $max,
            'got' => $got,
        ]);
    }

    /**
     * @param string[] $unknown
     * @param string[] $allowed
     */
    public static function unknownFields(array $unknown, array $allowed): self
    {
        $unknown = array_values(array_map('strval', $unknown));
        sort($unknown);

        return new self('Unknown fields: ' . implode(', ', $unknown) . '.', [
            'reason' => 'INVALID_FIELDS',
            'unknown' => $unknown,
            'allowed' => array_values($allowed),
        ]);
    }

    /**
     * The reason (`INVALID_SYNTAX`, `DEPTH_EXCEEDED`, ...) and its members, as `error.details`
     * carries them.
     *
     * @return array<string, mixed>
     */
    public function details(): array
    {
        return $this->meta;
    }

    public function render(?Request $request = null): Response
    {
        return Response::error($this->getMessage(), Response::HTTP_BAD_REQUEST, $this->meta);
    }

    public function toResponse(): Response
    {
        return $this->render();
    }
}
