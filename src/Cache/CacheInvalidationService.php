<?php

namespace Glueful\Cache;

use Glueful\Helpers\CacheHelper;
use Glueful\Logging\FrameworkLogger;

class CacheInvalidationService
{
    /**
     * @var array<string, array{tags?: list<string>, keys?: list<string>}>
     */
    private static array $patterns = [];
    private static bool $enabled = true;
    /**
     * @var CacheStore<mixed>|null
     */
    private static ?CacheStore $cache = null;
    /**
     * @var array{invalidations:int, patterns_matched:int, keys_invalidated:int, errors:int}
     */
    private static array $stats = [
        'invalidations' => 0,
        'patterns_matched' => 0,
        'keys_invalidated' => 0,
        'errors' => 0
    ];

    /**
     * @var array<string, array{tags?: list<string>, keys?: list<string>}>
     */
    private static array $defaultPatterns = [
        'user_updated' => [
            'tags' => ['user_data', 'user_sessions', 'user_permissions'],
            'keys' => ['user_{id}', 'user_permissions_{id}', 'user_roles_{id}']
        ],
        'role_updated' => [
            'tags' => ['role_definitions', 'user_roles', 'role_permissions'],
            'keys' => ['role_{id}', 'role_permissions_{id}']
        ],
        'permission_updated' => [
            'tags' => ['permission_definitions', 'user_permissions', 'role_permissions'],
            'keys' => ['permission_{id}']
        ],
        'config_updated' => [
            'tags' => ['app_config', 'database_config', 'cache_config'],
            'keys' => ['config', 'app_settings']
        ],
        'notification_template_updated' => [
            'tags' => ['notification_templates'],
            'keys' => ['notification_template_{id}', 'notification_templates']
        ],
        'file_uploaded' => [
            'tags' => ['file_metadata'],
            'keys' => ['file_list', 'recent_uploads']
        ],
        'auth_session_created' => [
            'tags' => ['auth_cache'],
            'keys' => ['active_sessions']
        ],
        'auth_session_destroyed' => [
            'tags' => ['auth_cache', 'user_sessions'],
            'keys' => ['session_{session_id}', 'user_sessions_{user_id}']
        ]
    ];

    public static function enable(): void
    {
        self::$enabled = true;
        self::registerDefaultPatterns();
    }

    public static function disable(): void
    {
        self::$enabled = false;
    }

    public static function isEnabled(): bool
    {
        return self::$enabled && self::getCacheInstance() !== null && CacheTaggingService::isEnabled();
    }

    /**
     * @return CacheStore<mixed>|null
     */
    private static function getCacheInstance(): ?CacheStore
    {
        if (self::$cache === null) {
            try {
                self::$cache = CacheHelper::createCacheInstance();
            } catch (\Exception $e) {
                // Cache not available
                self::$cache = null;
            }
        }
        return self::$cache;
    }

    /**
     * @param array{tags?: list<string>, keys?: list<string>} $pattern
     */
    public static function registerPattern(string $event, array $pattern): void
    {
        if (!self::isEnabled()) {
            return;
        }

        self::validatePattern($pattern);
        self::$patterns[$event] = $pattern;
    }

    /**
     * @param array<string, array{tags?: list<string>, keys?: list<string>}> $patterns
     */
    public static function registerPatterns(array $patterns): void
    {
        foreach ($patterns as $event => $pattern) {
            self::registerPattern($event, $pattern);
        }
    }

    public static function removePattern(string $event): void
    {
        unset(self::$patterns[$event]);
    }

    /**
     * @return array<string, array{tags?: list<string>, keys?: list<string>}>
     */
    public static function getPatterns(): array
    {
        return self::$patterns;
    }

