<?php

declare(strict_types=1);

namespace Glueful\Http;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Auth\UserIdentity;
use Glueful\Auth\TokenManager;
use Glueful\Auth\SessionCacheManager;
use Glueful\Logging\FrameworkLogger;

/**
 * Request User Context
 *
 * Provides request-level caching of user authentication data to avoid
 * repeated database queries and token validation during a single request.
 *
 * Features:
 * - Single authentication check per request
 * - Cached session data
 * - Lazy loading of user information
 * - Permission result caching
 * - Request-scoped singleton pattern
 *
 * @package Glueful\Http
 */
class RequestUserContext
{
    private static ?ApplicationContext $context = null;

    public static function setContext(?ApplicationContext $context): void
    {
        self::$context = $context;
    }
/** @var \Glueful\Permissions\Gate|null */
    private ?\Glueful\Permissions\Gate $gate = null;

/** @var array<string,mixed> */
    private array $permissionsConfig = [];

    /**
     * @phpstan-type AuthSessionUser array{
     *   uuid?: string,
     *   username?: string,
     *   roles?: list<string>,
     *   permissions?: array<string, list<string>>|list<string>,
     *   permission_hash?: string|null
     * }
     * @phpstan-type AuthSessionPayload array{
     *   id?: string,
     *   token?: string,
     *   user: AuthSessionUser,
     *   created_at?: int,
     *   last_activity?: int,
     *   provider?: string,
     *   permissions_loaded_at?: int
     * }
     */
    /** @var array<string, self> Contexts requested under an explicit request id */
    private static array $instances = [];

    /** The current request's context; reset in place between requests */
    private static ?self $current = null;

    /** @var string|null Cached authentication token */
    private ?string $token = null;

    /** @var array<string, mixed>|null Cached session data */
    private ?array $sessionData = null; // @phpstan-var AuthSessionPayload|null

    /** @var UserIdentity|null Cached user object */
    private ?UserIdentity $user = null;

    /** @var array<string, bool> Cached permission results */
    private array $permissionCache = [];

    /** @var array<string, mixed> Cached user roles and capabilities */
    private array $userCapabilities = [];

    /** @var bool Whether authentication has been attempted */
    private bool $authAttempted = false;

    /** @var bool Whether user is authenticated */
    private bool $isAuthenticated = false;

    /** @var array<string, mixed> Request metadata */
    private array $requestMetadata = [];

    /** @var string Request ID for tracking */
    private string $requestId;

    /**
     * Private constructor to enforce singleton pattern
     */
    private function __construct(string $requestId)
    {
        $this->requestId = $requestId;
        $this->requestMetadata = self::captureRequestMetadata();
    }

    /** @return array<string, mixed> */
    private static function captureRequestMetadata(): array
    {
        return [
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'unknown',
            'request_uri' => $_SERVER['REQUEST_URI'] ?? 'unknown',
            'request_method' => $_SERVER['REQUEST_METHOD'] ?? 'GET',
            'timestamp' => time(),
        ];
    }

    /**
     * Get request-scoped instance
     *
     * @param string|null $requestId Optional request ID for tracking
     * @return self Request user context instance
     */
    public static function getInstance(?string $requestId = null): self
    {
        if ($requestId === null) {
            // One current context per process, refreshed in place by resetRequestState() so
            // every holder (the container, middleware, controllers) sees the new request.
            return self::$current ??= new self(self::generateRequestId());
        }

        if (!isset(self::$instances[$requestId])) {
            self::$instances[$requestId] = new self($requestId);
        }

        return self::$instances[$requestId];
    }

    /**
     * Forget the previous request's user, token, session and permission caches.
     *
     * Called at the start and end of every request. In a long-running worker the same
     * process serves many requests, and this context is shared, so without the reset the
     * first authenticated user stayed attached to every later request.
     */
    public static function resetRequestState(): void
    {
        self::$current?->reset(self::generateRequestId());
        self::$instances = [];
    }

    private function reset(string $requestId): void
    {
        $this->requestId = $requestId;
        $this->requestMetadata = self::captureRequestMetadata();
        $this->token = null;
        $this->sessionData = null;
        $this->user = null;
        $this->permissionCache = [];
        $this->userCapabilities = [];
        $this->authAttempted = false;
        $this->isAuthenticated = false;
    }

