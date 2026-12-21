<?php

declare(strict_types=1);

namespace Glueful;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Bootstrap\ConfigurationLoader;
use Glueful\Bootstrap\BootProfiler;
use Glueful\Installer\InstallState;
use Glueful\Bootstrap\RequestLifecycle;
use Psr\Container\ContainerInterface;
use Glueful\Container\Support\LazyInitializer;
use Glueful\Container\Bootstrap\ContainerFactory;
use Glueful\Container\RebindableContainer;
use Glueful\Container\TracksResolvedServices;
use Glueful\Logging\RequestUserIdResolver;
use Glueful\Container\Definition\FactoryDefinition;
use Glueful\Container\Definition\ValueDefinition;
use Glueful\Routing\RouteManifest;
use Glueful\Database\Execution\QueryExecutor;
use Glueful\Extensions\ServiceProvider;
use Glueful\Cache\CacheTaggingService;
use Glueful\Cache\CacheInvalidationService;
use Glueful\Database\Connection;
use Glueful\Logging\FrameworkLogger;
use Glueful\Database\ConnectionValidator;
use Glueful\Database\DevelopmentQueryMonitor;
use Glueful\Http\RequestId;
use Glueful\Http\RequestUserContext;
use Glueful\Http\TrustedProxies;
use Glueful\Support\FieldSelection\Performance\FieldSelectionMetrics;
use Glueful\Exceptions\ExceptionHandler;
use Glueful\Events\QueueContextHolder;
use Glueful\Helpers\Utils;
use Glueful\Security\RecommendationLog;
use Glueful\Security\SecurityManager;
use Glueful\Support\SensitiveParamRedactor;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Glueful\Auth\AuthenticationGuard;
use Glueful\Auth\SessionStore;
use Glueful\Auth\TokenManager;
use Glueful\Http\RequestContext;
use Glueful\Database\ORM\Model;
use Glueful\Api\Webhooks\Webhook;
use Glueful\Helpers\CacheHelper;
use Glueful\Helpers\ConfigManager;
use Glueful\Helpers\RoutesManager;
use Glueful\Http\SecureErrorResponse;

/**
 * Consolidated Framework class - handles all bootstrapping logic
 * Merges functionality from Framework, FrameworkBootstrap, and ApplicationKernel
 */
class Framework
{
    private string $basePath;
    private string $configPath;
    private string $environment;
    private ?ContainerInterface $container = null;
    private ?ApplicationContext $context = null;
    private ?Application $application = null;
    private bool $booted = false;
    private bool $strictMode = true;
    private ?LazyInitializer $lazyInitializer = null;

    /** Whether a Framework has booted in this process (a later boot starts from clean statics). */
    private static bool $processBooted = false;

    public function __construct(string $basePath)
    {
        $this->basePath = rtrim($basePath, '/');
        $this->configPath = $this->basePath . '/config';
        // env(), not $_ENV alone: the real process environment (a CI job's or a container's
        // exported APP_ENV) is invisible in $_ENV under PHP's default variables_order.
        $this->environment = (string) env('APP_ENV', 'production');
    }

    /**
     * Clear the process-wide state a boot fills, so the next boot starts clean.
     *
     * For a process that is done with its current app and boots a new one (a test harness
     * booting one app per test). Extensions register query hooks, interceptors and execution
     * wrappers in static registries bound to their boot's services; without this, every boot
     * adds another set alongside the earlier ones. Do not call it while an earlier app is still
     * in use: that app would lose its extensions' hooks.
     */
    public static function resetStatics(): void
    {
        self::resetRouteLoading();
        Connection::clearTableHooks();
        Connection::clearInsertHooks();
        QueryExecutor::clearQueryInterceptors();
        QueryExecutor::clearExecutionWrappers();
        ContainerFactory::clearFailedProviders();
        RequestUserContext::resetRequestState();
        RequestId::reset();
        DevelopmentQueryMonitor::reset();
        FieldSelectionMetrics::resetShared();
        TrustedProxies::reset();
    }

