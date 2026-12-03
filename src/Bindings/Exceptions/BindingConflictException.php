<?php

declare(strict_types=1);

namespace Glueful\Bindings\Exceptions;

use Glueful\Http\Exceptions\Client\ForbiddenException;
use Throwable;

/**
 * The request also selects a different binding than the bound credential (for example a header
 * naming another tenant than the key is bound to).
 *
 * A 403. Authentication does not swallow it: ApiKeyAuthenticationProvider and AuthMiddleware
 * rethrow it, so the exception handler renders the 403.
 */
class BindingConflictException extends ForbiddenException
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        string $message = 'The request selects a different binding than its credential',
        array $headers = [],
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $headers, $previous);
    }
}
