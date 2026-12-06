<?php

declare(strict_types=1);

namespace Glueful\Routing;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Logging\FrameworkLogger;

/**
 * Config switches that turn groups of routes on or off.
 *
 * A switch is a boolean config key. The framework or a service provider declares it, and a
 * route file registers the routes behind it with {@see Router::whenEnabled()}:
 *
 *     // in a ServiceProvider::register()
 *     $this->declareRouteSwitch('commerce.storefront.enabled', default: true);
 *
 *     // in the routes file
 *     $router->whenEnabled('commerce.storefront.enabled', function (Router $router): void {
 *         $router->get('/products', [ProductController::class, 'index']);
 *     });
 *
 * Why a registry rather than `if (config(...))` in the routes file: the compiled route table
 * (RouteCache) is loaded when the Router is built, before any routes file runs, and its
 * signature covers route and config FILES, not env values. A plain `if` toggled through `.env`
 * would keep serving the cached table compiled under the old value. Every declared switch is
 * resolved once, when the Router is built ({@see self::freeze()}), and folded into the route
 * table's signature ({@see ApplicationContext::setRouteSignatureInput()}), so flipping one
 * rebuilds the table on the next boot.
 *
 * Declare switches in `register()`: once the Router exists the values are fixed, so a later
 * declaration is refused, and so is asking for a switch that was never declared.
 */
final class RouteSwitches
{
    /** Prefix of the route-signature inputs this registry sets. */
    public const SIGNATURE_PREFIX = 'route_switch:';

    /** @var array<string, bool> config key => default */
    private array $declared = [];

    /** @var array<string, bool>|null config key => resolved value; null until frozen */
    private ?array $resolved = null;

    public function __construct(private ApplicationContext $context)
    {
    }

    /** The application's own switches: `config key => default` (see config/api.php). */
    public const APP_SWITCHES_CONFIG = 'api.route_switches';

    /**
     * The framework's own switches, each `config key => default`:
     * - `resource.routes.enabled` / `resource.security.bulk_operations`: routes/resource.php;
     * - `auth.session_cookie.enabled`: the cookie session routes in routes/auth.php;
     * - `uploads.enabled`: the blob routes in routes/blobs.php;
     * - `api.webhooks.routes.enabled`: the webhook management routes in routes/webhooks.php.
     *
     * @var array<string, bool>
     */
    public const FRAMEWORK_SWITCHES = [
        'resource.routes.enabled' => true,
        'resource.security.bulk_operations' => false,
        'auth.session_cookie.enabled' => false,
        'uploads.enabled' => true,
        'api.webhooks.routes.enabled' => true,
    ];

    /**
     * A registry holding the framework's own switches ({@see self::FRAMEWORK_SWITCHES}) and the
     * application's (`api.route_switches`). Providers add theirs in register().
     *
     * @throws \InvalidArgumentException on an invalid `api.route_switches` entry (outside
     *         production; in production the entry is skipped and logged)
     */
    public static function forContext(ApplicationContext $context): self
    {
        $switches = new self($context);
        foreach (self::FRAMEWORK_SWITCHES as $key => $default) {
            $switches->declare($key, $default);
        }
        $switches->declareFromConfig();

        return $switches;
    }

    /** Declares each `api.route_switches` entry (`config key => bool default`). */
    private function declareFromConfig(): void
    {
        $configured = $this->context->getConfig(self::APP_SWITCHES_CONFIG, []);
        if ($configured === null || $configured === []) {
            return;
        }
        if (!is_array($configured)) {
            $this->invalidConfig(self::APP_SWITCHES_CONFIG . ' must be an array of config key => bool default.');

            return;
        }

        foreach ($configured as $key => $default) {
            if (!is_string($key) || $key === '' || !is_bool($default)) {
                $this->invalidConfig(
                    'Each ' . self::APP_SWITCHES_CONFIG . ' entry must be a config key => bool default; got '
                    . var_export($key, true) . '.'
                );
                continue;
            }
            try {
                $this->declare($key, $default);
            } catch (\LogicException $e) {
                $this->invalidConfig(self::APP_SWITCHES_CONFIG . ": {$e->getMessage()}");
            }
        }
    }

    /**
     * A broken `api.route_switches` fails boot outside production. In production the entry is
     * skipped and logged rather than taking every route down with the Router.
     */
    private function invalidConfig(string $message): void
    {
        if ($this->context->getEnvironment() !== 'production') {
            throw new \InvalidArgumentException($message);
        }
        FrameworkLogger::for($this->context)->warning('[RouteSwitches] Invalid route switch config skipped', [
            'reason' => $message,
        ]);
    }

    /**
     * Declare `$configKey` as a route switch. `$default` applies when the key is unset.
     * Declaring the same key again with the same default is a no-op.
     *
     * @throws \LogicException after the Router was built, or on a conflicting default
     */
    public function declare(string $configKey, bool $default = true): void
    {
        if ($this->resolved !== null) {
            if (array_key_exists($configKey, $this->declared) && $this->declared[$configKey] === $default) {
                return;
            }
            throw new \LogicException(
                "Route switch '{$configKey}' was declared after the router was built. "
                . 'Declare route switches in a service provider\'s register() method.'
            );
        }
        if (array_key_exists($configKey, $this->declared) && $this->declared[$configKey] !== $default) {
            throw new \LogicException("Route switch '{$configKey}' is already declared with another default.");
        }

        $this->declared[$configKey] = $default;
    }

    public function isDeclared(string $configKey): bool
    {
        return array_key_exists($configKey, $this->declared);
    }

    /**
     * Whether the routes behind `$configKey` register. Freezes the registry on first use.
     *
     * @throws \LogicException when `$configKey` was never declared
     */
    public function enabled(string $configKey): bool
    {
        if (!$this->isDeclared($configKey)) {
            throw new \LogicException(
                "Route switch '{$configKey}' is not declared. Declare it with "
                . 'ServiceProvider::declareRouteSwitch() (or RouteSwitches::declare()) in register().'
            );
        }

        return $this->all()[$configKey] ?? $this->declared[$configKey];
    }

    /**
     * Resolve every declared switch and add it to the route table's signature. Called when the
     * Router is built (before it loads the cached table); idempotent.
     */
    public function freeze(): void
    {
        $this->resolve();
    }

    /** @return array<string, bool> */
    private function resolve(): array
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }

        $resolved = [];
        foreach ($this->declared as $key => $default) {
            $resolved[$key] = self::toBool($this->context->getConfig($key, $default), $default);
            $this->context->setRouteSignatureInput(self::SIGNATURE_PREFIX . $key, $resolved[$key] ? '1' : '0');
        }
        $this->resolved = $resolved;

        return $resolved;
    }

    public function isFrozen(): bool
    {
        return $this->resolved !== null;
    }

    /** @return array<string, bool> every declared switch and its value (freezes the registry) */
    public function all(): array
    {
        return $this->resolve();
    }

    /** Booleans, and the strings env files use (`true`/`false`, `1`/`0`, `on`/`off`, `yes`/`no`). */
    private static function toBool(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === null) {
            return $default;
        }
        if (is_int($value) || is_string($value)) {
            $parsed = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

            return $parsed ?? $default;
        }

        return $default;
    }
}