    /**
     * Let the next boot load route files again: the route manifest and each extension's
     * routes file are latched once per process, so a second boot's router got no routes.
     */
    private static function resetRouteLoading(): void
    {
        RouteManifest::reset();
        ServiceProvider::resetLoadedRoutes();
    }

    /**
     * Create a new Framework instance
     */
    public static function create(string $basePath): self
    {
        return new self($basePath);
    }

    /**
     * Set configuration directory
     */
    public function withConfigDir(string $configDir): self
    {
        $clone = clone $this;
        $clone->configPath = $configDir;
        return $clone;
    }

    /**
     * Set environment
     */
    public function withEnvironment(string $env): self
    {
        $clone = clone $this;
        $clone->environment = $env;
        return $clone;
    }

    /**
     * Boot the framework with optimized phased initialization
     */
    public function boot(bool $allowReboot = false): Application
    {
        if ($this->booted) {
            if (!$allowReboot && $this->strictMode) {
                throw new \RuntimeException('Framework already booted');
            }
            if ($this->application === null) {
                throw new \RuntimeException('Framework marked booted without an application instance');
            }
            return $this->application;
        }

        // A second boot in one process (test suites, an app rebooting with other config) builds a
        // new router, which needs the route files loaded again: they are latched once per process.
        // Query hooks are left alone here, since an earlier app may still be in use; call
        // resetStatics() when it is not.
        if (self::$processBooted) {
            self::resetRouteLoading();
        }
        self::$processBooted = true;

        $profiler = new BootProfiler();

        $context = new ApplicationContext(
            basePath: $this->basePath,
            environment: $this->environment,
            configPaths: [
                'framework' => dirname(__DIR__) . '/config',
                'application' => $this->configPath,
            ],
        );
        $this->context = $context;

        // Register global error/exception handlers early so PHP errors
        // during Phase 1-3 are caught (Handler wired after container build)
        ExceptionHandler::register();

        // Phase 1: Environment & Globals (0-2ms)
        $profiler->time('environment', fn() => $this->initializeEnvironment($context));
        $profiler->setDumpPath(BootProfiler::dumpPathFromEnv(env('BOOT_PROFILE_LOG')));

        // Phase 2: Configuration (now instant!) - Just initialize lazy loading
        $profiler->time('config', fn() => $this->initializeConfiguration($context));

        // Phase 3: Container (5-8ms) - Now config() will work during container build
        $profiler->time('container', fn() => $this->buildContainer($context));
        $this->configureProfilerLogger($profiler);

        // Wire the DI-managed Handler into the global exception handler shim
        $this->wireExceptionHandler();

        // Phase 4: Core Services (8-10ms)
        $profiler->time('core', fn() => $this->initializeCoreServices());

        // Phase 5: HTTP Layer (10-13ms)
        $profiler->time('http', fn() => $this->initializeHttpLayer());

        // Phase 6: Lazy Registration (13-15ms)
        $profiler->time('services', fn() => $this->registerLazyServices());

        // Phase 7: Framework Validation (15-17ms)
        $profiler->time('validation', fn() => $this->validateFramework());

        // Log redaction is configured last so extension- and provider-supplied
        // config defaults are already merged into logging.sensitive_paths.
        $this->configureSensitivePathRedaction($context);

        // Before any request is served, and for every one of them: the entry script and worker
        // loops build requests themselves, so the container's Request factory never runs.
        TrustedProxies::apply($context);

        // Create Application instance
        $application = new Application($context);
        $this->application = $application;

        // All boot phases (incl. extension/provider boot) are complete; freeze the config
        // override window so overrideConfig() can no longer mutate the container's config view.
        $context->markBooted();

        $this->booted = true;

        // Log boot performance
        $profiler->logSummary();

        // Schedule background initialization (after HTTP response)
        $this->scheduleBackgroundTasks();

        return $application;
    }