    /**
     * @param array<string, string|int|list<string|int>> $context
     * @return array<string, mixed>
     */
    public static function invalidateByEvent(string $event, array $context = []): array
    {
        if (!self::isEnabled()) {
            return ['status' => 'disabled'];
        }

        if (!isset(self::$patterns[$event])) {
            return [
                'status' => 'no_pattern',
                'event' => $event,
                'message' => "No invalidation pattern registered for event: $event"
            ];
        }

        $pattern = self::$patterns[$event];
        $results = [
            'status' => 'completed',
            'event' => $event,
            'context' => $context,
            'invalidated_tags' => [],
            'invalidated_keys' => [],
            'errors' => []
        ];

        try {
            if (isset($pattern['tags']) && is_array($pattern['tags'])) {
                foreach ($pattern['tags'] as $tag) {
                    $tagResult = CacheTaggingService::invalidateByTag($tag);
                    if ($tagResult['status'] === 'completed') {
                        $results['invalidated_tags'][$tag] = $tagResult;
                        self::$stats['patterns_matched']++;
                    } else {
                        $results['errors'][] = "Failed to invalidate tag: $tag";
                        self::$stats['errors']++;
                    }
                }
            }

            if (isset($pattern['keys']) && is_array($pattern['keys'])) {
                foreach ($pattern['keys'] as $keyPattern) {
                    $keys = self::expandKeyPattern($keyPattern, $context);
                    foreach ($keys as $key) {
                        try {
                            $cache = self::getCacheInstance();
                            if ($cache !== null) {
                                try {
                                    $cache->delete($key);
                                    $results['invalidated_keys'][] = $key;
                                    self::$stats['keys_invalidated']++;
                                } catch (\Exception $e) {
                                    FrameworkLogger::for(null)->warning(
                                        'Cache delete failed',
                                        ['key' => $key, 'error' => $e->getMessage()]
                                    );
                                    $results['errors'][] = "Failed to delete key '$key': " . $e->getMessage();
                                    self::$stats['errors']++;
                                }
                            } else {
                                $results['errors'][] = "Cache not available for key '$key'";
                                self::$stats['errors']++;
                            }
                        } catch (\Exception $e) {
                            $results['errors'][] = "Failed to invalidate key '$key': " . $e->getMessage();
                            self::$stats['errors']++;
                        }
                    }
                }
            }

            self::$stats['invalidations']++;
        } catch (\Exception $e) {
            $results['errors'][] = "Pattern execution failed: " . $e->getMessage();
            self::$stats['errors']++;
        }

        return $results;
    }

