<?php

declare(strict_types=1);

namespace Glueful\Auth;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Helpers\Utils;
use Glueful\Helpers\CacheHelper;
use Glueful\Http\RequestContext;
use Glueful\Auth\Interfaces\AuthenticationProviderInterface;
use Glueful\Auth\Interfaces\SessionStoreInterface;
use Glueful\Logging\FrameworkLogger;

/**
 * Token Management System
 *
 * Handles all aspects of authentication tokens:
 * - Token generation and validation
 * - Token-session mapping
 * - Token refresh operations
 * - Token fingerprinting and security
 * - Token invalidation and cleanup
 *
 * Security Features:
 * - Token pair management (access + refresh)
 * - Token fingerprinting
 * - Expiration control
 * - Revocation tracking
 */
class TokenManager
{
    private const DEFAULT_TTL = 3600; // 1 hour
    private ?int $ttl = null;
    private Connection $db;
    private ?ApplicationContext $context = null;
    private ?AuthenticationManager $authManager = null;

    /**
     * A token pair a session may be built from: both tokens present and non-empty. The JWT
     * provider answers empty strings when generation throws; those are a failed login.
     *
     * @param array<string, mixed> $tokens
     */
    public static function tokensAreUsable(array $tokens): bool
    {
        $access = $tokens['access_token'] ?? null;
        $refresh = $tokens['refresh_token'] ?? null;

        return is_string($access) && $access !== '' && is_string($refresh) && $refresh !== '';
    }

    public function __construct(
        ?ApplicationContext $context = null,
        ?Connection $db = null,
        ?AuthenticationManager $authManager = null
    ) {
        $this->context = $context;
        $this->db = $db ?? Connection::fromContext($context);
        $this->authManager = $authManager;
        $this->ttl = (int) $this->getConfig('session.access_token_lifetime', self::DEFAULT_TTL);
    }


    /**
     * Get database connection instance
     *
     * @return Connection
     */
    private function getDb(): Connection
    {
        return $this->db;
    }

    /**
     * Get SessionCacheManager instance from container
     *
     * @return SessionCacheManager
     */
    private function getSessionCacheManager(): SessionCacheManager
    {
        if ($this->context !== null) {
            return container($this->context)->get(SessionCacheManager::class);
        }

        $cache = CacheHelper::createCacheInstance();
        if ($cache === null) {
            throw new \RuntimeException('CacheStore is required to create SessionCacheManager.');
        }

        return new SessionCacheManager($cache, $this->context);
    }

    /**
     * Resolve the session store via container with a safe fallback
     */
    private function getSessionStore(): SessionStoreInterface
    {
        try {
            if ($this->context !== null) {
                /** @var SessionStoreInterface $store */
                $store = container($this->context)->get(SessionStoreInterface::class);
            } else {
                throw new \RuntimeException('Container unavailable without ApplicationContext.');
            }
            return $store;
        } catch (\Throwable $e) {
            throw new \RuntimeException(
                'SessionStore could not be resolved from container: ' . $e->getMessage(),
                0,
                $e
            );
        }
    }

    /**
     * Clear per-request caches held by dependent services.
     */
    public function resetRequestCache(): void
    {
        $this->getSessionStore()->resetRequestCache();
    }