    /**
     * Phase 1: Initialize environment and globals
     */
    private function initializeEnvironment(ApplicationContext $context): void
    {
        // Load .env file if present. Dotenv immutable won't override existing vars.
        if (file_exists($this->basePath . '/.env') && !isset($_ENV['DOTENV_LOADED'])) {
            $dotenv = \Dotenv\Dotenv::createImmutable($this->basePath);
            $dotenv->load();
            $_ENV['DOTENV_LOADED'] = '1';
            $_SERVER['DOTENV_LOADED'] = '1';
        }

        // Production security validation — skipped while first run is pending (no security
        // keys yet): every warning would be about state the installer is about to create, and
        // `doctor` reports the missing keys explicitly.
        if ($this->environment === 'production' && (new InstallState($this->basePath))->isInstalled()) {
            $validation = SecurityManager::validateProductionEnvironment();
            try {
                if (
                    isset($validation['warnings']) && is_array($validation['warnings']) &&
                    count($validation['warnings']) > 0
                ) {
                    foreach ($validation['warnings'] as $warning) {
                        error_log('[security] WARNING: ' . $warning);
                    }
                }
                // Recommendations are advisory: once per boot cache, not once per request.
                $recommendations = isset($validation['recommendations']) && is_array($validation['recommendations'])
                    ? array_values(array_filter($validation['recommendations'], 'is_string'))
                    : [];
                (new RecommendationLog($this->basePath . '/storage/cache'))->logOnce($recommendations);
            } catch (\Throwable) {
                // best-effort logging only
            }
        }
    }

    private function configureProfilerLogger(BootProfiler $profiler): void
    {
        try {
            if ($this->container !== null && $this->container->has(LoggerInterface::class)) {
                $logger = $this->container->get(LoggerInterface::class);
                if ($logger instanceof LoggerInterface) {
                    $profiler->setLogger($logger);
                }
            }
        } catch (\Throwable) {
            // best-effort only
        }
    }

    /**
     * Phase 2: Initialize configuration system (lazy loading)
     */
    private function initializeConfiguration(ApplicationContext $context): void
    {
        // Don't load any configs yet - just set up the loader
        $loader = new ConfigurationLoader($this->basePath, $this->environment, $this->configPath);

        $context->setConfigLoader($loader);

        // Set context for config-dependent helpers
        ConfigManager::setContext($context);
    }

    /**
     * Phase 3: Build and initialize container
     */
    private function buildContainer(ApplicationContext $context): void
    {
        // Build new PSR-11 container. Use compiled container in production when not debugging.
        $debug = (bool) (env('APP_DEBUG', $_ENV['APP_DEBUG'] ?? false));
        $prod = ($this->environment === 'production') && ($debug === false);

        $this->container = ContainerFactory::create($context, $prod);

        $context->setContainer($this->container);
        QueueContextHolder::setContext($context);
        $this->registerContextServices($context);
        $this->registerRequestLifecycleHooks($context);

        try {
            // Register core event subscribers for activity logging
            $this->registerCoreEventSubscribers();
        } catch (\Throwable) {
            // Events are optional; ignore if not available
        }
    }

    private function registerContextServices(ApplicationContext $context): void
    {
        // RebindableContainer, not the dev Container class: production builds a compiled
        // container, and without this the per-request resets never ran in long-running workers.
        if (!($this->container instanceof RebindableContainer)) {
            return;
        }

        $this->container->load([
            ApplicationContext::class => new ValueDefinition(ApplicationContext::class, $context),
            RequestLifecycle::class => new FactoryDefinition(
                RequestLifecycle::class,
                fn() => new RequestLifecycle($context)
            ),
        ]);
    }

