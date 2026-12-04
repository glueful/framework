<?php

declare(strict_types=1);

namespace Glueful\Extensions;

use Psr\Container\ContainerInterface;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Logging\FrameworkLogger;
use Glueful\Permissions\Catalog\Permission;
use Glueful\Permissions\Catalog\PermissionRegistry;
use Glueful\Interfaces\Permission\PermissionStandards;

/**
 * Registers and boots provider classes resolved by the shared ProviderClassResolver
 * (app providers ++ composer-discovered extensions gated by extensions.enabled).
 * - Deterministic ordering (priority + bootAfter())
 * - Strict production cache (fail-if-missing); development resolves live
 */
final class ExtensionManager
{
    /** @var array<class-string<ServiceProvider>, ServiceProvider> */
    private array $providers = [];

    private bool $discovered = false;
    private bool $booted = false;
    private bool $cacheUsed = false;

    /** @var list<ResolverError> */
    private array $resolverErrors = [];

    public function __construct(private ContainerInterface $container)
    {
    }

    private function getContext(): ApplicationContext
    {
        return $this->container->get(ApplicationContext::class);
    }

    /**
     * Resolve the ordered provider class list via the shared ProviderClassResolver.
     * Records resolver errors for diagnose/cache callers.
     *
     * @return list<class-string>
     */
    public function resolveProviderClasses(): array
    {
        $result = (new ProviderClassResolver())->resolve($this->getContext());
        $this->resolverErrors = $result->errors;
        /** @var list<class-string> $providers */
        $providers = $result->providers;
        return $providers;
    }

    /**
     * Rebuilds bootstrap/cache/extensions.php from the current configuration, under the
     * extension-state lock: the lock is taken first, the context's cached config is dropped, and
     * only then are providers resolved — so a change that landed while this waited is in the cache.
     * On resolver errors nothing is written.
     *
     * @return array{providers: list<class-string>, errors: list<ResolverError>}
     */
    public function rebuildCache(): array
    {
        $context = $this->getContext();
        return ExtensionStateMutex::within($context, function () use ($context): array {
            $context->clearConfigCache();
            $classes = $this->resolveProviderClasses();
            $errors = $this->getResolverErrors();
            if ($errors !== []) {
                return ['providers' => $classes, 'errors' => $errors];
            }
            $cacheFile = base_path($context, 'bootstrap/cache/extensions.php');
            if (file_exists($cacheFile)) {
                @unlink($cacheFile);
            }
            /** @var list<class-string<ServiceProvider>> $classes */
            $this->writeCacheNow($classes);
            return ['providers' => $classes, 'errors' => []];
        });
    }

    /** @return list<ResolverError> */
    public function getResolverErrors(): array
    {
        return $this->resolverErrors;
    }

    /**
     * Discover and register all extensions with caching
     */
    public function discover(): void
    {
        // Prevent redundant discovery
        if ($this->discovered) {
            return;
        }
        $this->discovered = true;

        // Try cache first. The cache decides WHICH providers load (already in declarative
        // order); their lifecycle still runs — register() here, boot() from boot().
        $cached = $this->loadFromCache();
        if ($cached !== null) {
            $this->providers = $cached;
            $this->cacheUsed = true;
            $this->registerProviders();
            return;
        }

        // Production must boot from a compiled manifest — never resolve live — EXCEPT on first
        // run: a checkout that has never been installed (no security keys yet) cannot have a
        // cache, and the command that builds one needs a booted framework. Resolve live once
        // and write the cache; from then on a missing cache is a deploy mistake.
        $production = $this->isProduction();
        $firstRun = $production
            && !(new \Glueful\Installer\InstallState(base_path($this->getContext())))->isInstalled();
        if ($production && !$firstRun) {
            throw new \RuntimeException(
                'Extension cache missing in production. Run: php glueful extensions:cache'
            );
        }

        // Development (or production first run): resolve live via the shared resolver.
        $this->loadAllProviders();

        // Sort providers by priority and dependencies
        $this->sortProviders();

        // Register all providers
        $this->registerProviders();

        if ($firstRun) {
            $this->saveToCache();
        }
    }

