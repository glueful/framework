<?php

declare(strict_types=1);

namespace Glueful\Routing\Middleware;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Routing\RouteMiddleware;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use Glueful\Auth\ApiKeyAuthenticationProvider;
use Glueful\Auth\AuthenticationManager;
use Glueful\Auth\JwtAuthenticationProvider;
use Glueful\Auth\JWTService;
use Glueful\Auth\TokenManager;
use Glueful\Auth\UserIdentity;
use Psr\Container\ContainerInterface;
use Glueful\Http\Exceptions\Domain\AuthenticationException;
use Glueful\Permissions\Exceptions\UnauthorizedException as PermissionUnauthorizedException;
use Glueful\Bindings\Exceptions\BindingConflictException;
use Glueful\Events\Http\HttpAuthFailureEvent;
use Glueful\Events\Http\HttpAuthSuccessEvent;
use Glueful\Events\EventService;
use Psr\Log\LoggerInterface;
use Glueful\Support\SensitiveParamRedactor;
use Glueful\Logging\FrameworkLogger;

/**
 * Enterprise Authentication Middleware for Next-Gen Router
 *
 * Full-featured authentication middleware with enterprise capabilities:
 * - Multiple authentication provider support (JWT, API Key, etc.)
 * - Event dispatching for auth success/failure
 * - Comprehensive logging with PSR logger
 * - Token expiration validation
 * - Refresh token handling
 * - Admin privilege checking
 * - Container/DI integration
 */
class AuthMiddleware implements RouteMiddleware
{
    private ?ApplicationContext $context;

    private AuthenticationManager $authManager;
    private ?ContainerInterface $container;
    private ?LoggerInterface $logger = null;
    /** @var array<string> */
    private array $providerNames = [];
    private bool $validateExpiration = true;
    private bool $enableEventDispatch = true;
    private bool $enableDetailedLogging = true;

    /**
     * Create authentication middleware with enterprise features
     *
     * @param AuthenticationManager|null $authManager Custom auth manager
     * @param ContainerInterface|null $container DI container for services
     * @param array<string> $providerNames Authentication providers to use
     * @param array<string, mixed> $options Additional options
     * @param ApplicationContext|null $context Application context
     */
    public function __construct(
        ?AuthenticationManager $authManager = null,
        ?ContainerInterface $container = null,
        array $providerNames = [],
        array $options = [],
        ?ApplicationContext $context = null
    ) {
        $this->context = $context;
        // Setup container
        $this->container = $container ?? $this->getDefaultContainer();

        if ($authManager !== null) {
            $this->authManager = $authManager;
        } elseif ($this->container !== null && $this->container->has(AuthenticationManager::class)) {
            $this->authManager = $this->container->get(AuthenticationManager::class);
        } elseif ($this->context !== null && $this->context->hasContainer()) {
            $this->authManager = $this->context->getContainer()->get(AuthenticationManager::class);
        } else {
            $this->authManager = new AuthenticationManager(new JwtAuthenticationProvider($this->context));
        }

        // Setup logger
        if ($this->container !== null && $this->container->has(LoggerInterface::class)) {
            $loggerFromContainer = $this->container->get(LoggerInterface::class);
            if ($loggerFromContainer instanceof LoggerInterface) {
                $this->logger = $loggerFromContainer;
            }
        }

        // Configure providers (default to JWT and API key if not specified)
        $this->providerNames = count($providerNames) > 0 ? $providerNames : ['jwt', 'api_key'];

        // Apply options
        $this->validateExpiration = (bool)($options['validate_expiration'] ?? true);
        $this->enableEventDispatch = (bool)($options['enable_events'] ?? true);
        $this->enableDetailedLogging = (bool)($options['enable_logging'] ?? true);
    }