    private function registerRequestLifecycleHooks(ApplicationContext $context): void
    {
        if (!($this->container instanceof RebindableContainer)) {
            return;
        }

        if (!$this->container->has(RequestLifecycle::class)) {
            return;
        }

        /** @var RequestLifecycle $lifecycle */
        $lifecycle = $this->container->get(RequestLifecycle::class);

        // Runs at the start and the end of every request: the end covers a normal terminate(),
        // the start covers callers that handle() without terminate() (tests, embedded use).
        $reset = function (ApplicationContext $ctx): void {
            // Process-wide state a long-running worker would otherwise carry into the next request.
            RequestUserContext::resetRequestState();
            RequestId::reset();

            if (!$ctx->hasContainer()) {
                return;
            }

            $container = $ctx->getContainer();
            // Only services this process has already built carry state to reset. Asking has() and
            // then get() would construct them (and the database, cache and PSR-7 request they
            // depend on) on every request, including public ones that never touch auth. A
            // container that can't tell falls back to has(), as before.
            $built = static fn(string $id): bool => $container instanceof TracksResolvedServices
                ? $container->isResolved($id)
                : $container->has($id);

            if ($built(SessionStore::class)) {
                $store = $container->get(SessionStore::class);
                if (method_exists($store, 'resetRequestCache')) {
                    $store->resetRequestCache();
                }
            }

            if ($built(TokenManager::class)) {
                $tm = $container->get(TokenManager::class);
                if (method_exists($tm, 'resetRequestCache')) {
                    $tm->resetRequestCache();
                }
            }

            if ($built(AuthenticationGuard::class)) {
                $guard = $container->get(AuthenticationGuard::class);
                if (method_exists($guard, 'reset')) {
                    $guard->reset();
                }
            }

            if ($built(RequestContext::class)) {
                $rc = $container->get(RequestContext::class);
                if (method_exists($rc, 'reset')) {
                    // The request Application::handle() bound, not the globals: a worker server
                    // may hand the application a request without filling them.
                    $current = $container->has(ServerRequestInterface::class)
                        ? $container->get(ServerRequestInterface::class)
                        : null;
                    $rc->reset($current instanceof ServerRequestInterface ? $current : null);
                }
            }
        };

        $lifecycle->onBeginRequest(function (ApplicationContext $ctx) use ($reset): void {
            // Dev diagnostics reset at the start only: their per-request summary is printed by a
            // shutdown function, which runs after terminate().
            DevelopmentQueryMonitor::reset();
            FieldSelectionMetrics::resetShared();
            $reset($ctx);
        });
        $lifecycle->onEndRequest(function (ApplicationContext $ctx) use ($reset): void {
            // At the end only: a test may wrap handle() in a transaction of its own.
            $abandoned = Connection::rollBackAbandonedTransactions();
            if ($abandoned > 0) {
                FrameworkLogger::for($ctx)->warning('Rolled back a transaction the request left open', [
                    'transactions' => $abandoned,
                ]);
            }
            $reset($ctx);
        });
    }

    /**
     * Wire the DI-managed Handler into the global ExceptionHandler shim
     */
    private function wireExceptionHandler(): void
    {
        try {
            if ($this->container !== null && $this->container->has(\Glueful\Http\Exceptions\Handler::class)) {
                $handler = $this->container->get(\Glueful\Http\Exceptions\Handler::class);
                if ($handler instanceof \Glueful\Http\Exceptions\Handler) {
                    ExceptionHandler::setHandler($handler);
                }
            }
        } catch (\Throwable) {
            // Best-effort: the global handler falls back to minimal response
        }
    }

    /**
     * Phase 4: Initialize core services
     */
    private function initializeCoreServices(): void
    {
        $context = $this->requireContext();

        // Set application context for core services
        Model::setDefaultContext($context);
        Utils::setContext($context);
        CacheHelper::setContext($context);
        // Services that create a cache or a logger without a context use the app's paths, never
        // the framework's own folder (vendor/, often not writable by the web server).
        \Glueful\Cache\CacheFactory::setDefaultContext($context);
        \Glueful\Logging\LogManager::setDefaultContext($context);
        \Glueful\Database\DevelopmentQueryMonitor::setContext($context);
        SecureErrorResponse::setContext($context);
        RoutesManager::setContext($context);

        // Initialize Cache Driver
        Utils::initializeCacheDriver();

        // Enable cache services
        CacheTaggingService::enable();
        CacheInvalidationService::enable();
        CacheInvalidationService::warmupPatterns();

        // Initialize ORM features (unconditional; mode resolution handles env defaults)
        $this->initializeOrmFeatures();

        // Enable development features
        if ($this->environment === 'development') {
            $this->initializeDevelopmentTools();
        }

        // Configure structured logging
        $this->configureStructuredLogging();

        // Initialize authentication providers
        $this->initializeAuth();

        // Initialize extensions system
        $this->initializeExtensions();
    }

