<?php

declare(strict_types=1);

namespace Glueful\Routing;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Logging\FrameworkLogger;

class RouteCache
{
    /**
     * Bumped when the compiled cache schema changes, so upgrading the framework
     * invalidates any cache written by an older format. v2 added per-route
     * 'path' + 'where' for lossless dynamic-route reconstruction; v3 added per-route
     * rate_limit / rate_limit_cost / fields / require_scope / version config.
     */
    private const CACHE_FORMAT = 3;

    private string $cacheDir;
    private ApplicationContext $context;

    public function __construct(ApplicationContext $context)
    {
        $this->context = $context;
        $this->cacheDir = base_path($this->context, 'storage/cache');
        if (!is_dir($this->cacheDir)) {
            mkdir($this->cacheDir, 0755, true);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function load(): ?array
    {
        $cacheFile = $this->getCacheFile();

        if (!file_exists($cacheFile)) {
            return null;
        }

        $data = include $cacheFile;
        if (!is_array($data)) {
            return null;
        }

        if (!isset($data['signature']) || !is_string($data['signature'])) {
            return null;
        }

        $currentSignature = $this->computeSignature();
        if (!hash_equals($data['signature'], $currentSignature)) {
            @unlink($cacheFile);
            return null;
        }

        // Check if cache contains closures (which can't be reconstructed)
        if ($this->cacheContainsClosures($data)) {
            @unlink($cacheFile);
            return null;
        }

        return $data;
    }

    /**
     * Check if cached route data contains any closure handlers.
     * Closures cannot be reliably reconstructed from cache.
     *
     * @param array<string, mixed> $data
     */
    private function cacheContainsClosures(array $data): bool
    {
        // Check static routes
        if (isset($data['static']) && is_array($data['static'])) {
            foreach ($data['static'] as $routeData) {
                if (isset($routeData['handler']['type']) && $routeData['handler']['type'] === 'closure') {
                    return true;
                }
            }
        }

        // Check dynamic routes
        if (isset($data['dynamic']) && is_array($data['dynamic'])) {
            foreach ($data['dynamic'] as $methodRoutes) {
                if (!is_array($methodRoutes)) {
                    continue;
                }
                foreach ($methodRoutes as $routeData) {
                    if (isset($routeData['handler']['type']) && $routeData['handler']['type'] === 'closure') {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    public function save(Router $router): bool
    {
        $compiler = new RouteCompiler();

        // Check for closures - they can't be cached reliably
        $issues = $compiler->validateHandlers($router);

        if ($compiler->hasClosures($issues)) {
            // Don't cache routes with closures - they'll work fine without caching
            // Clear any existing cache to prevent stale closure placeholders
            $this->clear();

            // Log warning so teams know why caching isn't happening
            $closureRoutes = $compiler->getClosureRoutes($issues);
            $routeList = implode(', ', array_slice($closureRoutes, 0, 5));
            if (count($closureRoutes) > 5) {
                $routeList .= sprintf(' (and %d more)', count($closureRoutes) - 5);
            }
            FrameworkLogger::for($this->context)->warning(
                '[RouteCache] Skipping cache: route(s) use closure handlers. '
                . 'Convert to [Controller::class, "method"] syntax.',
                [
                    'closure_route_count' => count($closureRoutes),
                    'routes' => $routeList,
                ]
            );

            return false;
        }

        $signature = $this->computeSignature();
        $cacheFile = $this->getCacheFile();
        $cachedSignature = $this->getCachedSignature();
        if ($cachedSignature !== null && hash_equals($cachedSignature, $signature) && file_exists($cacheFile)) {
            return true;
        }

        $code = $compiler->compile($router, $signature);
        $tmpFile = sprintf('%s.tmp.%s', $cacheFile, bin2hex(random_bytes(8)));

        if (!is_dir($this->cacheDir)) {
            mkdir($this->cacheDir, 0755, true);
        }

        // Atomic write with proper permissions
        if (file_put_contents($tmpFile, $code, LOCK_EX) === false) {
            throw new \RuntimeException(sprintf('Failed to write route cache temp file: %s', $tmpFile));
        }

        chmod($tmpFile, 0644);

        if (!rename($tmpFile, $cacheFile)) {
            @unlink($tmpFile);
            throw new \RuntimeException(sprintf('Failed to atomically replace route cache file: %s', $cacheFile));
        }

        // Warm opcache — only when OPcache is actually enabled for this SAPI. Guarding on
        // function_exists() alone is not enough: when the extension is loaded but disabled
        // (e.g. opcache.enable_cli=0, the default in CI), opcache_compile_file() throws
        // "Zend OPcache has not been properly started, can't compile file". That throw is
        // caught upstream but spams the logs and needlessly aborts HTTP-layer warmup on every
        // boot. Skip it cleanly when OPcache is off.
        if (
            function_exists('opcache_compile_file')
            && function_exists('opcache_get_status')
            && is_array($status = @opcache_get_status(false))
            && ($status['opcache_enabled'] ?? false) === true
        ) {
            @opcache_compile_file($cacheFile);
        }

        return true;
    }

    public function clear(): void
    {
        $cacheFile = $this->getCacheFile();
        if (file_exists($cacheFile)) {
            unlink($cacheFile);
        }
    }

    private function getCacheFile(): string
    {
        $env = $this->isDevelopment() ? 'dev' : 'prod';
        return $this->cacheDir . "/routes_{$env}.php";
    }

    public function getCacheFilePath(): string
    {
        return $this->getCacheFile();
    }

    private function isDevelopment(): bool
    {
        return $this->context->getEnvironment() !== 'production';
    }

    public function getSignature(): string
    {
        return $this->computeSignature();
    }

    /**
     * @return array<int, string>
     */
    public function getSourceFiles(): array
    {
        return $this->getRouteSourceFiles();
    }

    public function getCachedSignature(): ?string
    {
        $cacheFile = $this->getCacheFile();
        if (!file_exists($cacheFile)) {
            return null;
        }

        $data = include $cacheFile;
        if (!is_array($data)) {
            return null;
        }

        return isset($data['signature']) && is_string($data['signature'])
            ? $data['signature']
            : null;
    }

    /**
     * Build a stable signature based on route sources and relevant config.
     */
    private function computeSignature(): string
    {
        $files = $this->getRouteSourceFiles();
        sort($files);

        $ctx = hash_init('sha256');
        hash_update($ctx, 'fmt:' . self::CACHE_FORMAT);
        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }
            $stat = @stat($file);
            if ($stat === false) {
                continue;
            }
            hash_update($ctx, $file);
            hash_update($ctx, (string) ($stat['mtime'] ?? 0));
            hash_update($ctx, (string) ($stat['size'] ?? 0));
        }
        // Application state the routes were registered under (ApplicationContext::setRouteSignatureInput).
        // Nothing is added when there is none, so the signature is unchanged for applications that set none.
        foreach ($this->context->routeSignatureInputs() as $name => $value) {
            hash_update($ctx, 'input:' . $name . '=' . $value);
        }

        return hash_final($ctx);
    }

    /**
     * @return array<int, string>
     */
    private function getRouteSourceFiles(): array
    {
        $files = [];

        // App route files
        $appRoutes = glob(base_path($this->context, 'routes/*.php')) ?: [];
        $files = array_merge($files, $appRoutes);

        // Framework route files (package root, not src/)
        $frameworkRoutes = glob(self::frameworkRoot() . '/routes/*.php') ?: [];
        $files = array_merge($files, $frameworkRoutes);

        // App controllers for attribute routing
        $appControllers = base_path($this->context, 'app/Controllers');
        $files = array_merge($files, $this->collectPhpFiles($appControllers));

        // Framework controllers (if any attribute routes are used)
        $frameworkControllers = dirname(__DIR__) . '/Controllers';
        $files = array_merge($files, $this->collectPhpFiles($frameworkControllers));

        // Config files (routing/versioning can depend on config)
        $whitelist = $this->getConfigWhitelist();
        if ($whitelist !== null) {
            foreach ($whitelist as $name) {
                $files[] = base_path($this->context, 'config/' . $name);
                $files[] = self::frameworkRoot() . '/config/' . $name;
            }
        } else {
            $appConfig = glob(base_path($this->context, 'config/*.php')) ?: [];
            $files = array_merge($files, $appConfig);

            $frameworkConfig = glob(self::frameworkRoot() . '/config/*.php') ?: [];
            $files = array_merge($files, $frameworkConfig);
        }

        return array_values(array_unique($files));
    }

    /**
     * The framework package root, where its `routes/` and `config/` directories live.
     */
    private static function frameworkRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @return array<int, string>
     */
    private function collectPhpFiles(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    /**
     * @return array<int, string>|null
     */
    private function getConfigWhitelist(): ?array
    {
        $value = env('ROUTE_CACHE_CONFIG_WHITELIST', '');
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $parts = array_map('trim', explode(',', $value));
        $parts = array_values(array_filter($parts, static fn(string $p): bool => $p !== ''));

        return $parts === [] ? null : $parts;
    }
}
