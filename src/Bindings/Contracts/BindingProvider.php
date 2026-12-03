<?php

declare(strict_types=1);

namespace Glueful\Bindings\Contracts;

use Glueful\Auth\UserIdentity;
use Glueful\Bindings\Binding;
use Glueful\Bindings\Exceptions\BindingConflictException;
use Glueful\Bindings\Exceptions\BindingRefusedException;
use Glueful\Bootstrap\ApplicationContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * Owns one binding type and gives it meaning.
 *
 * Register an implementation as a container service tagged {@see self::CONTAINER_TAG}; core's
 * {@see \Glueful\Bindings\BindingRegistry} collects them. One provider per type: two providers
 * claiming the same type() fail at boot.
 */
interface BindingProvider
{
    /** Container tag that providers register under. */
    public const CONTAINER_TAG = 'bindings.providers';

    /** The ONE binding type this provider owns, e.g. 'tenant'. */
    public function type(): string;

    /** Whether this provider is enforcing its bindings right now (not merely registered). */
    public function isEnforcing(ApplicationContext $context): bool;

    /**
     * Confine the current request to `$binding` for `$user` (the key's resolved principal).
     * Called by authentication for every bound key, before any route middleware runs.
     * All-or-nothing: it writes request state only after every check has passed.
     *
     * @throws BindingRefusedException  invalid/inactive binding, or the user may not act in it
     * @throws BindingConflictException the request also selects a different binding
     */
    public function enforce(
        ApplicationContext $context,
        Request $request,
        Binding $binding,
        UserIdentity $user,
    ): void;

    /** Undo whatever enforce() wrote for this request. Idempotent; safe when nothing was set. */
    public function release(ApplicationContext $context): void;

    /** The binding of this provider's type the current execution runs inside, or null. */
    public function current(ApplicationContext $context): ?Binding;
}