    /**
     * Phase 5: Initialize HTTP layer (Next-Gen Router and routes)
     */
    private function initializeHttpLayer(): void
    {
        // Fail-fast: a route file or controller that fails to load must stop the boot. Serving
        // an app with part of its routes silently missing is worse than not serving it.
        $context = $this->requireContext();
        $container = $this->requireContainer();

        // Set webhook context for API webhook operations
        Webhook::setContext($context);

        // Get the Next-Gen Router instance
        $router = $container->get(\Glueful\Routing\Router::class);

        // Load routes using a single manifest to keep sources centralized
        RouteManifest::load($router, $context);

        // Auto-discover controllers with attributes if directory exists
        if (is_dir($this->basePath . '/app/Controllers')) {
            $attributeLoader = $container->get(\Glueful\Routing\AttributeRouteLoader::class);
            $attributeLoader->scanDirectory($this->basePath . '/app/Controllers');
        }

        // Cache routes for consistent behavior across environments. The cache is an
        // optimisation: failing to write it (e.g. a read-only storage dir) must not stop the app.
        if ((bool) env('ROUTE_CACHE', true)) {
            try {
                $container->get(\Glueful\Routing\RouteCache::class)->save($router);
            } catch (\Throwable $e) {
                error_log("Route cache write failed: " . $e->getMessage());
            }
        }
    }

    /**
     * Phase 6: Register lazy-loaded services
     */
    private function registerLazyServices(): void
    {
        try {
            if ($this->container !== null) {
                /** @var LazyInitializer $li */
                $li = $this->container->get(LazyInitializer::class);
                $this->lazyInitializer = $li;
            }
        } catch (\Throwable) {
            // Best-effort; lazy warming is optional
        }
    }

    /**
     * Phase 7: Validate framework configuration
     */
    private function validateFramework(): void
    {
        // Validate database connection on startup
        if (
            PHP_SAPI !== 'cli' &&
            (bool) env('DB_STARTUP_VALIDATION', true) &&
            !(bool) env('SKIP_DB_VALIDATION', false)
        ) {
            ConnectionValidator::validateOnStartup(
                throwOnFailure: (bool) env('DB_STARTUP_STRICT', false),
                context: $this->context
            );
        }

        // Log container compilation details
        $this->logContainerStatus();
    }

    /**
     * Initialize development tools
     */
    private function initializeDevelopmentTools(): void
    {
        if ((bool) env('ENABLE_QUERY_MONITORING', true)) {
            DevelopmentQueryMonitor::enable();
        }

        if ((bool) env('APP_DEBUG', false) && class_exists(\Symfony\Component\VarDumper\VarDumper::class)) {
            \Symfony\Component\VarDumper\VarDumper::setHandler(function ($var) {
                $cloner = new \Symfony\Component\VarDumper\Cloner\VarCloner();
                $dumper = 'cli' === PHP_SAPI
                    ? new \Symfony\Component\VarDumper\Dumper\CliDumper()
                    : new \Symfony\Component\VarDumper\Dumper\HtmlDumper();
                $dumper->dump($cloner->cloneVar($var));
            });
        }
    }

    /**
     * Initialize ORM-level features.
     *
     * Runs unconditionally on boot so opt-in modes (e.g. strict for CI) work
     * outside the development environment.
     */
    private function initializeOrmFeatures(): void
    {
        if ($this->container === null) {
            return;
        }

        $context = $this->container->get(\Glueful\Bootstrap\ApplicationContext::class);
        $mode = config($context, 'database.orm.lazy_loading_mode', 'auto');

        if (!is_string($mode)) {
            $mode = 'auto';
        }

        \Glueful\Database\ORM\Model::preventLazyLoading($mode);
    }