    /**
     * Generate JWT token pair with custom lifetimes
     *
     * Creates a matched pair of access and refresh tokens for user authentication.
     * Access tokens are short-lived and used for API requests, while refresh tokens
     * are long-lived and used to generate new access tokens.
     *
     * **Token Structure:**
     * - Access Token: Contains user data, expires quickly (default 15 minutes)
     * - Refresh Token: Contains session reference, expires slowly (default 7 days)
     * - Both tokens are JWT format with HS256 signing
     *
     * **Security Features:**
     * - Tokens include issued time (iat) and expiration (exp) claims
     * - Refresh tokens are tied to specific sessions for revocation
     * - Token lifetime defaults from configuration with security best practices
     *
     * **Usage Example:**
     * ```php
     * $tokenManager = app($context, TokenManager::class);
     * $tokens = $tokenManager->generateTokenPair(
     *     ['uuid' => $user['uuid'], 'email' => $user['email']],
     *     900,  // 15 minutes access token
     *     604800 // 7 days refresh token
     * );
     * // Returns: ['access_token' => '...', 'refresh_token' => '...']
     * ```
     *
     * @param array<string, mixed> $userData User data to encode in tokens (must include 'uuid')
     * @param int|null $accessTokenLifetime Access token lifetime in seconds (default from config)
     * @param int|null $refreshTokenLifetime Refresh token lifetime in seconds (default from config)
     * @return array{access_token: string, refresh_token: string, expires_in: int}
     *         Token pair with 'access_token' and 'refresh_token' keys
     * @throws \InvalidArgumentException If userData is empty or missing required fields
     * @throws \RuntimeException If JWT key is not configured or token generation fails
     * @throws \Glueful\Http\Exceptions\Domain\AuthenticationException If token encoding fails
     */
    public function generateTokenPair(
        array $userData,
        ?int $accessTokenLifetime = null,
        ?int $refreshTokenLifetime = null,
        ?string $providedRefreshToken = null
    ): array {
        if ($this->ttl === null) {
            $this->ttl = (int) $this->getConfig('session.access_token_lifetime', self::DEFAULT_TTL);
        }

        // Use provided lifetimes or defaults
        $accessTokenLifetime = $accessTokenLifetime ?? $this->ttl;
        $refreshTokenLifetime = $refreshTokenLifetime ??
        $this->getConfig('session.refresh_token_lifetime', 30 * 24 * 3600); // Default 30 days

        // Minimal JWT by design: keep only stable identity/session claims.
        $tokenPayload = [
            'sub' => (string) ($userData['uuid'] ?? ''),
            'sid' => (string) ($userData['sid'] ?? ''),
            'ver' => (int) ($userData['ver'] ?? 0),
        ];

        $accessToken = JWTService::generate($tokenPayload, $accessTokenLifetime);
        $refreshToken = ($providedRefreshToken !== null && $providedRefreshToken !== '')
            ? $providedRefreshToken
            : bin2hex(random_bytes(32)); // 64 character random string

        // Skip audit logging for token generation - login success is sufficient

        return [
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'expires_in' => $accessTokenLifetime
        ];
    }



    /**
     * Validate access token
     *
     * Checks if token is valid, not expired, and not revoked.
     * Uses the appropriate authentication provider based on token type.
     *
     * @param string $token Access token
     * @param string|null $provider Optional provider name to use for validation
     * @return bool Validity status
     */
    public function validateAccessToken(
        string $token,
        ?string $provider = null,
        ?RequestContext $requestContext = null
    ): bool {
        $requestContext = $requestContext ?? $this->resolveRequestContext();

        // Get the authentication manager instance
        $authManager = $this->getAuthManager();

        $isValid = false;

        // If provider is explicitly specified, use it
        if ($provider !== null && $authManager !== null) {
            $authProvider = $authManager->getProvider($provider);
            if ($authProvider !== null) {
                $isValid = $authProvider->validateToken($token) && !$this->isTokenRevoked($token);
            }
        } elseif ($authManager !== null) {
            // We need to loop through the available providers
            $providers = $this->getAvailableProviders($authManager);
            foreach ($providers as $authProvider) {
                if ($authProvider->canHandleToken($token)) {
                    $isValid = $authProvider->validateToken($token) && !$this->isTokenRevoked($token);
                    break;
                }
            }
        } else {
            $isValid = JWTService::verify($token) && !$this->isTokenRevoked($token);
        }


        if (!$isValid) {
            return false;
        }

        return $this->validateSessionClaims($token);
    }

