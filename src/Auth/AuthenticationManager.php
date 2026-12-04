<?php

declare(strict_types=1);

namespace Glueful\Auth;

use Symfony\Component\HttpFoundation\Request;
use Glueful\Auth\Interfaces\AuthenticationProviderInterface;
use Glueful\Support\SensitiveParamRedactor;
use Glueful\Logging\FrameworkLogger;

/**
 * Authentication Manager
 *
 * Central manager for authentication that supports multiple authentication strategies.
 * Provides a clean, unified interface for authentication across the application.
 *
 * Features:
 * - Multiple authentication provider support
 * - Provider fallback/chaining
 * - Separation of routing and authentication logic
 * - Consistent error handling
 */
class AuthenticationManager
{
    /** @var array<string, AuthenticationProviderInterface> */
    private array $providers = [];

    /** @var AuthenticationProviderInterface|null */
    private ?AuthenticationProviderInterface $defaultProvider = null;

    /** @var string|null Last authentication error */
    private ?string $lastError = null;

    /**
     * Create a new authentication manager
     *
     * @param AuthenticationProviderInterface|null $defaultProvider Default authentication provider
     */
    public function __construct(?AuthenticationProviderInterface $defaultProvider = null)
    {
        if ($defaultProvider !== null) {
            $this->setDefaultProvider($defaultProvider);
        } else {
            // Create default JWT provider if none specified
            $this->setDefaultProvider(new JwtAuthenticationProvider());
        }
    }

    /**
     * Set the default authentication provider
     *
     * @param AuthenticationProviderInterface $provider The provider to set as default
     * @return self
     */
    public function setDefaultProvider(AuthenticationProviderInterface $provider): self
    {
        $this->defaultProvider = $provider;
        return $this;
    }

    /**
     * Register an authentication provider with a name
     *
     * @param string $name Provider identifier
     * @param AuthenticationProviderInterface $provider The provider instance
     * @return self
     */
    public function registerProvider(string $name, AuthenticationProviderInterface $provider): self
    {
        $this->providers[$name] = $provider;
        return $this;
    }

    /**
     * Get a registered provider by name
     *
     * @param string $name Provider identifier
     * @return AuthenticationProviderInterface|null The provider or null if not found
     */
    public function getProvider(string $name): ?AuthenticationProviderInterface
    {
        return $this->providers[$name] ?? null;
    }

    /**
     * Get all registered providers
     *
     * @return array<string, AuthenticationProviderInterface> Array of all registered providers
     */
    public function getProviders(): array
    {
        return $this->providers;
    }

    /**
     * Authenticate a request
     *
     * Attempts authentication using the default provider.
     *
     * @param Request $request The HTTP request to authenticate
     * @return array<string, mixed>|null User data if authenticated, null otherwise
     */
    public function authenticate(Request $request): ?array
    {
        $provider = $this->defaultProvider;
        if ($provider === null) {
            return null;
        }

        return $this->authenticateWith($provider, $request);
    }

    /**
     * Authenticate a request using a specific provider
     *
     * @param string $providerName The name of the provider to use
     * @param Request $request The HTTP request to authenticate
     * @return array<string, mixed>|null User data if authenticated, null otherwise
     */
    public function authenticateWithProvider(string $providerName, Request $request): ?array
    {
        $provider = $this->getProvider($providerName);

        if ($provider === null) {
            $this->lastError = "Authentication provider '$providerName' not found";
            return null;
        }

        return $this->authenticateWith($provider, $request);
    }

    /**
     * Authenticate a request with multiple providers in sequence
     *
     * Tries each provider in order until one succeeds or all fail.
     * When multiple providers fail, it will use a more generic error message
     * rather than exposing the specific error from any one provider.
     *
     * @param list<string> $providerNames Names of providers to try
     * @param Request $request The HTTP request to authenticate
     * @return array<string, mixed>|null User data if authenticated by any provider, null otherwise
     */
    public function authenticateWithProviders(array $providerNames, Request $request): ?array
    {
        $errors = [];

        foreach ($providerNames as $name) {
            $result = $this->authenticateWithProvider($name, $request);
            if ($result !== null) {
                return $result;
            }

            // Store each provider's error message
            if ($this->lastError !== null && $this->lastError !== '') {
                $errors[$name] = $this->lastError;
            }
        }

        // Only set a generic error message if all providers failed
        if ($errors !== []) {
            $this->lastError = "Authentication failed. Please provide valid credentials.";
        }

        return null;
    }

