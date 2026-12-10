<?php

declare(strict_types=1);

namespace Glueful\Container;

/**
 * A container that can say whether a shared service has already been built, without building it.
 *
 * `has()` only says a service is defined; calling `get()` to find out would construct it and its
 * dependencies. Code that only needs to act on existing instances (resetting per-request state in
 * a long-running worker, say) asks this instead. Both the runtime {@see Container} and the compiled
 * container implement it; check for THIS interface, and treat a container without it as one that
 * cannot tell (fall back to `has()`).
 */
interface TracksResolvedServices
{
    /**
     * True when a shared instance of `$id` already exists in this container (or a delegate it
     * reads through). A service that is defined but not yet built, or not shared, is false.
     */
    public function isResolved(string $id): bool;
}
