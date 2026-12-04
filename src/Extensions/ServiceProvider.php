<?php

declare(strict_types=1);

namespace Glueful\Extensions;

use Psr\Container\ContainerInterface;
use Glueful\Database\Migrations\MigrationManager;
use Glueful\Notifications\Contracts\NotificationChannel;
use Glueful\Notifications\Contracts\NotificationExtension;
use Glueful\Notifications\Services\ChannelManager;
use Glueful\Notifications\Services\NotificationDispatcher;
use Glueful\Routing\RouteSwitches;
use Glueful\Routing\Router;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Logging\FrameworkLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use ReflectionClass;

/**
 * API-first base provider (PSR-11 compliant).
 */
abstract class ServiceProvider
{
    protected ContainerInterface $app;

    public function __construct(ContainerInterface $app)
    {
        $this->app = $app;
    }

    /**
     * Register services in DI container (called during compilation).
     * Returns service definitions that get compiled into the container.
     * @return array<string, mixed>
     */
    public static function services(): array
    {
        return [];
    }

    /** Register runtime configuration and setup. */
    public function register(ApplicationContext $context): void
    {
        /*
         * Extensions can safely do config merging, route registration, etc. here.
         * Service mutation blocking is enforced at the container level via
         * bind/singleton/alias APIs when container is frozen.
         */
    }

    /**
     * Declare a route switch: a boolean config key that turns a group of this provider's routes
     * on or off, registered in the routes file with {@see Router::whenEnabled()}. Call it from
     * register(): the switch's value becomes part of the compiled route table's signature, so
     * flipping it (in config or `.env`) rebuilds the table instead of serving cached routes.
     *
     * @param bool $default the value when the config key is unset
     * @throws \LogicException when called after the router was built
     */
    protected function declareRouteSwitch(string $configKey, bool $default = true): void
    {
        $this->app->get(RouteSwitches::class)->declare($configKey, $default);
    }

    /** Boot after all providers are registered. */
    public function boot(ApplicationContext $context): void
    {
 /* optional */
    }

    /**
     * Declare permissions contributed by this provider.
     * Collected by ExtensionManager::aggregatePermissionCatalog() into the PermissionRegistry.
     *
     * @return list<\Glueful\Permissions\Catalog\Permission>
     */
    public function permissions(): array
    {
        return [];
    }

    /**
     * Declare roles contributed by this provider.
     *
     * @return list<\Glueful\Permissions\Catalog\Role>
     */
    public function roles(): array
    {
        return [];
    }

    /**
     * Declare Gate voters contributed by this provider. Registered onto the shared Gate.
     *
     * @return list<\Glueful\Permissions\VoterInterface>
     */
    public function voters(): array
    {
        return [];
    }

    /**
     * Declare resource policies contributed by this provider.
     * Map of resource slug or FQCN => PolicyInterface class-string.
     *
     * @return array<string, class-string<\Glueful\Permissions\PolicyInterface>>
     */
    public function policies(): array
    {
        return [];
    }

    /** Load routes from a file; file will use $router from the container. */
    /** @var array<string, true> Loaded route files keyed by realpath; reset via resetLoadedRoutes(). */
    private static array $loadedRoutes = [];

    protected function loadRoutesFrom(string $path): void
    {
        // Router must exist to register routes
        if (!$this->app->has(Router::class)) {
            return;
        }

        // Resolve realpath and ensure file exists
        $real = realpath($path);
        if ($real === false || !is_file($real)) {
            return;
        }

        // Idempotency: avoid loading the same routes file more than once (resettable via
        // resetLoadedRoutes() so a fresh boot in the same process re-registers routes).
        if (isset(self::$loadedRoutes[$real])) {
            return;
        }

        try {
            // Expose $router to the included file scope for route definitions
            /** @var Router $router */
            $router = $this->app->get(Router::class);
            require $real; // executes the routes file
            self::$loadedRoutes[$real] = true;
        } catch (\Throwable $e) {
            // Fail-fast in every environment, like the rest of boot: an extension whose routes
            // file failed must not run with its routes silently missing.
            $this->logger()->error(
                '[Extensions] Failed to load routes',
                ['file' => $real, 'error' => $e->getMessage()]
            );
            throw $e;
        }
    }

    /**
     * Reset the loaded-routes latch so a subsequent boot in the SAME process re-registers route
     * files. Without this the process-global latch silently skips extension routes after the first
     * boot (notably across multiple framework boots in one test process).
     */
    public static function resetLoadedRoutes(): void
    {
        self::$loadedRoutes = [];
    }

