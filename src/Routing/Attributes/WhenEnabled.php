<?php

declare(strict_types=1);

namespace Glueful\Routing\Attributes;

use Attribute;

/**
 * Register an attribute-routed controller, or one of its actions, only when a route switch is on
 * (see {@see \Glueful\Routing\RouteSwitches}): the attribute counterpart of
 * `$router->whenEnabled()` in a routes file. The switch must be declared, by the framework, an
 * extension provider or the application's `api.route_switches` config.
 *
 * On the class it gates every route of the controller; on a method, that action's routes.
 * Repeatable: every listed switch must be on.
 *
 * @example
 * #[Controller(prefix: '/reports')]
 * #[WhenEnabled('reports.public_api')]
 * final class PublicReportController { ... }
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class WhenEnabled
{
    public function __construct(public readonly string $switch)
    {
    }
}
