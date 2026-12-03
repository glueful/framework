<?php

declare(strict_types=1);

namespace Glueful\Bindings\Exceptions;

use RuntimeException;

/**
 * More than one binding provider reports an active binding, so an untyped lookup can't choose.
 * Callers that legitimately run under two bindings at once must ask by type.
 */
class AmbiguousBindingException extends RuntimeException
{
}