    /**
     * Register a notification channel into the shared {@see ChannelManager}.
     *
     * Call from `boot()`. No-ops when the notification subsystem isn't present in the container.
     * Throws {@see \Glueful\Notifications\Exceptions\ChannelAlreadyRegisteredException} if a
     * *different* channel class already holds this channel's name (a real package conflict) — use
     * `ChannelManager::replaceChannel()` for intentional overrides.
     */
    protected function registerNotificationChannel(NotificationChannel $channel): void
    {
        if (!$this->app->has(ChannelManager::class)) {
            return;
        }

        /** @var ChannelManager $manager */
        $manager = $this->app->get(ChannelManager::class);
        $manager->registerChannel($channel);
    }

    /**
     * Register a {@see NotificationExtension} (before/after-send hooks) on the shared dispatcher.
     *
     * Call from `boot()`. No-ops when the dispatcher isn't present in the container.
     */
    protected function registerNotificationExtension(NotificationExtension $extension): void
    {
        if (!$this->app->has(NotificationDispatcher::class)) {
            return;
        }

        /** @var NotificationDispatcher $dispatcher */
        $dispatcher = $this->app->get(NotificationDispatcher::class);
        $dispatcher->registerExtension($extension);
    }

    /**
     * Register a migrations directory.
     *
     * @param string      $dir      Migration directory.
     * @param int         $priority Lower runs first (see MigrationPriority). Default DEFAULT (app tier).
     * @param string|null $source   Composer package name (e.g. "glueful/users"); defaults to the
     *                              directory's last segment for back-compat.
     * @param list<string> $previousSources Source names these files were recorded under before
     *                              (an app that became a package, a renamed package): rows under
     *                              them count as applied and are adopted on the next run.
     */
    protected function loadMigrationsFrom(
        string $dir,
        int $priority = \Glueful\Database\Migrations\MigrationPriority::DEFAULT,
        ?string $source = null,
        array $previousSources = []
    ): void {
        if (!is_dir($dir) || !$this->app->has(MigrationManager::class)) {
            return;
        }
        if ($this->app->has(\Glueful\Extensions\Schema\DescriptorInventory::class)) {
            /** @var \Glueful\Extensions\Schema\DescriptorInventory $inventory */
            $inventory = $this->app->get(\Glueful\Extensions\Schema\DescriptorInventory::class);
            // Ownership: declared provider map is the fast path; file containment is the
            // authority (a second, undeclared provider class inside a declared package still
            // answers to that package's manifest). App-local providers are ownerless => legacy.
            $package = $inventory->packageOfProvider(static::class)
                ?? $inventory->packageOfClassFile(static::class);
            if ($package !== null && $inventory->isDeclared($package)) {
                $canonical = realpath($dir);
                foreach ($inventory->forPackage($package) as $descriptor) {
                    if ($canonical === false || $inventory->pathOf($descriptor) !== $canonical) {
                        continue;
                    }
                    $expected = $descriptor->source();
                    if (($source !== null && $source !== $expected) || $priority !== $descriptor->priority) {
                        throw new \Glueful\Extensions\Schema\DescriptorValidationException(
                            static::class . " registers {$dir} with source/priority that contradict "
                            . "descriptor '{$expected}' — align the call with the manifest."
                        );
                    }
                    return; // the container factory is the sole registrar for described paths
                }
                throw new \Glueful\Extensions\Schema\DescriptorValidationException(
                    static::class . " registers {$dir}, which package {$package}'s migration manifest "
                    . 'does not describe — a declared manifest cannot be bypassed '
                    . '(declare the path, or migrations: none packages register nothing).'
                );
            }
            // The provider belongs to an installed Glueful package that declares NOTHING:
            // manifest declaration is unconditional — there is no legacy append for package
            // code. Ownerless app-local providers never reach here; their append lane below
            // is permanent.
            if ($package !== null) {
                throw \Glueful\Extensions\Schema\UndeclaredSchemaException::forProviderRegistration(
                    $package,
                    static::class
                );
            }
        }
        /** @var MigrationManager $mm */
        $mm = $this->app->get(MigrationManager::class);
        $mm->addMigrationPath($dir, $priority, $source, $previousSources);
    }


    /**
     * Merge default config (app overrides always win).
     * @param array<string, mixed> $defaults
     */
    protected function mergeConfig(string $key, array $defaults): void
    {
        if (!$this->app->has(ApplicationContext::class)) {
            return;
        }
        $context = $this->app->get(ApplicationContext::class);
        if ($context instanceof ApplicationContext) {
            $context->mergeConfigDefaults($key, $defaults);
        }
    }