    /**
     * Refresh authentication tokens with multi-provider support
     *
     * Generates a new access/refresh token pair using an existing refresh token.
     * Supports multiple authentication providers and maintains session continuity
     * across different authentication methods.
     *
     * **Provider Resolution Flow:**
     * 1. If provider specified, use that provider's refresh mechanism
     * 2. If no provider, lookup stored provider from session database
     * 3. Fallback to standard JWT token refresh for backward compatibility
     * 4. Update database session with new tokens atomically
     *
     * **Security Features:**
     * - Validates refresh token before generating new tokens
     * - Maintains session audit trail and analytics
     * - Respects remember-me settings for token lifetimes
     * - Revokes old refresh token to prevent replay attacks
     *
     * **Provider Support:**
     * - JWT: Standard token refresh with signature validation
     * - LDAP: Re-validates against LDAP server if configured
     * - SAML: Uses SAML assertion refresh if available
     * - OAuth2: Uses OAuth2 refresh token flow
     *
     * **Usage Examples:**
     * ```php
     * // Standard JWT token refresh
     * $tokenManager = app($context, TokenManager::class);
     * $newTokens = $tokenManager->refreshTokens($oldRefreshToken);
     *
     * // LDAP provider refresh
     * $newTokens = $tokenManager->refreshTokens($refreshToken, 'ldap');
     *
     * // With request context for analytics
     * $newTokens = $tokenManager->refreshTokens(
     *     $refreshToken,
     *     'saml',
     *     RequestContext::fromGlobals()
     * );
     * ```
     *
     * @param string $refreshToken The current refresh token to exchange
     * @param string|null $provider Authentication provider name to use for refresh
     * @param RequestContext|null $requestContext Request context for session tracking
     * @param array{uuid: string, created_at: string, provider?: string, remember_me?: bool}|null $sessionDataOverride
     *     Optional session payload override for trusted internal refresh flows
     * @return array<string, mixed>|null New token pair with 'access_token' and 'refresh_token', or null if invalid
     * @throws \InvalidArgumentException If refresh token format is invalid
     * @throws \Glueful\Http\Exceptions\Domain\DatabaseException If session lookup or update fails
     * @throws \Glueful\Http\Exceptions\Domain\AuthenticationException If token refresh fails
     * @throws \RuntimeException If specified authentication provider is unavailable
     */
    public function refreshTokens(
        string $refreshToken,
        ?string $provider = null,
        ?RequestContext $requestContext = null,
        ?array $sessionDataOverride = null
    ): ?array {
        $requestContext = $requestContext ?? $this->resolveRequestContext();
        // Get session data from refresh token
        $sessionData = $sessionDataOverride ?? $this->getSessionFromRefreshToken($refreshToken);

        $isValid = $sessionData !== null;

        if (!$isValid) {
            return null;
        }

        // Get the authentication manager instance
        $authManager = $this->getAuthManager();
        $tokens = null;

        // If provider is explicitly specified, use it
        if ($provider !== null && $authManager !== null) {
            $authProvider = $authManager->getProvider($provider);
            if ($authProvider !== null) {
                $tokens = $authProvider->refreshTokens($refreshToken, $sessionData);
            }
        }

        // If no explicit provider but we have a provider stored in session
        if ($tokens === null) {
            $storedProvider = (string) ($sessionData['provider'] ?? 'jwt');
            if ($storedProvider !== 'jwt') {
                if ($authManager !== null) {
                    $authProvider = $authManager->getProvider($storedProvider);
                    if ($authProvider !== null) {
                        $tokens = $authProvider->refreshTokens($refreshToken, $sessionData);
                    }
                }
            }
        }

        // Default to standard JWT token generation for backward compatibility
        if ($tokens === null) {
            $rememberMe = (bool) ($sessionData['remember_me'] ?? false);
            $providerName = (string) ($sessionData['provider'] ?? 'jwt');
            $store = $this->getSessionStore();
            $accessTokenLifetime = $store->getAccessTtl($providerName, $rememberMe);
            $refreshTokenLifetime = $store->getRefreshTtl($providerName, $rememberMe);
            $tokens = $this->generateTokenPair($sessionData, $accessTokenLifetime, $refreshTokenLifetime);
        }


        return $tokens;
    }