    /**
     * Handle authentication check with enterprise features
     *
     * @param Request $request The HTTP request
     * @param callable $next Next handler in pipeline
     * @param mixed ...$params Optional parameters (e.g., 'admin' for admin routes)
     * @return mixed Response
     */
    public function handle(Request $request, callable $next, mixed ...$params): mixed
    {
        $requiresAdmin = in_array('admin', $params, true);
        $optional = in_array('optional', $params, true);
        $requestIdValue = $request->attributes->get('request_id', uniqid('req_', true));
        $requestId = is_string($requestIdValue) ? $requestIdValue : uniqid('req_', true);

        try {
            $token = $this->extractAuthenticationCredentials($request);

            if ($token === null) {
                if (!$optional) {
                    $this->logAuthFailure('Missing authentication credentials', $request, $requestId);
                    $this->dispatchAuthFailureEvent('missing_credentials', $request);
                    return $this->unauthorized('Authentication required');
                }
            } else {
                // Authenticate with configured providers
                $user = $this->authenticateRequest($request, $token);

                if ($user === null) {
                    if ($this->isExpiredAccessToken($token)) {
                        $this->logAuthFailure('Token expired', $request, $requestId, $token);
                        $this->dispatchAuthFailureEvent('token_expired', $request, $token);
                        return $this->tokenExpired(true);
                    }

                    $this->logAuthFailure('Authentication failed', $request, $requestId, $token);
                    $this->dispatchAuthFailureEvent('authentication_failed', $request, $token);
                    return $this->unauthorized('Invalid credentials');
                }

                // Validate token expiration if enabled
                if ($this->validateExpiration) {
                    $expirationResult = $this->validateTokenExpiration($user);
                    if ($expirationResult !== null) {
                        return $expirationResult;
                    }
                }

                // Check admin requirement if needed
                if ($requiresAdmin && !$this->isAdmin($user)) {
                    $this->logAuthFailure('Admin access denied', $request, $requestId, $token);
                    $this->dispatchAuthFailureEvent('insufficient_permissions', $request, $token);
                    return $this->forbidden('Admin access required');
                }

                // Store authenticated user in request
                $request->attributes->set('user', $user);
                $request->attributes->set('auth_provider', $user['auth_provider'] ?? 'unknown');

                // Auto-enrich request with auth attributes
                $this->autoEnrichRequest($request, $user);

                // Guarantee auth.user is populated. The enricher only sets it when the identity lives in
                // the session context; for provider-based auth (API key, etc.) it can be absent, which
                // silently fail-closes permission gates and drops audit attribution. Synthesise a basic
                // UserIdentity from the authenticated user data so auth.user is never null after auth.
                if (!$request->attributes->has('auth.user')) {
                    $identity = $this->identityFromUserArray($user);
                    if ($identity !== null) {
                        $request->attributes->set('auth.user', $identity);
                    }
                }

                // Likewise auth.user.uuid: the enricher derives it from the session/JWT, so an
                // API-key request was left without it. Take it from the authenticated identity.
                $authUser = $request->attributes->get('auth.user');
                if (!$request->attributes->has('auth.user.uuid') && $authUser instanceof UserIdentity) {
                    $request->attributes->set('auth.user.uuid', $authUser->uuid());
                }

                // Log successful authentication
                $this->logAuthSuccess($user, $request, $requestId, $token);
                $this->dispatchAuthSuccessEvent($request, $user, $token);

                // Log access if auth manager supports it
                try {
                    $this->authManager->logAccess($user, $request);
                } catch (\Throwable) {
                    // Method doesn't exist or logging failed, ignore silently
                }
            }
        } catch (AuthenticationException $e) {
            return $this->handleAuthenticationException($e, $request, $requestId);
        } catch (PermissionUnauthorizedException $e) {
            // Re-throw permission exceptions to be handled by the exception handler
            throw $e;
        } catch (BindingConflictException $e) {
            // A bound credential used with a conflicting selector: the exception handler renders
            // the 403. Never collapse it into a generic 401.
            throw $e;
        } catch (\Exception $e) {
            $this->logError('Unexpected error in auth middleware', $e, $request, $requestId);
            return $this->unauthorized('Authentication error occurred');
        }

        // Call next middleware/controller OUTSIDE the auth try/catch
        // so downstream exceptions propagate correctly instead of being
        // swallowed as "Authentication error occurred"
        return $next($request);
    }

