<?php

declare(strict_types=1);

namespace Glueful\Bindings\Contracts;

use Glueful\Bindings\Binding;
use Glueful\Bootstrap\ApplicationContext;

/**
 * Optional companion to {@see BindingProvider}: says whether a binding's id names a target that
 * can own something right now (for a tenant type, an existing, active tenant).
 *
 * Creating a bound webhook subscription or API key checks it through
 * {@see \Glueful\Bindings\BindingRegistry::accepts()}, so every caller -- the framework's routes,
 * an application's own, a console command -- is refused the same way. A provider that does not
 * implement it accepts any id of its type, as before.
 */
interface ValidatesBindingTargets
{
    /** Whether `$binding` (of this provider's type) names a target that may own something now. */
    public function accepts(ApplicationContext $context, Binding $binding): bool;
}
