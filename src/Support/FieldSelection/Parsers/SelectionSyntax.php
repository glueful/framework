<?php

declare(strict_types=1);

namespace Glueful\Support\FieldSelection\Parsers;

use Glueful\Support\FieldSelection\Exceptions\InvalidFieldSelectionException;

/**
 * Checks a selection both parsers share before reading it: every `(` closes, and no `)` comes
 * before its `(`. Both parsers otherwise read an unbalanced selection as something else
 * (`author(name` as `author { name }`, `name)` as a field named `name)`).
 *
 * @internal
 */
final class SelectionSyntax
{
    /** @throws InvalidFieldSelectionException */
    public static function assertBalanced(string $selection): void
    {
        $depth = 0;
        for ($i = 0, $n = \strlen($selection); $i < $n; $i++) {
            if ($selection[$i] === '(') {
                $depth++;
            } elseif ($selection[$i] === ')' && --$depth < 0) {
                throw InvalidFieldSelectionException::invalidSyntax($i);
            }
        }
        if ($depth !== 0) {
            // A `(` is never closed: reading fails where the `)` was expected, at the end.
            throw InvalidFieldSelectionException::invalidSyntax(\strlen($selection));
        }
    }
}