    /**
     * Find the credential on the request: a Bearer token, then an API key, then (outside
     * long-running workers) TokenManager's server-level lookup. Only gates "credentials
     * present" and labels logs; the providers authenticate from the request themselves.
     */
    private function extractAuthenticationCredentials(Request $request): ?string
    {
        // The request being handled comes first. TokenManager reads the container's
        // RequestContext and the process-wide header functions, which can belong to another
        // request in a long-running worker or under a programmatic $app->handle($request).
        $token = $this->extractTokenFromRequest($request);
        if ($token !== null) {
            return $token;
        }

        // An API key sent the way the api_key provider reads it (X-API-Key, `Authorization:
        // ApiKey`, or the opt-in query parameter). Without this, a request carrying only
        // X-API-Key was refused as "Authentication required" before any provider ran.
        if (in_array('api_key', $this->providerNames, true)) {
            $allowQuery = $this->context !== null
                && (bool) config($this->context, 'security.api_keys.allow_query_param', false);

            $apiKey = ApiKeyAuthenticationProvider::apiKeyFromRequest($request, $allowQuery);
            if ($apiKey !== null) {
                return $apiKey;
            }
        }

        // Last resort for SAPIs that strip Authorization from the server bag (e.g. some Apache
        // setups, where only apache_request_headers() still has it). Never in a long-running
        // worker, where those globals may hold a previous request's credentials.
        if (!(bool) env('APP_LONG_RUNNING', false)) {
            try {
                $token = $this->getTokenManager()->extractTokenFromRequest();
            } catch (\RuntimeException) {
                $token = null;
            }
            if ($token !== null) {
                return $token;
            }
        }

        return null;
    }

    /**
     * Authenticate request with configured providers
     *
     * Authentication providers will extract credentials from the request directly.
     * No need to manually set headers since providers know how to extract their tokens.
     *
     * @param Request $request The HTTP request (used for authentication context)
     * @param string $credentials The extracted credentials (for provider info only)
     * @return array<string, mixed>|null
     */
    private function authenticateRequest(Request $request, string $credentials): ?array
    {
        // Authentication providers will extract credentials from the request directly
        // No need to clone or modify the request - providers handle their own extraction

        // Try authentication with configured providers
        if (count($this->providerNames) > 0) {
            $user = $this->authManager->authenticateWithProviders(array_values($this->providerNames), $request);
        } else {
            $user = $this->authManager->authenticate($request);
        }

        // Add provider information if available and not already set
        if ($user !== null && !isset($user['auth_provider'])) {
            if ($this->looksLikeJwt($credentials)) {
                $user['auth_provider'] = 'jwt';
            } else {
                $user['auth_provider'] = 'api_key';
            }
        }

        return $user;
    }

    /**
     * Whether a refused credential is an access token this application signed that has only run
     * out, so the client should refresh rather than sign in again. Reads nothing but the token:
     * whether the session can still be refreshed is for the refresh endpoint to answer.
     */
    private function isExpiredAccessToken(string $token): bool
    {
        if (!in_array('jwt', $this->providerNames, true)) {
            return false;
        }

        try {
            return JWTService::hasOnlyExpired(trim($token));
        } catch (\Throwable) {
            return false; // no usable JWT key: nothing can be vouched for
        }
    }

    /**
     * Refuse a session whose stored expiry has passed.
     *
     * @param array<string, mixed> $user
     */
    private function validateTokenExpiration(array $user): ?JsonResponse
    {
        $now = time();

        // Check access token expiration
        if (isset($user['expires_at'])) {
            $accessExpiresAt = is_string($user['expires_at'])
                ? strtotime($user['expires_at'])
                : $user['expires_at'];

            if ($accessExpiresAt !== false && $accessExpiresAt < $now) {
                return $this->sessionExpired();
            }
        }

        // The JWT itself (signature, exp, nbf, iat) was verified by the provider that
        // authenticated the request; decoding it again here only repeated that work.

        return null;
    }

    /**
     * Fallback token extraction when TokenManager is not available
     */
    private function extractTokenFromRequest(Request $request): ?string
    {
        // Check Authorization header for Bearer token
        $authHeader = $request->headers->get('Authorization');
        if ($authHeader !== null && preg_match('/Bearer\s+(.+)$/i', $authHeader, $matches) === 1) {
            return $matches[1];
        }

        // Query-string bearer tokens leak into logs, history, and Referer; keep
        // this legacy fallback behind the same explicit JWT query-param gate.
        if ($this->context !== null && (bool) config($this->context, 'security.tokens.allow_query_param', false)) {
            $token = $request->query->get('token');
            if ($token !== null && is_string($token)) {
                return $token;
            }
        }

        return null;
    }