    /**
     * Initialize user context with authentication check
     *
     * @return self Fluent interface
     */
    public function initialize(): self
    {
        if ($this->authAttempted) {
            return $this;
        }

        $this->authAttempted = true;

        try {
            // Extract token once per request
            $this->token = $this->getTokenManager()->extractTokenFromRequest();
            if ($this->token !== null) {
                // Get optimized session data with context-aware caching
                $context = [
                'request_id' => $this->requestId,
                'ip_address' => $this->requestMetadata['ip_address'],
                'user_agent' => $this->requestMetadata['user_agent']
                ];
                if (self::$context === null) {
                    return $this;
                }
                $sessionCacheManager = container(self::$context)->get(SessionCacheManager::class);
                $this->sessionData = $sessionCacheManager->getOptimizedSession($this->token, $context);
                if ($this->sessionData !== null) {
                    // Session is the source of truth for runtime user context.
                    $this->user = $this->buildUserFromSession($this->sessionData);

                    if ($this->user !== null) {
                        $this->isAuthenticated = true;
                        // Pre-cache user capabilities with enhanced permission data
                        $this->loadUserCapabilities();
                    }
                } else {
                    // Last-resort fallback when session lookup is unavailable.
                    $this->user = $this->buildUserFromToken($this->token);
                    if ($this->user !== null) {
                        $this->isAuthenticated = true;
                    }
                }
            }
        } catch (\Exception $e) {
            // Log authentication error but don't throw
            FrameworkLogger::for(self::$context)->warning('RequestUserContext initialization failed', [
                'error' => $e->getMessage(),
            ]);
            $this->isAuthenticated = false;
        }

        return $this;
    }

    /**
     * Get authenticated user
     *
     * @return UserIdentity|null Authenticated user or null
     */
    public function getUser(): ?UserIdentity
    {
        $this->initialize();
        return $this->user;
    }

    /**
     * Get user UUID
     *
     * @return string|null User UUID or null
     */
    public function getUserUuid(): ?string
    {
        return $this->getUser()?->uuid();
    }

    /**
     * Get authentication token
     *
     * @return string|null Authentication token or null
     */
    public function getToken(): ?string
    {
        $this->initialize();
        return $this->token;
    }

    /**
     * Get session data
     *
     * @return array<string, mixed>|null Session data or null
     */
    public function getSessionData(): ?array
    {
        $this->initialize();
        return $this->sessionData;
    }

    /**
     * Check if user is authenticated
     *
     * @return bool True if authenticated
     */
    public function isAuthenticated(): bool
    {
        $this->initialize();
        return $this->isAuthenticated;
    }

    /**
     * Check if user is admin (cached)
     *
     * Uses AuthenticationManager's permission-based admin check for proper validation
     *
     * @return bool True if user is admin
     */
    public function isAdmin(): bool
    {
        $cacheKey = 'is_admin';

        if (!isset($this->permissionCache[$cacheKey])) {
            $user = $this->getUser();
            if ($user === null) {
                $this->permissionCache[$cacheKey] = false;
            } else {
                // Use AuthenticationManager's proper admin check
                $userData = $user->toArray();

                // Get AuthenticationManager instance
                $context = self::$context;
                if ($context === null) {
                    $this->permissionCache[$cacheKey] = false;
                } else {
                    $authManager = app($context, \Glueful\Auth\AuthenticationManager::class);
                    $this->permissionCache[$cacheKey] = $authManager->isAdmin($userData);
                }
            }
        }

        return $this->permissionCache[$cacheKey];
    }

    /**
     * Check permission with caching
     *
     * @param string $permission Permission to check
     * @param string $resource Resource identifier
     * @param array<string, mixed> $context Additional context
     * @return bool True if user has permission
     */
    public function hasPermission(string $permission, string $resource = 'system', array $context = []): bool
    {
        $encodedContext = json_encode($context);
        $cacheKey = sprintf(
            'permission:%s:%s:%s',
            $permission,
            $resource,
            md5($encodedContext === false ? '' : $encodedContext)
        );

        if (!isset($this->permissionCache[$cacheKey])) {
            $user = $this->getUser();

            if ($user === null) {
                $this->permissionCache[$cacheKey] = false;
            } elseif ($this->isAdmin()) {
                $this->permissionCache[$cacheKey] = true;
            } else {
                // Use session-cached permissions for fast checking
                $this->permissionCache[$cacheKey] = $this->checkSessionPermission($permission, $resource, $context);
            }
        }

        return $this->permissionCache[$cacheKey];
    }