    /**
     * Initialize authentication providers
     */
    private function initializeAuth(): void
    {
        // Fail-fast: a misconfigured auth provider must stop the boot, not leave the app
        // running with authentication half set up.
        if ($this->container !== null && $this->container->has(\Glueful\Auth\AuthBootstrap::class)) {
            $this->container->get(\Glueful\Auth\AuthBootstrap::class)->initialize();
        }
    }

    /**
     * Register core event subscribers for activity logging
     *
     * Subscribes framework event listeners that log auth and security
     * events to the activity_logs table with channel-based retention.
     */
    private function registerCoreEventSubscribers(): void
    {
        // ActivityLoggingSubscriber handles auth/security event logging
        if ($this->container === null || $this->context === null) {
            return;
        }

        $eventsEnabled = (bool) config($this->context, 'events.enabled', true);
        $auditLoggingEnabled = (bool) config($this->context, 'events.listeners.audit_logging', true);

        if (!$eventsEnabled) {
            return;
        }

        /** @var \Glueful\Events\EventService $events */
        $events = $this->container->get(\Glueful\Events\EventService::class);

        // Bridge #[Webhookable] / DispatchesWebhooks events to outbound webhooks
        if ((bool) config($this->context, 'api.webhooks.enabled', true)) {
            \Glueful\Api\Webhooks\Listeners\WebhookEventListener::register($events, $this->container);
        }

        if (!$auditLoggingEnabled) {
            return;
        }

        $events->subscribe(\Glueful\Events\Listeners\ActivityLoggingSubscriber::class);
    }

    /**
     * Initialize extensions system
     */
    private function initializeExtensions(): void
    {
        /** @var \Glueful\Extensions\ExtensionManager $extensions */
        $extensions = $this->requireContainer()->get(\Glueful\Extensions\ExtensionManager::class);

        // Fail-fast throughout: a provider that fails to load, register or boot stops the app.
        // Swallowing it left every later provider unbooted (missing routes, menus, listeners)
        // with only an error_log line to show for it.

        // Discover providers before catalog build so the provider list is populated.
        $extensions->discover();

        // Collisions / dangling grants are configuration bugs that should stop the app.
        $extensions->aggregatePermissionCatalog();

        // Register provider-contributed Gate voters / resource policies onto the shared services.
        $extensions->registerProviderGateExtensions();

        $extensions->boot();
    }

    /**
     * Configure structured logging
     */
    /**
     * Register the application's credential-bearing request paths with the
     * shared redactor, so those segments are masked in every log sink.
     *
     * Configured under `logging.sensitive_paths`; empty by default, in which
     * case paths are logged exactly as before.
     */
    private function configureSensitivePathRedaction(ApplicationContext $context): void
    {
        try {
            $patterns = config($context, 'logging.sensitive_paths', []);
            SensitiveParamRedactor::configureSensitivePaths(is_array($patterns) ? $patterns : []);
        } catch (\Throwable $e) {
            // Redaction configuration must never take down a boot.
            error_log('Failed to configure sensitive path redaction: ' . $e->getMessage());
        }
    }

    private function configureStructuredLogging(): void
    {
        try {
            $logger = $this->requireContainer()->get(LoggerInterface::class);

            if ($logger instanceof \Monolog\Logger) {
                // Passive: the identity already on the request, never an auth lookup per record.
                $userIdResolver = new RequestUserIdResolver($this->requireContext());

                $logger->pushProcessor(new \Glueful\Logging\StandardLogProcessor(
                    $this->environment,
                    $this->getFrameworkVersion(),
                    $userIdResolver
                ));
            }
        } catch (\Throwable $e) {
            // Don't let logging configuration break the application
            error_log("Failed to configure structured logging: " . $e->getMessage());
        }
    }

    /**
     * Log container compilation status. Debug, not info: it is written on every request, and at
     * info it was a quarter of a production framework log (before 1.94.1).
     */
    private function logContainerStatus(): void
    {
        try {
            /** @var LoggerInterface $logger */
            $logger = $this->requireContainer()->get(LoggerInterface::class);
            $info = [
                'env' => $this->environment,
                'compiled' => ($this->environment === 'production') && !(bool) env('APP_DEBUG', false),
            ];
            $logger->debug('DI container initialized', ['container' => $info]);
        } catch (\Throwable) {
            // Best-effort logging only
        }
    }