    /**
     * Check if a user has admin privileges
     *
     * Uses the permission system to check if the user has system.access permission.
     * This ensures consistent permission checking across the application.
     *
     * @param array<string, mixed> $userData User data from authentication
     * @return bool True if user has admin privileges
     */
    public function isAdmin(array $userData): bool
    {
        // Extract user UUID for permission checking
        $userUuid = $userData['uuid'] ?? null;
        if ($userUuid === null || $userUuid === '') {
            FrameworkLogger::for(null)->warning('AuthenticationManager::isAdmin: No user UUID found in user data');
            return false;
        }

        // Use the permission system to check for system.access permission
        try {
            $permissionManager = \Glueful\Permissions\PermissionManager::getInstance();

            if (!$permissionManager->hasActiveProvider()) {
                // No permission provider available - deny access by default
                return false;
            }

            // Check if user has system.access permission
            $hasPermission = $permissionManager->can(
                $userUuid,
                \Glueful\Interfaces\Permission\PermissionStandards::PERMISSION_SYSTEM_ACCESS,
                'system'
            );
            return $hasPermission;
        } catch (\Exception $e) {
            // Log error and deny access on any permission system failure
            FrameworkLogger::for(null)->warning('AuthenticationManager::isAdmin: Exception occurred', [
                'user_uuid' => $userUuid,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            $logCallable = ['\\Glueful\\Logging\\Logger', 'error'];
            if (is_callable($logCallable)) {
                try {
                    $logCallable(
                        'Permission check failed in AuthenticationManager::isAdmin',
                        [
                            'user_uuid' => $userUuid,
                            'error' => $e->getMessage()
                        ]
                    );
                } catch (\Throwable) {
                    // Silently fail if logging fails
                }
            }

            // Deny access on error
            return false;
        }
    }

    /**
     * Get the current authentication error
     *
     * @return string|null Error message or null if no error
     */
    public function getError(): ?string
    {
        return $this->lastError;
    }

    /**
     * Authenticate with a specific provider instance
     *
     * @param AuthenticationProviderInterface $provider The provider to use
     * @param Request $request The HTTP request to authenticate
     * @return array<string, mixed>|null User data if authenticated, null otherwise
     */
    private function authenticateWith(AuthenticationProviderInterface $provider, Request $request): ?array
    {
        $userData = $provider->authenticate($request);

        if ($userData === null) {
            $this->lastError = $provider->getError();
        }

        return $userData;
    }

    /**
     * Log successful authentication access
     *
     * Records authentication events for audit and monitoring purposes.
     *
     * @param array<string, mixed> $userData User data from authentication
     * @param Request $request The HTTP request
     * @return void
     */
    public function logAccess(array $userData, Request $request): void
    {
        if (!isset($userData['uuid'])) {
            return;
        }

        $logData = [
            'user_uuid' => $userData['uuid'],
            'ip_address' => $request->getClientIp(),
            'user_agent' => $request->headers->get('User-Agent'),
            'timestamp' => date('Y-m-d H:i:s'),
            'request_uri' => $this->sanitizeLogUri($request->getRequestUri(), $request->getBaseUrl()),
            'method' => $request->getMethod()
        ];

        // Use basic logging if available
        $logCallable = ['\\Glueful\\Logging\\Logger', 'info'];
        if (is_callable($logCallable)) {
            try {
                $logCallable(
                    'Authentication success',
                    $logData
                );
            } catch (\Throwable) {
                // Silently fail if logging fails
            }
        }
    }

    private function sanitizeLogUri(string $uri, string $basePath = ''): string
    {
        return SensitiveParamRedactor::sanitizeUrl($uri, $basePath) ?? $uri;
    }
}