    /**
     * Get session from refresh token
     *
     * Retrieves session data using refresh token.
     *
     * @param string $refreshToken Refresh token
     * @return array|null Session data or null if invalid
     */
    /**
     * @return array{uuid: string, created_at: string, remember_me?: bool, provider?: string}|null
     */
    private function getSessionFromRefreshToken(string $refreshToken): ?array
    {
        $session = $this->getRefreshTokenStore()->getActiveSessionByRefreshToken($refreshToken);
        if ($session === null) {
            return null;
        }

        return [
            'uuid' => $session['user_uuid'],
            'created_at' => $session['session_created_at'],
            'provider' => (string) ($session['provider'] ?? 'jwt'),
            'remember_me' => (bool) ($session['remember_me'] ?? false),
        ];
    }

     /**
     * Normalize user data to ensure consistent structure across all providers
     *
     * Ensures all user objects contain required fields with proper defaults.
     * Fetches missing profile data from database if needed.
     *
     * @param array<string, mixed> $user Raw user data from authentication provider
     * @param string|null $provider Provider name (jwt, admin, ldap, saml, etc.)
     * @return array<string, mixed> Normalized user data with consistent structure
     */
    private function normalizeUserData(array $user, ?string $provider = null): array
    {
        // Start with the existing user data
        $normalizedUser = $user;

        // Ensure critical fields exist
        if (!isset($normalizedUser['uuid'])) {
            // Cannot normalize without UUID
            return $user;
        }

        // Set default values for commonly missing fields
        $normalizedUser['remember_me'] = $normalizedUser['remember_me'] ?? false;
        $normalizedUser['provider'] = $provider ?? 'jwt';

        // Profile enrichment removed (clean break): core no longer embeds rich profile in the
        // token/session. Profile is a glueful/users concern, fetched on demand via the account
        // API. Tokens carry identity + claims only.

        // Don't include roles in the login response - fetch via separate endpoint
        // This follows OAuth/OIDC best practices for minimal token responses

        // Ensure consistent timestamp fields
        if (isset($normalizedUser['last_login_at']) && !isset($normalizedUser['last_login'])) {
            $normalizedUser['last_login'] = $normalizedUser['last_login_at'];
        }

        // Ensure last_login_date is set (used in JWT token claims)
        if (!isset($normalizedUser['last_login_date'])) {
            $normalizedUser['last_login_date'] = $normalizedUser['last_login'] ?? date('Y-m-d H:i:s');
        }

        return $normalizedUser;
    }