    /**
     * Optional: register translation catalogs for API messages only.
     * Expects files like messages.en.php returning ['key' => 'Message'].
     */
    protected function loadMessageCatalogs(string $dir, string $domain = 'messages'): void
    {
        if (!is_dir($dir) || !$this->app->has('translation.manager')) {
            return;
        }
        $translator = $this->app->get('translation.manager');

        $files = glob($dir . '/messages.*.php');
        foreach ($files !== false ? $files : [] as $file) {
            $base = pathinfo($file, PATHINFO_FILENAME); // messages.en
            $parts = explode('.', $base);
            $locale = $parts[1] ?? 'en';
            $messages = require $file;
            if (is_array($messages)) {
                $translator->addMessages($locale, $domain, $messages);
            }
        }
    }

    /**
     * Serve a prebuilt SPA (or static bundle) at a literal path, with safe asset
     * serving and an optional index.html deep-link fallback for client-side routing.
     *
     * @param string $path  Literal mount path, e.g. '/admin' or '/app/console'. Strict:
     *                      a leading '/', lowercase [a-z0-9-] segments, no trailing slash.
     * @param string $dir   Filesystem directory of the built bundle.
     * @param array{spaFallback?: bool, name?: string} $options
     */
    protected function serveFrontend(string $path, string $dir, array $options = []): void
    {
        if (preg_match('#^/[a-z0-9]+(?:-[a-z0-9]+)*(?:/[a-z0-9]+(?:-[a-z0-9]+)*)*$#', $path) !== 1) {
            throw new \InvalidArgumentException(
                "Invalid mount path '{$path}'. Use a leading slash and lowercase "
                . "[a-z0-9-] segments with no trailing slash (e.g. '/admin')."
            );
        }

        $spaFallback = (bool) ($options['spaFallback'] ?? true);
        $name = (string) ($options['name'] ?? $path);
        $csp = isset($options['csp']) && is_string($options['csp']) && $options['csp'] !== '' ? $options['csp'] : null;

        if (!$this->app->has(\Glueful\Routing\Router::class) || !is_dir($dir)) {
            return;
        }
        $realDir = realpath($dir);
        if ($realDir === false) {
            return;
        }
        if ($spaFallback && !is_file($realDir . DIRECTORY_SEPARATOR . 'index.html')) {
            $this->logFrontendWarning(
                "serveFrontend('{$path}') skipped: {$name} bundle at {$realDir} has no index.html."
            );
            return;
        }

        // Record the mount so SpaMountController can resolve it by request path at
        // dispatch time. serveFrontend() runs on every boot (provider boot() always
        // runs, even when the route table is loaded from the compiled cache), so the
        // registry is always populated before dispatch.
        /** @var \Glueful\Routing\FrontendMountRegistry $registry */
        $registry = $this->app->get(\Glueful\Routing\FrontendMountRegistry::class);
        $registry->register($path, $realDir, $spaFallback, $name, $csp);

        // Register controller-array handlers, NOT closures: the route table must stay
        // serializable so RouteCache can cache it (closures disable route caching for
        // the whole application). The controller reproduces the exact asset/index
        // serving behaviour previously inlined here.
        /** @var \Glueful\Routing\Router $router */
        $router = $this->app->get(\Glueful\Routing\Router::class);
        $router->get($path, [\Glueful\Routing\SpaMountController::class, 'root']);
        $router->get($path . '/{rest}', [\Glueful\Routing\SpaMountController::class, 'asset'])
            ->where('rest', '.+');
    }

    /** The container's PSR-3 logger when bound, else the error_log fallback. */
    private function logger(): LoggerInterface
    {
        if ($this->app->has(LoggerInterface::class)) {
            $logger = $this->app->get(LoggerInterface::class);
            if ($logger instanceof LoggerInterface) {
                return $logger;
            }
        }

        return FrameworkLogger::for(null);
    }

    /** Emit a boot-time warning through the container's logger when available. */
    private function logFrontendWarning(string $message): void
    {
        if ($this->app->has(\Psr\Log\LoggerInterface::class)) {
            $this->app->get(\Psr\Log\LoggerInterface::class)->warning($message);
        }
    }


    /**
     * Register console commands.
     * @param array<string, class-string> $commands
     */
    protected function commands(array $commands): void
    {
        if (!$this->runningInConsole()) {
            return;
        }

        if ($this->app->has('console.application')) {
            $console = $this->app->get('console.application');
            foreach ($commands as $class) {
                $console->add($this->app->get($class));
            }
            return;
        }

        // Console app not yet created — defer command classes for later pickup
        $this->deferCommandClasses($commands);
    }

