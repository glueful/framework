<?php

declare(strict_types=1);

namespace Glueful\Bindings\Exceptions;

use RuntimeException;

/**
 * A binding was refused: its type is not being enforced, it is invalid or inactive, or the user
 * may not act in it.
 *
 * Authentication turns this into the generic API-key failure (401 "Invalid API key"), the same
 * response as an unknown key, so a client cannot probe which check failed. Creating a bound key
 * or subscription throws it too, for a type that is not being enforced or an id its provider
 * does not accept (see BindingRegistry::accepts()).
 */
class BindingRefusedException extends RuntimeException
{
}