    /**
     * Check if user has admin privileges
     *
     * @param array<string, mixed>|object $user User data
     */
    private function isAdmin(array|object $user): bool
    {
        return $this->authManager->isAdmin(is_array($user) ? $user : (array) $user);
    }

    /**
     * Check if string looks like a JWT token
     */
    private function looksLikeJwt(string $token): bool
    {
        // JWT tokens have 3 parts separated by dots
        return substr_count($token, '.') === 2;
    }

    /**
     * Handle authentication exceptions
     */
    private function handleAuthenticationException(
        AuthenticationException $e,
        Request $request,
        string $requestId
    ): JsonResponse {
        $message = $e->getMessage();

        // Check for specific error types
        if (str_contains($message, 'expired')) {
            $this->logAuthFailure('Token expired', $request, $requestId);
            $this->dispatchAuthFailureEvent('token_expired', $request);

            // Check if refresh is available
            $context = $e->getContext();
            $refreshAvailable = (bool)($context['refresh_available'] ?? false);

            return $refreshAvailable === true ? $this->tokenExpired(true) : $this->sessionExpired();
        }

        if (str_contains($message, 'Invalid token format') || str_contains($message, 'malformed')) {
            $this->logAuthFailure('Invalid token format', $request, $requestId);
            $this->dispatchAuthFailureEvent('invalid_token', $request);
            return $this->invalidToken();
        }

        $this->logAuthFailure($message, $request, $requestId);
        $this->dispatchAuthFailureEvent('authentication_error', $request);

        return $this->unauthorized($message);
    }

    /**
     * Log authentication success
     */
    /**
     * @param array<string, mixed> $user
     */
    private function logAuthSuccess(
        array $user,
        Request $request,
        string $requestId,
        ?string $token = null
    ): void {
        if (!$this->enableDetailedLogging || $this->logger === null) {
            return;
        }

        $this->logger->info('Authentication successful', [
            'type' => 'auth_success',
            'user_id' => $user['id'] ?? $user['uuid'] ?? 'unknown',
            'provider' => $user['auth_provider'] ?? 'unknown',
            'path' => SensitiveParamRedactor::sanitizePath($request->getPathInfo()),
            'method' => $request->getMethod(),
            'ip' => $request->getClientIp(),
            'user_agent' => $request->headers->get('User-Agent'),
            'request_id' => $requestId,
            'token_fingerprint' => $token !== null ? self::tokenFingerprint($token) : null
        ]);
    }

    /**
     * Log authentication failure
     */
    private function logAuthFailure(
        string $reason,
        Request $request,
        string $requestId,
        ?string $token = null
    ): void {
        if (!$this->enableDetailedLogging || $this->logger === null) {
            return;
        }

        $this->logger->warning('Authentication failed', [
            'type' => 'auth_failure',
            'reason' => $reason,
            'path' => SensitiveParamRedactor::sanitizePath($request->getPathInfo()),
            'method' => $request->getMethod(),
            'ip' => $request->getClientIp(),
            'user_agent' => $request->headers->get('User-Agent'),
            'request_id' => $requestId,
            'token_fingerprint' => $token !== null ? self::tokenFingerprint($token) : null
        ]);
    }

    /**
     * Log errors
     */
    private function logError(
        string $message,
        \Exception $exception,
        Request $request,
        ?string $requestId = null
    ): void {
        $logger = $this->logger ?? FrameworkLogger::for($this->context);
        $logger->error($message, [
            'type' => 'auth_error',
            'exception' => $exception->getMessage(),
            'trace' => $exception->getTraceAsString(),
            'path' => SensitiveParamRedactor::sanitizePath($request->getPathInfo()),
            'method' => $request->getMethod(),
            'request_id' => $requestId
        ]);
    }

    /**
     * Dispatch authentication success event
     */
    /**
     * @param array<string, mixed> $user
     */
    private function dispatchAuthSuccessEvent(
        Request $request,
        array $user,
        ?string $token = null
    ): void {
        if (!$this->enableEventDispatch) {
            return;
        }

        if (class_exists('\\Glueful\\Events\\Http\\HttpAuthSuccessEvent')) {
            $this->getEventService()?->dispatch(new HttpAuthSuccessEvent(
                $request,
                [
                    'user_id' => $user['id'] ?? $user['uuid'] ?? null,
                    'provider' => $user['auth_provider'] ?? 'unknown',
                    'token_fingerprint' => $token !== null ? self::tokenFingerprint($token) : null
                ]
            ));
        }
    }