    /**
     * Boot all registered providers
     */
    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $context = $this->getContext();
        foreach ($this->providers as $providerClass => $provider) {
            try {
                if (method_exists($provider, 'boot')) {
                    $provider->boot($context);
                }
            } catch (\Throwable $e) {
                $this->log(
                    "Provider failed during boot()",
                    ['provider' => $providerClass, 'error' => $e->getMessage()]
                );
                throw self::providerFailure($providerClass, 'boot()', $e);
            }
        }

        $this->booted = true;
    }

    /**
     * Build the declarative permission catalog from framework core + all registered providers.
     *
     * A dedicated pass, separate from register()/boot(): the catalog is built from every
     * provider at once, after all have registered. Catalog errors are fatal.
     */
    public function aggregatePermissionCatalog(): void
    {
        /** @var PermissionRegistry $registry */
        $registry = $this->container->get(PermissionRegistry::class);

        // Rebuild from scratch so repeated calls (e.g. boot then permissions:sync) are idempotent
        // and never double-register against an already-populated registry.
        $registry->reset();

        // 1. Framework core permissions.
        foreach (PermissionStandards::CORE_PERMISSIONS as $slug) {
            $registry->register(Permission::define($slug), 'glueful/framework');
        }

        // 2. Provider declarations (app + extensions).
        foreach ($this->providers as $providerClass => $provider) {
            $source = $this->packageNameFor($providerClass);
            foreach ($provider->permissions() as $perm) {
                $registry->register($perm, $source);
            }
            foreach ($provider->roles() as $role) {
                $registry->registerRole($role, $source);
            }
        }

        // 3. Fatal validation: role grants must reference declared permissions.
        $registry->validate();
    }

    /**
     * Register provider-contributed Gate voters and resource policies onto the shared
     * Gate and PolicyRegistry singletons. Runs after the permission catalog is built.
     */
    public function registerProviderGateExtensions(): void
    {
        $gate = $this->container->has(\Glueful\Permissions\Gate::class)
            ? $this->container->get(\Glueful\Permissions\Gate::class)
            : null;
        $policies = $this->container->has(\Glueful\Permissions\PolicyRegistry::class)
            ? $this->container->get(\Glueful\Permissions\PolicyRegistry::class)
            : null;

        foreach ($this->providers as $provider) {
            if ($gate !== null) {
                foreach ($provider->voters() as $voter) {
                    $gate->registerVoter($voter);
                }
            }
            if ($policies !== null) {
                foreach ($provider->policies() as $resource => $policyClass) {
                    $policies->register($resource, $policyClass);
                }
            }
        }
    }

    /**
     * Resolve a provider class to its composer package name (stable identifier for managed_by).
     * Falls back to "app" for app/core providers not present in the composer candidate list.
     */
    private function packageNameFor(string $providerClass): string
    {
        return (new PackageManifest($this->getContext()))->providerOwnership()[$providerClass]
            ?? 'app';
    }

    /**
     * Discovery unified via the shared ProviderClassResolver to prevent dev/prod
     * mismatches (one resolution path, also used by ContainerFactory).
     */
    private function loadAllProviders(): void
    {
        foreach ($this->resolveProviderClasses() as $providerClass) {
            $this->addProvider($providerClass);
        }
    }

    private function addProvider(string $providerClass): void
    {
        // Prevent duplicate providers
        if (isset($this->providers[$providerClass])) {
            $this->log("Provider already registered, skipping", ['provider' => $providerClass], 'debug');
            return;
        }

        if (!class_exists($providerClass)) {
            $this->log("Extension provider not found", ['provider' => $providerClass]);
            return;
        }

        // A services-only provider (a class with just a static services() map, like the skeleton's
        // AppServiceProvider) is legitimate: ContainerFactory loads its services(). It has no
        // register/boot lifecycle, so there is nothing for this manager to hold.
        if (!is_subclass_of($providerClass, ServiceProvider::class) && method_exists($providerClass, 'services')) {
            $this->log('Services-only provider, loaded by the container', ['provider' => $providerClass], 'debug');
            return;
        }

        // Verify provider is actually a ServiceProvider subclass
        if (!is_subclass_of($providerClass, ServiceProvider::class)) {
            $this->log('Provider is not a ServiceProvider', ['provider' => $providerClass]);
            return;
        }

        try {
            $this->providers[$providerClass] = new $providerClass($this->container);
        } catch (\Throwable $e) {
            $this->log("Failed to instantiate provider", ['provider' => $providerClass, 'error' => $e->getMessage()]);
            throw self::providerFailure($providerClass, 'construction', $e);
        }
    }

    private function registerProviders(): void
    {
        $context = $this->getContext();
        foreach ($this->providers as $providerClass => $provider) {
            try {
                if (method_exists($provider, 'register')) {
                    $provider->register($context);
                }
            } catch (\Throwable $e) {
                $this->log(
                    "Provider failed during register()",
                    ['provider' => $providerClass, 'error' => $e->getMessage()]
                );
                throw self::providerFailure($providerClass, 'register()', $e);
            }
        }
    }

    /**
     * Get all registered providers
     *
     * Auto-discovers if not yet done (lazy initialization).
     */
    /**
     * @return array<class-string, object>
     */
    public function getProviders(): array
    {
        // Auto-discover if not yet done (handles case when discover() wasn't explicitly called)
        if (!$this->discovered) {
            $this->discover();
        }
        return $this->providers;
    }

    /**
     * Check if a provider is registered
     */
    public function hasProvider(string $providerClass): bool
    {
        return isset($this->providers[$providerClass]);
    }

    /**
     * Sort providers by priority and bootAfter() dependencies
     */
    private function sortProviders(): void
    {
        // stable priority sort (then class for determinism)
        $rows = [];
        $i = 0;
        foreach ($this->providers as $class => $p) {
            $prio = $p instanceof OrderedProvider ? $p->priority() : 0;
            $rows[] = [$class, $prio, $i++, $p];
        }
        usort($rows, function ($a, $b) {
            $priorityComparison = $a[1] <=> $b[1];
            return $priorityComparison !== 0 ? $priorityComparison : $a[2] <=> $b[2];
        });

        // build graph edges from bootAfter(): dep -> node
        $graph = [];
        $in = [];
        foreach ($rows as [$class]) {
            $graph[$class] = [];
            $in[$class] = 0;
        }

        // Pin DeclaresLoadOrder participants: their relative order was fixed by the resolver
        // (the ONE cross-phase order) and the legacy instance-level pass must not move them
        // relative to each other. Chain edges D1->D2->...->Dn preserve it through the topo sort.
        $declarative = array_values(array_filter(
            array_keys($this->providers),
            static fn (string $class): bool => is_subclass_of($class, DeclaresLoadOrder::class)
        ));
        for ($d = 1, $n = count($declarative); $d < $n; $d++) {
            $graph[$declarative[$d - 1]][] = $declarative[$d];
            $in[$declarative[$d]]++;
        }
        foreach ($rows as [$class,,,$p]) {
            if ($p instanceof OrderedProvider) {
                foreach ($p->bootAfter() as $dep) {
                    if ($dep !== $class && isset($graph[$dep])) {
                        $graph[$dep][] = $class;
                        $in[$class]++;
                    }
                }
            }
        }

        // Kahn's algorithm
        $q = [];
        foreach ($rows as [$class]) {
            if ($in[$class] === 0) {
                $q[] = $class;
            }
        }
        $ordered = [];
        while ($q) {
            $u = array_shift($q);
            $ordered[] = $u;
            foreach ($graph[$u] as $v) {
                if (--$in[$v] === 0) {
                    $q[] = $v;
                }
            }
        }

        if (count($ordered) !== count($rows)) {
            // Keep the legacy behavior (drop cyclic bootAfter edges and fall back to the
            // priority seed), then re-apply the cross-phase declarative contract. With no
            // declarative providers this is byte-identical because ProviderOrderer sees no
            // metadata and preserves the priority-seeded input. Required even though
            // declarative providers must not implement OrderedProvider themselves: a legacy
            // provider can still name a declarative one in bootAfter(), forming a mixed cycle,
            // and the fallback must not undo the canonical class order.
            $ordered = ProviderOrderer::order(array_map(static fn (array $row): string => $row[0], $rows));
            $this->log('Circular dependency detected in provider bootAfter(), using priority fallback');
        }

        // $ordered is a permutation of $this->providers' keys, so every key is a
        // class-string<ServiceProvider>.
        /** @var list<class-string<ServiceProvider>> $orderedProviderClasses */
        $orderedProviderClasses = $ordered;
        $final = [];
        foreach ($orderedProviderClasses as $class) {
            $final[$class] = $this->providers[$class];
        }
        $this->providers = $final;
    }

    /**
     * Load providers from cache
     */
    /**
     * @return array<class-string<ServiceProvider>, ServiceProvider>|null
     */
    private function loadFromCache(): ?array
    {
        $cacheFile = base_path($this->getContext(), 'bootstrap/cache/extensions.php');

        if (!file_exists($cacheFile)) {
            return null;
        }

        // Check cache age with env overrides
        // Dev default: 5s; Prod default: forever
        $maxAge = $this->isProduction()
            ? (int) (env('EXTENSIONS_CACHE_TTL_PROD', PHP_INT_MAX))
            : (int) env('EXTENSIONS_CACHE_TTL_DEV', 5);
        $mtime = filemtime($cacheFile);
        if ($mtime === false || time() - $mtime > $maxAge) {
            return null;
        }

        try {
            $cached = self::readCacheFile($cacheFile);

            // The enabled list is environment-specific (config/{env}/ overrides), so a cache
            // compiled under another environment lists the wrong providers for this boot. Outside
            // production resolve live instead; production must boot from its cache regardless
            // (discover() refuses to resolve live there), so only say what happened.
            $environment = $this->getContext()->getEnvironment();
            if ($cached['environment'] !== null && $cached['environment'] !== $environment) {
                $this->log('Extension cache was compiled for another environment', [
                    'cache' => $cached['environment'],
                    'current' => $environment,
                ]);
                if (!$this->isProduction()) {
                    return null;
                }
            }

            $providers = [];

            foreach ($cached['providers'] as $providerClass) {
                if (class_exists($providerClass) && is_subclass_of($providerClass, ServiceProvider::class)) {
                    $providers[$providerClass] = new $providerClass($this->container);
                }
            }

            return $providers;
        } catch (\Throwable $e) {
            $this->log("Failed to load extensions cache", ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Read a compiled extension cache: the environment it was compiled for (null for a cache
     * written before the stamp existed, or by hand as a bare list) and its provider classes.
     *
     * @return array{environment: string|null, providers: list<string>}
     */
    public static function readCacheFile(string $cacheFile): array
    {
        $data = require $cacheFile;
        if (!is_array($data)) {
            throw new \RuntimeException('Extension cache does not return an array: ' . $cacheFile);
        }

        if (array_is_list($data)) {
            $providers = $data;
            $environment = null;
        } else {
            $providers = $data['providers'] ?? [];
            $environment = $data['environment'] ?? null;
            if (!is_array($providers) || ($environment !== null && !is_string($environment))) {
                throw new \RuntimeException('Extension cache has an unexpected shape: ' . $cacheFile);
            }
        }

        foreach ($providers as $provider) {
            if (!is_string($provider)) {
                throw new \RuntimeException('Extension cache contains a non-string provider class: ' . $cacheFile);
            }
        }

        /** @var list<string> $providers */
        $providers = array_values($providers);

        return ['environment' => $environment, 'providers' => $providers];
    }

    /**
     * Save providers to cache
     */
    private function saveToCache(): void
    {
        $cacheFile = base_path($this->getContext(), 'bootstrap/cache/extensions.php');
        $dir = dirname($cacheFile);

        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $content = "<?php\n\n";
        $content .= "// Auto-generated extensions cache\n";
        $content .= "// Generated: " . date('Y-m-d H:i:s') . "\n\n";
        $content .= "return " . var_export([
            'environment' => $this->getContext()->getEnvironment(),
            'providers' => array_keys($this->providers),
        ], true) . ";\n";

        file_put_contents($cacheFile . '.tmp', $content, LOCK_EX);
        rename($cacheFile . '.tmp', $cacheFile);
        // Required as PHP at boot: drop this process's compiled copy (a PHP-FPM worker rebuilding
        // the cache), or it keeps loading the old provider list.
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($cacheFile, true);
        }
        // Paranoid integrity check
        if (!is_file($cacheFile)) {
            throw new \RuntimeException('Failed to write extensions cache.');
        }
        @chmod($cacheFile, 0644);
    }

    /**
     * Force-write the extensions cache regardless of environment.
     * Optionally pass an explicit list of provider classes.
     *
     * @param list<class-string<ServiceProvider>>|null $providerClasses
     */
    public function writeCacheNow(?array $providerClasses = null): void
    {
        // No explicit list ⇒ recompile from CURRENT on-disk config. Every real caller sits in
        // a read→write→recompile sequence (extensions:enable/disable, the admin toggle): the
        // enabled list was already read — and cached on the context — BEFORE the state write,
        // so resolving through that cache would persist the PRE-write activation state. Config
        // defaults and overrides survive clearConfigCache(); only the file-read layer drops.
        if ($providerClasses === null) {
            $this->getContext()->clearConfigCache();
        }

        // Rebuild internal providers list deterministically. An explicit list gets the same
        // declarative ordering guarantee as the resolver path (idempotent there); list
        // COMPLETENESS remains the caller's responsibility — omitted providers are not added.
        $this->providers = [];
        $classes = ProviderOrderer::order($providerClasses ?? $this->resolveProviderClasses());
        foreach ($classes as $cls) {
            $this->addProvider($cls);
        }
        // Save irrespective of environment
        $this->saveToCache();
    }

    /**
     * Check if running in production
     */
    private function isProduction(): bool
    {
        return env('APP_ENV', 'production') === 'production';
    }

    /**
     * Log with PSR-3 or fallback
     */
    /**
     * The boot-stopping error for a failed provider. It names the provider, which the original
     * exception usually doesn't, and keeps that exception as the previous one.
     */
    private static function providerFailure(string $providerClass, string $phase, \Throwable $e): \RuntimeException
    {
        return new \RuntimeException(
            "Extension provider {$providerClass} failed during {$phase}: " . $e->getMessage(),
            0,
            $e
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    private function log(string $message, array $context = [], string $level = 'warning'): void
    {
        if ($this->container->has(\Psr\Log\LoggerInterface::class)) {
            $logger = $this->container->get(\Psr\Log\LoggerInterface::class);
            if ($logger instanceof \Psr\Log\LoggerInterface) {
                // Use specific method calls instead of dynamic method call
                match ($level) {
                    'emergency' => $logger->emergency('[Extensions] ' . $message, $context),
                    'alert' => $logger->alert('[Extensions] ' . $message, $context),
                    'critical' => $logger->critical('[Extensions] ' . $message, $context),
                    'error' => $logger->error('[Extensions] ' . $message, $context),
                    'warning' => $logger->warning('[Extensions] ' . $message, $context),
                    'notice' => $logger->notice('[Extensions] ' . $message, $context),
                    'info' => $logger->info('[Extensions] ' . $message, $context),
                    'debug' => $logger->debug('[Extensions] ' . $message, $context),
                    default => $logger->warning('[Extensions] ' . $message, $context)
                };
            }
        } else {
            FrameworkLogger::for(null)->log($level, '[Extensions] ' . $message, $context);
        }
    }

    /**
     * Register extension metadata
     */
    /**
     * @param array<string, mixed> $info
     */
    public function registerMeta(string $providerClass, array $info): void
    {
        $this->container->get(\Glueful\Extensions\ExtensionMetadataRegistry::class)
            ->set($providerClass, $info);
    }

    /**
     * Get all extension metadata
     */
    /**
     * @return array<string, array<string, mixed>>
     */
    public function listMeta(): array
    {
        return $this->container->get(\Glueful\Extensions\ExtensionMetadataRegistry::class)->all();
    }

    /**
     * Get metadata for specific provider
     */
    /**
     * @return array<string, mixed>|null
     */
    public function getMeta(string $providerClass): ?array
    {
        return $this->container->get(\Glueful\Extensions\ExtensionMetadataRegistry::class)->get($providerClass);
    }

    /**
     * Get cache usage status
     */
    public function getCacheUsed(): bool
    {
        return $this->cacheUsed;
    }

    /**
     * Get startup summary for diagnostics
     */
    /**
     * @return array<string, mixed>
     */
    public function getSummary(): array
    {
        return [
            'total_providers' => count($this->providers),
            'booted' => $this->booted,
            'cache_used' => $this->cacheUsed, // Use property instead of file_exists()
        ];
    }
}