    /**
     * Auto-discover and register console commands from a directory.
     *
     * Scans the given directory recursively for command classes that:
     * - Have the #[AsCommand] Symfony attribute
     * - Are not abstract classes
     *
     * This provides zero-config command registration for extensions,
     * matching the framework's command discovery behavior.
     *
     * Usage in extension provider:
     * ```php
     * public function boot(ApplicationContext $context): void
     * {
     *     $this->discoverCommands(
     *         'Glueful\\Extensions\\Meilisearch\\Console',
     *         __DIR__ . '/Console'
     *     );
     * }
     * ```
     *
     * @param string $namespace Base namespace for command classes (e.g., 'Vendor\\Extension\\Console')
     * @param string $directory Directory path to scan for command classes
     */
    protected function discoverCommands(string $namespace, string $directory): void
    {
        if (!$this->runningInConsole()) {
            return;
        }

        $realDir = realpath($directory);
        if ($realDir === false || !is_dir($realDir)) {
            return;
        }

        $commands = $this->scanForCommands($namespace, $realDir);

        if ($commands === []) {
            return;
        }

        if ($this->app->has('console.application')) {
            $console = $this->app->get('console.application');

            foreach ($commands as $class) {
                try {
                    $command = \Glueful\Console\CommandFactory::make($this->app, $class);
                    $console->addCommand($command);
                } catch (\Throwable $e) {
                    $this->logger()->warning(
                        '[Extensions] Failed to register command',
                        ['command' => $class, 'error' => $e->getMessage()]
                    );
                }
            }
            return;
        }

        // Console app not yet created — defer command classes for later pickup
        $this->deferCommandClasses($commands);
    }

    /**
     * Scan a directory recursively for valid command classes.
     *
     * @param string $namespace Base namespace for the directory
     * @param string $directory Resolved directory path
     * @return array<string> List of fully qualified command class names
     */
    private function scanForCommands(string $namespace, string $directory): array
    {
        $commands = [];

        // Normalize namespace (ensure no trailing backslash)
        $namespace = rtrim($namespace, '\\');

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $className = $this->fileToClassName($file->getPathname(), $directory, $namespace);

            if ($className === null || !class_exists($className)) {
                continue;
            }

            if (!$this->isValidCommand($className)) {
                continue;
            }

            $commands[] = $className;
        }

        // Sort for consistent ordering
        sort($commands);

        return $commands;
    }

    /**
     * Convert a file path to a fully qualified class name.
     *
     * @param string $filePath Full path to the PHP file
     * @param string $baseDir Base directory being scanned
     * @param string $namespace Base namespace for the directory
     * @return string|null Fully qualified class name or null if invalid
     */
    private function fileToClassName(string $filePath, string $baseDir, string $namespace): ?string
    {
        $relativePath = str_replace($baseDir . DIRECTORY_SEPARATOR, '', $filePath);
        $relativePath = str_replace(DIRECTORY_SEPARATOR, '\\', $relativePath);
        $relativePath = preg_replace('/\.php$/', '', $relativePath);

        if ($relativePath === null || $relativePath === '') {
            return null;
        }

        return $namespace . '\\' . $relativePath;
    }

    /**
     * Check if a class is a valid console command.
     *
     * A valid command must:
     * - Not be abstract
     * - Have the #[AsCommand] Symfony attribute
     *
     * @param string $className Fully qualified class name to check
     * @return bool True if valid command, false otherwise
     */
    private function isValidCommand(string $className): bool
    {
        if (!class_exists($className)) {
            return false;
        }

        try {
            $reflection = new ReflectionClass($className);

            // Skip abstract classes
            if ($reflection->isAbstract()) {
                return false;
            }

            // Must have #[AsCommand] attribute
            if ($reflection->getAttributes(AsCommand::class) === []) {
                return false;
            }

            return true;
        } catch (\ReflectionException) {
            return false;
        }
    }

    /**
     * Store command classes for deferred registration.
     *
     * When extensions boot before the ConsoleApplication is created,
     * command classes are stored here and picked up later by
     * ConsoleApplication::registerDeferredExtensionCommands().
     *
     * @param array<string> $classes
     */
    private function deferCommandClasses(array $classes): void
    {
        self::$deferredCommands = array_merge(self::$deferredCommands, $classes);
    }

    /** @var array<string> Command class names waiting for ConsoleApplication */
    private static array $deferredCommands = [];

    /**
     * Get and clear all deferred extension command classes.
     *
     * Called by ConsoleApplication to register commands that were
     * discovered during extension boot before the console app existed.
     *
     * @return array<string>
     */
    public static function flushDeferredCommands(): array
    {
        $commands = self::$deferredCommands;
        self::$deferredCommands = [];
        return $commands;
    }

    protected function runningInConsole(): bool
    {
        return PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg';
    }
}