    /**
     * Dispatch authentication failure event
     */
    private function dispatchAuthFailureEvent(
        string $reason,
        Request $request,
        ?string $token = null
    ): void {
        if (!$this->enableEventDispatch) {
            return;
        }

        if (class_exists('\\Glueful\\Events\\Http\\HttpAuthFailureEvent')) {
            $this->getEventService()?->dispatch(new HttpAuthFailureEvent(
                $reason,
                $request,
                $token !== null ? substr($token, 0, 10) : null
            ));
        }
    }

    private function getEventService(): ?EventService
    {
        if ($this->container !== null && $this->container->has(EventService::class)) {
            $service = $this->container->get(EventService::class);
            return $service instanceof EventService ? $service : null;
        }

        if ($this->context !== null && $this->context->hasContainer()) {
            $service = $this->context->getContainer()->get(EventService::class);
            return $service instanceof EventService ? $service : null;
        }

        return null;
    }

    private function getTokenManager(): TokenManager
    {
        if ($this->container !== null && $this->container->has(TokenManager::class)) {
            return $this->container->get(TokenManager::class);
        }

        if ($this->context !== null && $this->context->hasContainer()) {
            return $this->context->getContainer()->get(TokenManager::class);
        }

        return new TokenManager($this->context);
    }

    /**
     * A short, non-reversible tag for correlating log lines and events with a credential.
     * Never a slice of the credential itself: for API keys and opaque tokens a prefix is
     * a real share of the secret.
     */
    private static function tokenFingerprint(string $token): string
    {
        return substr(hash('sha256', $token), 0, 12);
    }

    /**
     * Get default container safely
     */
    private function getDefaultContainer(): ?ContainerInterface
    {
        // Check if container() function exists
        if ($this->context !== null && function_exists('container')) {
            try {
                $c = container($this->context);
                return $c;
            } catch (\Exception) {
                return null;
            }
        }

        // Try to get from global app instance
        if ($this->context !== null && function_exists('app')) {
            try {
                $app = app($this->context);
                if ($app instanceof ContainerInterface) {
                    return $app;
                }
                if (is_object($app) && method_exists($app, 'getContainer')) {
                    $container = $app->getContainer();
                    return $container instanceof ContainerInterface ? $container : null;
                }
            } catch (\Exception) {
                return null;
            }
        }

        return null;
    }

    /**
     * Return unauthorized response
     */
    private function unauthorized(string $message = 'Authentication required'): JsonResponse
    {
        return new JsonResponse([
            'success' => false,
            'message' => $message,
            'code' => 401,
            'error_code' => 'UNAUTHORIZED'
        ], 401);
    }

    /**
     * Return forbidden response
     */
    private function forbidden(string $message = 'Access forbidden'): JsonResponse
    {
        return new JsonResponse([
            'success' => false,
            'message' => $message,
            'code' => 403,
            'error_code' => 'FORBIDDEN'
        ], 403);
    }

    /**
     * Return token expired response
     */
    private function tokenExpired(bool $refreshAvailable = false): JsonResponse
    {
        return new JsonResponse([
            'success' => false,
            'message' => 'Access token expired',
            'code' => 401,
            'error_code' => 'TOKEN_EXPIRED',
            'refresh_available' => $refreshAvailable
        ], 401);
    }

    /**
     * Return session expired response
     */
    private function sessionExpired(): JsonResponse
    {
        return new JsonResponse([
            'success' => false,
            'message' => 'Session expired. Please log in again',
            'code' => 401,
            'error_code' => 'SESSION_EXPIRED',
            'refresh_available' => false
        ], 401);
    }

    /**
     * Return invalid token response
     */
    private function invalidToken(): JsonResponse
    {
        return new JsonResponse([
            'success' => false,
            'message' => 'Invalid token format',
            'code' => 401,
            'error_code' => 'INVALID_TOKEN'
        ], 401);
    }