    /**
     * Create user session with multi-provider authentication support
     *
     * Creates a new user session with JWT tokens and database persistence.
     * Supports multiple authentication providers (LDAP, SAML, OAuth2, JWT)
     * and implements OIDC-compliant session management.
     *
     * **Authentication Provider Flow:**
     * 1. If provider specified, delegate to provider-specific token generation
     * 2. If no provider, use default JWT token generation
     * 3. Store session in database with atomic cache updates
     * 4. Return OIDC-compliant session data
     *
     * **OIDC Compliance Features:**
     * - Standard token response format
     * - Proper token lifetime handling
     * - Session tracking and analytics
     * - Remember-me functionality
     * - Provider-specific claims
     *
     * **Usage Examples:**
     * ```php
     * // Standard JWT authentication
     * $tokenManager = app($context, TokenManager::class);
     * $session = $tokenManager->createUserSession([
     *     'uuid' => $user['uuid'],
     *     'email' => $user['email'],
     *     'remember_me' => true
     * ]);
     *
     * // LDAP authentication
     * $session = $tokenManager->createUserSession($userData, 'ldap');
     *
     * // SAML authentication with custom claims
     * $session = $tokenManager->createUserSession($samlUserData, 'saml');
     * ```
     *
     * @param array $user User data array (must include 'uuid' field)
     * @param string|null $provider Authentication provider name ('ldap', 'saml', 'oauth2', etc.)
     * @return array OIDC-compliant session data with tokens and user info, or empty array on failure
     * @throws \InvalidArgumentException If user data is invalid or missing required fields
     * @throws \Glueful\Http\Exceptions\Domain\DatabaseException If session storage fails
     * @throws \Glueful\Http\Exceptions\Domain\AuthenticationException If token generation fails
     * @throws \RuntimeException If authentication provider is not available
     */
    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public function createUserSession(array $user, ?string $provider = null): array
    {
        // Add validation to ensure we have valid user data
        if ($user === [] || !isset($user['uuid'])) {
            return [];  // Return empty array that will be caught as failure
        }

        // Normalize user data to ensure consistent structure
        $user = $this->normalizeUserData($user, $provider);

        // Generate session ID once and include session claims in JWT payload.
        $sessionId = Utils::generateNanoID();
        $user['session_id'] = $sessionId;
        $user['sid'] = $sessionId;
        $user['ver'] = 1;

        // Adjust token lifetime using canonical policy in SessionStore
        $rememberMe = (bool)($user['remember_me'] ?? false);
        $providerName = $provider ?? 'jwt';
        $store = $this->getSessionStore();
        $accessTokenLifetime = $store->getAccessTtl($providerName, $rememberMe);
        $refreshTokenLifetime = $store->getRefreshTtl($providerName, $rememberMe);

        // Use authentication provider if specified and available
        $authManager = $this->getAuthManager();
        if ($provider !== null && $authManager !== null) {
            $authProvider = $authManager->getProvider($provider);
            if ($authProvider !== null) {
                $tokens = $authProvider->generateTokens($user, $accessTokenLifetime, $refreshTokenLifetime);
            } else {
                // Fall back to default token generation
                $tokens = $this->generateTokenPair($user, $accessTokenLifetime, $refreshTokenLifetime);
            }
        } else {
            // Default to JWT tokens for backward compatibility
            $tokens = $this->generateTokenPair($user, $accessTokenLifetime, $refreshTokenLifetime);
        }

        // Empty tokens are a FAILED login, never a session: the JWT provider answers empty strings
        // when generation throws, and storing them issued a refresh token of "" whose constant hash
        // poisoned auth_refresh_tokens (every later login answered 409).
        if (!self::tokensAreUsable($tokens)) {
            return [];
        }
        /** @var array{access_token: string, refresh_token: string, expires_in?: int} $tokens */
        $user['refresh_token'] = $tokens['refresh_token'];
        $user['provider'] = $provider ?? 'jwt';
        $user['remember_me'] = $user['remember_me'] ?? false;

        $created = $this->getSessionStore()->create(
            $user,
            $tokens,
            $user['provider'],
            (bool)$user['remember_me']
        );
        if ($created === false) {
            return [];
        }

        $issued = $this->getRefreshTokenStore()->issue(
            $user['session_id'],
            (string) $user['uuid'],
            (string) $tokens['refresh_token'],
            $refreshTokenLifetime
        );
        if ($issued === false) {
            $this->getRefreshTokenStore()->revokeSessionScope($user['session_id']);
            return [];
        }

        // Also store in cache for quick lookup
        $sessionCacheManager = $this->getSessionCacheManager();
        $sessionCacheManager->storeSession(
            $user, // userData array
            $tokens['access_token'], // token string
            $provider ?? 'jwt', // provider
            $tokens['expires_in'] ?? null // ttl (null = provider default)
        );

        unset($user['refresh_token']);

        // Build OIDC-compliant user object
        $oidcUser = [
            'id' => $user['uuid'],
            'email' => $user['email'] ?? null,
            'email_verified' => (bool)($user['email_verified_at'] ?? false),
            'username' => $user['username'] ?? null,
            'locale' => $user['locale'] ?? 'en-US',
            'updated_at' => isset($user['updated_at']) ? strtotime($user['updated_at']) : time()
        ];

        // Add name fields if profile exists
        if (isset($user['profile'])) {
            $firstName = $user['profile']['first_name'] ?? '';
            $lastName = $user['profile']['last_name'] ?? '';

            if ($firstName !== '' || $lastName !== '') {
                $oidcUser['name'] = trim($firstName . ' ' . $lastName);
                $oidcUser['given_name'] = ($firstName !== '' ? $firstName : null);
                $oidcUser['family_name'] = ($lastName !== '' ? $lastName : null);
            }

            if (isset($user['profile']['photo_url']) && $user['profile']['photo_url'] !== '') {
                $oidcUser['picture'] = $user['profile']['photo_url'];
            }
        }

        // Return OAuth 2.0 compliant response structure
        return [
            'access_token' => $tokens['access_token'],
            'token_type' => 'Bearer',
            'expires_in' => $accessTokenLifetime,
            'refresh_token' => $tokens['refresh_token'],
            // The auth_sessions row just created (also the JWT `sid` claim). Login shaping binds
            // the CSRF token to it, so that token validates on later session-authenticated writes.
            'session_uuid' => $sessionId,
            'user' => $oidcUser
        ];
    }