    /**
     * @param list<string> $events
     * @param array<string, string|int|list<string|int>> $context
     * @return array<string, mixed>
     */
    public static function invalidateByEvents(array $events, array $context = []): array
    {
        if (!self::isEnabled()) {
            return ['status' => 'disabled'];
        }

        $results = [
            'status' => 'completed',
            'events' => $events,
            'context' => $context,
            'results' => [],
            'summary' => [
                'total_events' => count($events),
                'successful_events' => 0,
                'failed_events' => 0,
                'total_invalidated_keys' => 0,
                'total_errors' => 0
            ]
        ];

        foreach ($events as $event) {
            $eventResult = self::invalidateByEvent($event, $context);
            $results['results'][$event] = $eventResult;

            if ($eventResult['status'] === 'completed') {
                $results['summary']['successful_events']++;
                if (isset($eventResult['invalidated_keys'])) {
                    $results['summary']['total_invalidated_keys'] += count($eventResult['invalidated_keys']);
                }
            } else {
                $results['summary']['failed_events']++;
            }

            if (isset($eventResult['errors'])) {
                $results['summary']['total_errors'] += count($eventResult['errors']);
            }
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function onEvent(string $event, array $data = []): void
    {
        if (!self::isEnabled()) {
            return;
        }

        try {
            self::invalidateByEvent($event, $data);
        } catch (\Exception $e) {
            FrameworkLogger::for(null)->warning(
                'Cache invalidation failed for event',
                ['event' => $event, 'error' => $e->getMessage()]
            );
        }
    }

    /**
     * @param null|object $dispatcher Dispatcher with addListener(string, callable): void
     */
    public static function registerWithEventDispatcher(?object $dispatcher = null): void
    {
        if (!self::isEnabled()) {
            return;
        }

        if ($dispatcher === null || !method_exists($dispatcher, 'addListener')) {
            // Skip registration if no usable dispatcher provided
            return;
        }

        $events = array_keys(self::$patterns);
        foreach ($events as $event) {
            // Use Symfony EventDispatcher interface
            $dispatcher->addListener($event, [self::class, 'onEvent']);
        }
    }

    /**
     * @return array{
     *   enabled: bool,
     *   registered_patterns: int,
     *   statistics: array{invalidations:int, patterns_matched:int, keys_invalidated:int, errors:int},
     *   patterns: list<string>
     * }
     */
    public static function getStats(): array
    {
        return [
            'enabled' => self::isEnabled(),
            'registered_patterns' => count(self::$patterns),
            'statistics' => self::$stats,
            'patterns' => array_keys(self::$patterns)
        ];
    }

    public static function resetStats(): void
    {
        self::$stats = [
            'invalidations' => 0,
            'patterns_matched' => 0,
            'keys_invalidated' => 0,
            'errors' => 0
        ];
    }

    /**
     * @return array<string, int|string>
     */
    public static function warmupPatterns(): array
    {
        if (!self::isEnabled()) {
            return ['status' => 'disabled'];
        }

        self::registerDefaultPatterns();

        return [
            'status' => 'completed',
            'patterns_loaded' => count(self::$patterns),
            'event_listeners_registered' => count(self::$patterns)
        ];
    }

    private static function registerDefaultPatterns(): void
    {
        foreach (self::$defaultPatterns as $event => $pattern) {
            self::$patterns[$event] = $pattern;
        }
    }

    /**
     * @param array{tags?: list<string>, keys?: list<string>} $pattern
     */
    private static function validatePattern(array $pattern): void
    {
        if (!isset($pattern['tags']) && !isset($pattern['keys'])) {
            throw new \InvalidArgumentException("Pattern must contain either 'tags' or 'keys' array");
        }

        if (isset($pattern['tags']) && !is_array($pattern['tags'])) {
            throw new \InvalidArgumentException("Pattern 'tags' must be an array");
        }

        if (isset($pattern['keys']) && !is_array($pattern['keys'])) {
            throw new \InvalidArgumentException("Pattern 'keys' must be an array");
        }
    }

    /**
     * @param array<string, string|int|list<string|int>> $context
     * @return list<string>
     */
    private static function expandKeyPattern(string $pattern, array $context): array
    {
        $keys = [];

        if (strpos($pattern, '{') === false) {
            $keys[] = $pattern;
            return $keys;
        }

        preg_match_all('/\{(\w+)\}/', $pattern, $matches);
        $placeholders = $matches[1];

        if (count($placeholders) === 0) {
            $keys[] = $pattern;
            return $keys;
        }

        $expandedPattern = $pattern;
        foreach ($placeholders as $placeholder) {
            if (isset($context[$placeholder])) {
                $value = $context[$placeholder];
                if (is_array($value)) {
                    foreach ($value as $val) {
                        $tempPattern = str_replace('{' . $placeholder . '}', (string) $val, $expandedPattern);
                        if (!in_array($tempPattern, $keys, true)) {
                            $keys[] = $tempPattern;
                        }
                    }
                } else {
                    $expandedPattern = str_replace('{' . $placeholder . '}', (string) $value, $expandedPattern);
                }
            } else {
                $expandedPattern = str_replace('{' . $placeholder . '}', '*', $expandedPattern);
            }
        }

        if (!in_array($expandedPattern, $keys, true) && strpos($expandedPattern, '{') === false) {
            $keys[] = $expandedPattern;
        }

        return array_values(array_unique($keys));
    }
}