    /**
     * Automatically enrich request with auth attributes
     *
     * This method safely attempts to call AuthToRequestAttributesMiddleware's
     * enrichRequest method to add authentication data as request attributes.
     * Fails gracefully if the service is not available.
     */
    /**
     * @param array<string, mixed> $user The user this request authenticated as
     */
    private function autoEnrichRequest(Request $request, array $user): void
    {
        if ($this->container === null) {
            return;
        }

        // The enricher reads a process-shared user context. In a long-running worker that
        // context can still hold an earlier request's user; keep its attributes only when they
        // describe the user this request authenticated as, otherwise put back what was there.
        $keys = ['auth.user', 'auth.user.uuid', 'auth.roles', 'jwt.claims', 'tenant.id'];
        $before = [];
        foreach ($keys as $key) {
            $before[$key] = $request->attributes->has($key) ? [$request->attributes->get($key)] : null;
        }
        $authenticatedUuid = $user['uuid'] ?? $user['id'] ?? null;

        try {
            // Use the ::class constant (no leading backslash) so the id matches the container's
            // registration key. A leading-backslash string ("\Glueful\...") does NOT match —
            // the container does not normalize it — so has() would return false and the
            // enricher (which sets the `auth.user` UserIdentity the permission gate reads)
            // would never run, silently fail-closing every #[RequiresPermission] route.
            $middlewareClass = \Glueful\Permissions\Middleware\AuthToRequestAttributesMiddleware::class;
            if ($this->container->has($middlewareClass)) {
                $enricher = $this->container->get($middlewareClass);
                if (is_object($enricher) && method_exists($enricher, 'enrichRequest')) {
                    $enricher->enrichRequest($request);
                }
            }
        } catch (\Throwable $e) {
            // Log error but continue - auth attribute enrichment is optional
            if ($this->logger !== null) {
                $this->logger->debug('Failed to auto-enrich request with auth attributes', [
                    'error' => $e->getMessage(),
                    'path' => SensitiveParamRedactor::sanitizePath($request->getPathInfo())
                ]);
            }
        }

        $enriched = $request->attributes->get('auth.user');
        if (
            $enriched instanceof UserIdentity
            && (!is_string($authenticatedUuid) || $enriched->uuid() !== $authenticatedUuid)
        ) {
            FrameworkLogger::for($this->context)->warning(
                'Auth enrichment described a different user than the request authenticated; discarded'
            );
            foreach ($before as $key => $value) {
                if ($value === null) {
                    $request->attributes->remove($key);
                } else {
                    $request->attributes->set($key, $value[0]);
                }
            }
        }
    }

    /**
     * Build a basic {@see UserIdentity} from the authenticated user-data array (the shape
     * {@see UserIdentity::toArray()} produces). Returns null when there is no uuid. Carries the
     * identity essentials (uuid, roles, scopes, email/username/status, claims); the optional
     * enricher adds richer context (permissions, tenant) when applied.
     *
     * @param array<string, mixed> $user
     */
    private function identityFromUserArray(array $user): ?UserIdentity
    {
        $uuid = $user['uuid'] ?? $user['id'] ?? null;
        if (!is_string($uuid) || $uuid === '') {
            return null;
        }

        $roles = (isset($user['roles']) && is_array($user['roles']))
            ? array_values(array_filter($user['roles'], 'is_string'))
            : [];

        $claims = (isset($user['claims']) && is_array($user['claims'])) ? $user['claims'] : [];
        // OAuth tokens carry `scope` as one space-delimited string (RFC 6749 §3.3).
        $scopes = UserIdentity::normalizeScopes($claims['scope'] ?? $claims['scopes'] ?? ($user['scopes'] ?? []));

        $attributes = [];
        if (array_key_exists('permissions', $user)) {
            $attributes['permissions'] = $user['permissions'];
        }

        $identity = new UserIdentity(
            uuid: $uuid,
            roles: $roles,
            scopes: $scopes,
            attributes: $attributes,
            email: is_string($user['email'] ?? null) ? $user['email'] : null,
            username: is_string($user['username'] ?? null) ? $user['username'] : null,
            status: is_string($user['status'] ?? null) ? $user['status'] : null,
            sessionUuid: is_string($user['session_uuid'] ?? null) ? $user['session_uuid'] : null,
            provider: is_string($user['provider'] ?? null) ? $user['provider'] : null,
        );

        return $claims !== [] ? $identity->withClaims($claims) : $identity;
    }
}