    private function validateSessionClaims(string $token): bool
    {
        if (substr_count($token, '.') !== 2) {
            return true;
        }

        $claims = JWTService::getPayloadWithoutValidation($token);
        if (!is_array($claims)) {
            return true;
        }

        $sessionUuid = isset($claims['sid']) ? (string) $claims['sid'] : '';
        $sessionVersion = isset($claims['ver']) ? (int) $claims['ver'] : 0;

        if ($sessionUuid === '' || $sessionVersion <= 0) {
            return false;
        }

        $result = $this->getDb()->table('auth_sessions')
            ->select(['uuid'])
            ->where([
                'uuid' => $sessionUuid,
                'status' => 'active',
                'session_version' => $sessionVersion,
            ])
            ->limit(1)
            ->get();

        return $result !== [];
    }

    private function getRefreshTokenStore(): RefreshTokenStore
    {
        if ($this->context !== null && $this->context->hasContainer()) {
            return container($this->context)->get(RefreshTokenStore::class);
        }

        return new RefreshTokenStore(null, $this->context);
    }



    /**
     * Check if token is revoked
     *
     * Verifies token against revocation list.
     *
     * @param string $token Authentication token
     * @return bool True if revoked
     */
    public function isTokenRevoked(string $token): bool
    {
        $db = $this->getDb();

        $claims = JWTService::getPayloadWithoutValidation($token);
        if (!is_array($claims)) {
            return false;
        }

        $sessionUuid = isset($claims['sid']) ? (string) $claims['sid'] : '';
        if ($sessionUuid === '') {
            return false;
        }

        $result = $db->table('auth_sessions')
            ->select(['status'])
            ->where(['uuid' => $sessionUuid])
            ->limit(1)
            ->get();

        return $result !== [] && (string) ($result[0]['status'] ?? '') === 'revoked';
    }

    /**
     * Generate token fingerprint
     *
     * Creates unique identifier for token security.
     *
     * @param string $token Authentication token
     * @return string Fingerprint hash
     */
    public function generateTokenFingerprint(string $token): string
    {
        return hash('sha256', $token . $this->getConfig('session.token_salt', ''));
    }

    /**
     * Extract authentication token from HTTP request
     *
     * Attempts to locate and extract the bearer token from multiple possible locations
     * in the request headers, following a fallback chain:
     *
     * 1. Standard Authorization header
     * 2. Apache specific REDIRECT_HTTP_AUTHORIZATION header
     * 3. Custom Authorization header from getallheaders()
     * 4. Apache request headers
     * 5. Query parameter 'token' as last resort
     *
     * Supported header formats:
     * - "Authorization: Bearer <token>"
     * - "Authorization: BEARER <token>"
     * - "Authorization: bearer <token>"
     *
     * @return string|null The extracted token or null if not found
     *
     * @example
     * ```php
     * $tokenManager = app($context, TokenManager::class);
     * $token = $tokenManager->extractTokenFromRequest();
     * if ($token) {
     *     $userData = $tokenManager->validateAccessToken($token);
     * }
     * ```
     */
    public function extractTokenFromRequest(?RequestContext $requestContext = null): ?string
    {
        $requestContext = $requestContext ?? $this->resolveRequestContext();
        $authorization_header = $requestContext->getAuthorizationHeader();

        // Fallback to getallheaders() (case-insensitive)
        if (($authorization_header === null || $authorization_header === '') && function_exists('getallheaders')) {
            foreach (getallheaders() as $name => $value) {
                if (strcasecmp($name, 'Authorization') === 0) {
                    $authorization_header = $value;
                    break;
                }
            }
        }

        // Fallback to apache_request_headers() (case-insensitive)
        if (
            ($authorization_header === null || $authorization_header === '')
            && function_exists('apache_request_headers')
        ) {
            foreach (apache_request_headers() as $name => $value) {
                if (strcasecmp($name, 'Authorization') === 0) {
                    $authorization_header = $value;
                    break;
                }
            }
        }

        // Extract Bearer token using preg_match (handles extra spaces)
        if (
            $authorization_header !== null && $authorization_header !== ''
            && preg_match('/Bearer\s+(.+)/i', $authorization_header, $matches) === 1
        ) {
            return trim($matches[1]);
        }

        // Last fallback: Check query parameter `token`
        if ((bool) $this->getConfig('security.tokens.allow_query_param', false) !== true) {
            return null;
        }

        if (env('APP_ENV', 'production') !== 'production') {
            FrameworkLogger::for($this->context)->notice('Deprecated: token passed via query string');
        }

        return $requestContext->getQueryParam('token');
    }