    /**
     * Get user roles (cached)
     *
     * @return array<string> User roles
     */
    public function getUserRoles(): array
    {
        $cacheKey = 'user_roles';

        if (!isset($this->userCapabilities[$cacheKey])) {
            $user = $this->getUser();

            if ($user === null) {
                $this->userCapabilities[$cacheKey] = [];
            } else {
                // Load roles from session data (nested in user object)
                $this->userCapabilities[$cacheKey] = $this->sessionData['user']['roles'] ?? [];
            }
        }

        return $this->userCapabilities[$cacheKey];
    }

    /**
     * Get user permissions (cached)
     *
     * @return array<string> User permissions
     */
    public function getUserPermissions(): array
    {
        $cacheKey = 'user_permissions';

        if (!isset($this->userCapabilities[$cacheKey])) {
            $user = $this->getUser();

            if ($user === null) {
                $this->userCapabilities[$cacheKey] = [];
            } else {
                // Load permissions from session data (nested in user object)
                $this->userCapabilities[$cacheKey] = $this->sessionData['user']['permissions'] ?? [];
            }
        }

        return $this->userCapabilities[$cacheKey];
    }

    /**
     * Check permission using session-cached data with fallback
     *
     * Fast permission checking using pre-loaded session permissions with
     * fallback to PermissionHelper for authoritative validation.
     *
     * @param string $permission Permission to check
     * @param string $resource Resource identifier
     * @param array<string, mixed> $context Additional context
     * @return bool True if user has permission
     */
    private function checkSessionPermission(string $permission, string $resource, array $context): bool
    {
        // Get session-cached permissions
        $userPermissions = $this->getUserPermissions();

        // Try cached permissions first (fast path)
        if (count($userPermissions) > 0) {
            // Check for direct permission match
            if ($this->hasDirectPermission($userPermissions, $permission, $resource)) {
                return true;
            }

            // Check for wildcard permission match
            if ($this->hasWildcardPermission($userPermissions, $permission, $resource)) {
                return true;
            }

            // Check for role-based permissions
            if ($this->hasRoleBasedPermission($permission, $resource, $context)) {
                return true;
            }
        }

        // Fallback: Use PermissionHelper for authoritative check
        // This handles cases where:
        // - Session cache is incomplete
        // - Dynamic permissions not cached
        // - RBAC provider has additional permissions
        $userUuid = $this->getUserUuid();
        if ($userUuid === null) {
            return false;
        }

        try {
            // Create permission context for the check
            $permissionContext = new \Glueful\Permissions\PermissionContext(
                data: $context,
                ipAddress: $this->requestMetadata['ip_address'] ?? null,
                userAgent: $this->requestMetadata['user_agent'] ?? null,
                requestId: $this->requestId
            );

            return \Glueful\Permissions\Helpers\PermissionHelper::hasPermission(
                $userUuid,
                $permission,
                $resource,
                $permissionContext->toArray()
            );
        } catch (\Throwable $e) {
            // Log error but don't throw - fail securely
            FrameworkLogger::for(self::$context)->warning('RequestUserContext permission fallback failed', [
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Check for direct permission match in session data
     *
     * @param array<mixed> $userPermissions User permissions from session
     * @param string $permission Permission to check
     * @param string $resource Resource identifier
     * @return bool True if direct match found
     */
    private function hasDirectPermission(array $userPermissions, string $permission, string $resource): bool
    {
        // Check resource-specific permissions
        if (isset($userPermissions[$resource]) && in_array($permission, $userPermissions[$resource], true)) {
            return true;
        }

        // Check system-wide permissions
        if (isset($userPermissions['system']) && in_array($permission, $userPermissions['system'], true)) {
            return true;
        }

        // Check flat permission array (backward compatibility)
        if (in_array($permission, $userPermissions, true)) {
            return true;
        }

        return false;
    }

    /**
     * Check for wildcard permission match
     *
     * @param array<mixed> $userPermissions User permissions from session
     * @param string $permission Permission to check
     * @param string $resource Resource identifier
     * @return bool True if wildcard match found
     */
    private function hasWildcardPermission(array $userPermissions, string $permission, string $resource): bool
    {
        $wildcardPermissions = array_merge(
            $userPermissions[$resource] ?? [],
            $userPermissions['system'] ?? [],
            $userPermissions
        );

        foreach ($wildcardPermissions as $userPerm) {
            if (fnmatch($userPerm, $permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check for role-based permissions
     *
     * @param string $permission Permission to check
     * @param string $resource Resource identifier
     * @param array<string, mixed> $context Additional context
     * @return bool True if role grants permission
     */
    private function hasRoleBasedPermission(string $permission, string $resource, array $context): bool
    {
        // Ensure gate present (fallback lazy init with defaults)
        if ($this->gate === null) {
            $strategy = $this->permissionsConfig['strategy'] ?? 'affirmative';
            $allowOverride = (bool)($this->permissionsConfig['allow_deny_override'] ?? false);
            $this->gate = new \Glueful\Permissions\Gate($strategy, $allowOverride);
        }

        $identity = $this->getUser() ?? new UserIdentity('anonymous');

        // Prepare Gate Context from available request attributes / provided context
        $tenantId   = $context['tenant_id']   ?? ($this->requestMetadata['tenant_id'] ?? null);
        $routeParams = $context['route_params'] ?? ($this->requestMetadata['route_params'] ?? []);
        $jwtClaims  = $context['jwt_claims']  ?? [];
        $extra      = $context['extra']       ?? [];
        if (isset($context['ownerId'])) {
            $extra['ownerId'] = $context['ownerId'];
        }

        $gateCtx = new \Glueful\Permissions\Context(
            tenantId: is_string($tenantId) ? $tenantId : null,
            routeParams: is_array($routeParams) ? $routeParams : [],
            jwtClaims: is_array($jwtClaims) ? $jwtClaims : [],
            extra: is_array($extra) ? $extra : []
        );

        // Resource object (if any) can be passed via context
        $resourceObj = $context['resource_obj'] ?? null;

        $decision = $this->gate->decide($identity, $permission, $resourceObj, $gateCtx);
        return $decision === \Glueful\Permissions\Vote::GRANT;
    }

    /**
     * Get request metadata for audit logging
     *
     * @return array<string, mixed> Request metadata
     */
    public function getRequestMetadata(): array
    {
        return $this->requestMetadata;
    }

    /**
     * Get audit context data
     *
     * @return array<string, mixed> Audit context with user and request data
     */
    public function getAuditContext(): array
    {
        $user = $this->getUser();
        return array_merge($this->requestMetadata, [
        'user_uuid' => $user?->uuid(),
        'session_id' => $this->sessionData['session_id'] ?? null,
        'request_id' => $this->requestId,
        'is_authenticated' => $this->isAuthenticated(),
        'is_admin' => $this->isAdmin()
        ]);
    }

    /**
     * Cache custom user data
     *
     * @param string $key Cache key
     * @param mixed $value Value to cache
     * @return self Fluent interface
     */
    public function cacheUserData(string $key, mixed $value): self
    {
        $this->userCapabilities[$key] = $value;
        return $this;
    }

    /**
     * Get cached user data
     *
     * @param string $key Cache key
     * @param mixed $default Default value if not found
     * @return mixed Cached value or default
     */
    public function getCachedUserData(string $key, mixed $default = null): mixed
    {
        return $this->userCapabilities[$key] ?? $default;
    }

    /**
     * Load user capabilities and roles
     *
     * @return void
     */
    private function loadUserCapabilities(): void
    {
        if ($this->user === null || $this->sessionData === null) {
            return;
        }

        // Pre-load common capabilities from session data
        // Note: permissions and roles are nested in the user object
        $capabilities = [
        'user_roles' => $this->sessionData['user']['roles'] ?? [],
        'user_permissions' => $this->sessionData['user']['permissions'] ?? [],
        'permission_hash' => $this->sessionData['user']['permission_hash'] ?? null
        ];

        $this->userCapabilities = array_merge($this->userCapabilities, $capabilities);
    }

    /** @param array<string, mixed> $sessionData */
    private function buildUserFromSession(array $sessionData): ?UserIdentity
    {
        $sessionUser = is_array($sessionData['user'] ?? null) ? $sessionData['user'] : [];
        $userUuid = isset($sessionUser['uuid'])
            ? (string) $sessionUser['uuid']
            : (string) ($sessionData['user_uuid'] ?? '');
        if ($userUuid === '') {
            return null;
        }

        $roles = is_array($sessionUser['roles'] ?? null) ? array_values($sessionUser['roles']) : [];
        $permissions = is_array($sessionUser['permissions'] ?? null) ? $sessionUser['permissions'] : [];

        $identity = new UserIdentity(
            uuid: $userUuid,
            roles: $roles,
            scopes: [],
            attributes: ['permissions' => $permissions],
            email: isset($sessionUser['email']) ? (string) $sessionUser['email'] : null,
            username: isset($sessionUser['username']) ? (string) $sessionUser['username'] : null,
            status: isset($sessionUser['status']) ? (string) $sessionUser['status'] : null,
        );

        $sessionUuid = isset($sessionData['id']) ? (string) $sessionData['id'] : null;
        $provider = isset($sessionData['provider']) ? (string) $sessionData['provider'] : null;
        if ($sessionUuid !== null && $provider !== null) {
            $identity = $identity->withSession($sessionUuid, $provider);
        }

        return $identity;
    }

    private function buildUserFromToken(string $token): ?UserIdentity
    {
        try {
            $jwtPayload = \Glueful\Auth\JWTService::decode($token);
            if ($jwtPayload === null) {
                return null;
            }

            $userUuid = isset($jwtPayload['sub']) ? (string) $jwtPayload['sub'] : (string) ($jwtPayload['uuid'] ?? '');
            if ($userUuid === '') {
                return null;
            }

            $identity = new UserIdentity($userUuid);
            if (isset($jwtPayload['sid'])) {
                $identity = $identity->withSession((string) $jwtPayload['sid'], 'jwt');
            }
            return $identity;
        } catch (\Exception $e) {
            FrameworkLogger::for(self::$context)->warning('Failed to build user from token', [
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Generate unique request ID
     *
     * @return string Request ID
     */
    private static function generateRequestId(): string
    {
        $header = $_SERVER['HTTP_X_REQUEST_ID'] ?? null;

        return is_string($header) && $header !== '' ? $header : uniqid('req_', true);
    }

    /**
     * Clear cached permission result
     *
     * @param string|null $key Specific cache key or null for all
     * @return self Fluent interface
     */
    public function clearPermissionCache(?string $key = null): self
    {
        if ($key === null) {
            $this->permissionCache = [];
        } else {
            unset($this->permissionCache[$key]);
        }

        return $this;
    }

    /**
     * Update token after refresh
     *
     * Updates the cached token and refreshes session data without losing
     * other cached information. This is used when tokens are refreshed
     * within the same request.
     *
     * @param string $newToken New access token
     * @return self Fluent interface
     */
    public function updateToken(string $newToken): self
    {
        // Update the cached token
        $this->token = $newToken;

        // Clear only authentication-related caches
        $this->sessionData = null;
        $this->user = null;

        // Keep permission cache since permissions haven't changed
        // Only clear the admin check since it may depend on session data
        unset($this->permissionCache['is_admin']);

        // Re-initialize with the new token
        $this->authAttempted = false;
        return $this->initialize();
    }

    /**
     * Refresh user data from session
     *
     * @return self Fluent interface
     */
    public function refresh(): self
    {
        $this->authAttempted = false;
        $this->permissionCache = [];
        $this->userCapabilities = [];
        $this->sessionData = null;
        $this->user = null;
        $this->token = null;
        $this->isAuthenticated = false;

        return $this->initialize();
    }

    /**
     * Get cached statistics
     *
     * @return array<string, mixed> Cache statistics
     */
    public function getCacheStats(): array
    {
        return [
        'permission_cache_size' => count($this->permissionCache),
        'capabilities_cache_size' => count($this->userCapabilities),
        'auth_attempted' => $this->authAttempted,
        'is_authenticated' => $this->isAuthenticated,
        'has_user' => $this->user !== null,
        'has_session' => $this->sessionData !== null,
        'request_id' => $this->requestId
        ];
    }

    private function getTokenManager(): \Glueful\Auth\TokenManager
    {
        if (self::$context !== null && self::$context->hasContainer()) {
            return self::$context->getContainer()->get(\Glueful\Auth\TokenManager::class);
        }

        return new \Glueful\Auth\TokenManager(self::$context);
    }

    /**
     * Cleanup request-scoped instances
     *
     * @return void
     */
    public static function cleanup(): void
    {
        self::resetRequestState();
    }

/** Inject the Gate (recommended via container) */
    public function setGate(\Glueful\Permissions\Gate $gate): void
    {
        $this->gate = $gate;
    }

/**
     * Inject permissions config (array from config/permissions.php)
     * @param array<string, mixed> $config
     */
    public function setPermissionsConfig(array $config): void
    {
        $this->permissionsConfig = $config;
    }
}