    /**
     * Schedule background tasks to run after response
     */
    private function scheduleBackgroundTasks(): void
    {
        if ($this->isLongRunningServer()) {
            try {
                if ($this->container !== null && $this->container->has(RequestLifecycle::class)) {
                    /** @var RequestLifecycle $lifecycle */
                    $lifecycle = $this->container->get(RequestLifecycle::class);
                    $lifecycle->onEndRequest(function (): void {
                        $this->runBackgroundTasks();
                    });
                }
            } catch (\Throwable) {
                // Best-effort only
            }
            return;
        }

        if (function_exists('fastcgi_finish_request')) {
            register_shutdown_function(function () {
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }
                $this->runBackgroundTasks();
            });
        }
    }

    /**
     * Run background initialization tasks
     */
    private function runBackgroundTasks(): void
    {
        try {
            if ($this->lazyInitializer !== null) {
                $this->lazyInitializer->initializeBackground();
            }
        } catch (\Throwable $e) {
            // Log but don't fail the application
            error_log("Background task initialization failed: " . $e->getMessage());
        }
    }

    private function isLongRunningServer(): bool
    {
        if ((bool) env('APP_LONG_RUNNING', false)) {
            return true;
        }

        $server = $_SERVER['SERVER_SOFTWARE'] ?? '';
        if ($server !== '') {
            foreach (['roadrunner', 'swoole', 'frankenphp'] as $needle) {
                if (stripos($server, $needle) !== false) {
                    $this->warnMissingLongRunningFlag($server);
                    return true;
                }
            }
        }

        return false;
    }

    private function warnMissingLongRunningFlag(string $server): void
    {
        if ((bool) env('APP_LONG_RUNNING', false)) {
            return;
        }

        static $warned = false;
        if ($warned) {
            return;
        }
        $warned = true;

        error_log(
            '[runtime] Detected long-running server (' . $server . ') without APP_LONG_RUNNING=true. ' .
            'Set APP_LONG_RUNNING=true to ensure correct request lifecycle handling.'
        );
    }

    /**
     * Get framework version
     */
    private function getFrameworkVersion(): string
    {
        if (class_exists('Composer\\InstalledVersions')) {
            try {
                $version = \Composer\InstalledVersions::getPrettyVersion('glueful/framework');
                if (is_string($version) && $version !== '') {
                    return $version;
                }
            } catch (\Throwable) {
                // ignore and fallback
            }
        }

        // Prefer configured version if available
        try {
            if (function_exists('config') && $this->context !== null) {
                $v = config($this->context, 'app.version_full', null);
                if (is_string($v) && $v !== '') {
                    return $v;
                }
            }
        } catch (\Throwable) {
            // ignore and fallback
        }

        return '1.0.0';
    }

    // ===== Getters and utility methods =====

    public function getBasePath(): string
    {
        return $this->basePath;
    }

    public function getConfigPath(): string
    {
        return $this->configPath;
    }

    public function getEnvironment(): string
    {
        return $this->environment;
    }

    public function isBooted(): bool
    {
        return $this->booted;
    }

    public function setStrictMode(bool $strict): self
    {
        $this->strictMode = $strict;
        return $this;
    }

    public function getContainer(): ?ContainerInterface
    {
        return $this->container;
    }

    /**
     * The ApplicationContext, for boot phases that run strictly after it is created.
     */
    private function requireContext(): ApplicationContext
    {
        if ($this->context === null) {
            throw new \RuntimeException('Framework not booted — no ApplicationContext yet.');
        }

        return $this->context;
    }

    /**
     * The container, for boot phases that run strictly after it is built.
     */
    private function requireContainer(): ContainerInterface
    {
        if ($this->container === null) {
            throw new \RuntimeException('Framework not booted — container not built yet.');
        }

        return $this->container;
    }

    public function getApplication(): ?Application
    {
        return $this->application;
    }
}