    /**
     * Check if a token is compatible with a specific provider
     *
     * Determines if a token can be handled by a specific authentication provider.
     * Useful for routing authentication requests to the correct provider.
     *
     * @param string $token The token to check
     * @param string $providerName The name of the provider to check against
     * @return bool True if the provider can handle this token
     */
    public function isTokenCompatibleWithProvider(string $token, string $providerName): bool
    {
        $authManager = $this->getAuthManager();
        if ($authManager === null) {
            // If no authentication manager is active, only jwt tokens are supported
            return $providerName === 'jwt';
        }

        $provider = $authManager->getProvider($providerName);
        if ($provider === null) {
            return false;
        }

        return $provider->canHandleToken($token);
    }

    /**
     * Get the AuthenticationManager instance
     *
     * Helper method to safely retrieve the AuthenticationManager instance.
     *
     * @return AuthenticationManager|null
     */
    private function getAuthManager(): ?AuthenticationManager
    {
        if ($this->authManager !== null) {
            return $this->authManager;
        }

        if ($this->context !== null && $this->context->hasContainer()) {
            try {
                $manager = $this->context->getContainer()->get(AuthenticationManager::class);
                if ($manager instanceof AuthenticationManager) {
                    $this->authManager = $manager;
                    return $manager;
                }
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * Get all available authentication providers
     *
     * Helper method to retrieve all registered providers from the AuthenticationManager.
     *
     * @param AuthenticationManager $authManager The authentication manager instance
     * @return array<int, AuthenticationProviderInterface> Array of AuthenticationProviderInterface instances
     */
    private function getAvailableProviders(AuthenticationManager $authManager): array
    {
        $providers = [];

        // Try to call a method to get all providers
        try {
            /** @var array<string, AuthenticationProviderInterface> $all */
            $all = $authManager->getProviders();
            return array_values($all);
        } catch (\Throwable) {
            // Silently fail and continue with fallback
        }

        // Fallback: try to get known providers individually
        foreach (['jwt', 'api_key', 'oauth', 'saml'] as $providerName) {
            try {
                $provider = $authManager->getProvider($providerName);
                if ($provider !== null) {
                    $providers[] = $provider;
                }
            } catch (\Throwable) {
                // Skip this provider
            }
        }

        return $providers;
    }

    /**
     * Resolve RequestContext from the DI container.
     *
     * Replaces the previous fallback to RequestContext::fromGlobals() which
     * rebuilt PSR-7 requests from superglobals on every call.
     */
    private function resolveRequestContext(): RequestContext
    {
        if ($this->context !== null && $this->context->hasContainer()) {
            return $this->context->getContainer()->get(RequestContext::class);
        }

        throw new \RuntimeException(
            'RequestContext cannot be resolved: ApplicationContext or container unavailable. '
            . 'Ensure TokenManager is instantiated with a valid ApplicationContext.'
        );
    }

    private function getConfig(string $key, mixed $default = null): mixed
    {
        if (function_exists('config') && $this->context !== null) {
            return config($this->context, $key, $default);
        }

        return $default;
    }
}
