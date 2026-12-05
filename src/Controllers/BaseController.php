<?php

declare(strict_types=1);

namespace Glueful\Controllers;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Auth\AuthenticationManager;
use Glueful\Repository\RepositoryFactory;
use Glueful\Helpers\DatabaseConnectionTrait;
use Glueful\Controllers\Traits\CachedUserContextTrait;
use Glueful\Controllers\Traits\AuthorizationTrait;
use Glueful\Controllers\Traits\ResponseCachingTrait;
use Glueful\Auth\UserIdentity;
use Glueful\Http\RequestUserContext;
use Glueful\Http\Response;
use Glueful\Validation\ValidationException;
use Glueful\Serialization\Serializer;
use Glueful\Serialization\Context\SerializationContext;
use Symfony\Component\HttpFoundation\Request;
use Glueful\Logging\FrameworkLogger;

/**
 * Base Controller
 *
 * Provides core functionality for all controllers through focused traits.
 * Each trait handles a specific responsibility for better maintainability.
 *
 * Traits used:
 * - DatabaseConnectionTrait: Database connection management
 * - CachedUserContextTrait: Cached user context and permissions
 * - AuthorizationTrait: Authorization and permission checks
 * - ResponseCachingTrait: Response and query caching
 *
 * Note: For rate limiting, use the enhanced rate limiting middleware via
 * #[RateLimit] attributes or the 'enhanced_rate_limit' middleware.
 *
 * @package Glueful\Controllers
 */
abstract class BaseController implements \Glueful\Contracts\ContextAwareInterface
{
    use DatabaseConnectionTrait;
    use CachedUserContextTrait;
    use AuthorizationTrait;
    use ResponseCachingTrait;

    /**
     * @var AuthenticationManager Authentication manager instance
     */
    protected AuthenticationManager $authManager;

    /**
     * @var RepositoryFactory Repository factory for creating repository instances
     */
    protected RepositoryFactory $repositoryFactory;

    /**
     * @var Serializer Serializer instance for response serialization
     */
    protected Serializer $serializer;

    /**
     * @var UserIdentity|null Current authenticated user
     */
    protected ?UserIdentity $currentUser = null;

    /**
     * @var string|null Current authentication token
     */
    protected ?string $currentToken = null;

    /**
     * @var Request Current HTTP request
     */
    protected Request $request;

    /**
     * @var RequestUserContext User context for caching
     */
    protected RequestUserContext $userContext;

    /**
     * @var ApplicationContext Application context instance
     */
    protected ApplicationContext $context;

    /**
     * BaseController constructor
     *
     * @param ApplicationContext $context Application context
     * @param RepositoryFactory|null $repositoryFactory Repository factory instance
     * @param AuthenticationManager|null $authManager Authentication manager
     * @param Request|null $request HTTP request
     * @param Serializer|null $serializer Serializer instance
     */
    public function __construct(
        ApplicationContext $context,
        ?RepositoryFactory $repositoryFactory = null,
        ?AuthenticationManager $authManager = null,
        ?Request $request = null,
        ?Serializer $serializer = null
    ) {
        $this->context = $context;
        // Initialize authentication system
        $this->authManager = $authManager ?? container($this->context)->get(AuthenticationManager::class);

        // Initialize repository factory
        $this->repositoryFactory = $repositoryFactory ?? new RepositoryFactory(null, $this->context);

        // Initialize serializer
        $this->serializer = $serializer ?? (
            class_exists(Serializer::class)
                ? new Serializer()
                : new \Glueful\Serialization\Serializer()
        );
        \Glueful\Http\Response::setSerializer($this->serializer);

        // Set request - use provided request or get from container
        $this->request = $request ?? container($this->context)->get(Request::class);

        // Initialize request user context for cached authentication
        $this->userContext = RequestUserContext::getInstance()->initialize();

        // Set current user and token from context (cached)
        $this->currentUser = $this->userContext->getUser();
        $this->currentToken = $this->userContext->getToken();
    }

    public function getContext(): ApplicationContext
    {
        return $this->context;
    }

    /**
     * Point the controller at the request being dispatched.
     *
     * Controllers are shared container services, so the request, user and token captured in
     * the constructor belong to the first request the process served. The router calls this
     * before every action so a long-running worker never serves a request with an earlier
     * request's user.
     *
     * @internal Called by the router.
     */
    public function useRequest(Request $request): void
    {
        $this->request = $request;
        $this->userContext = RequestUserContext::getInstance()->initialize();
        $this->currentUser = $this->userContext->getUser();
        $this->currentToken = $this->userContext->getToken();

        // The user context reads the token from process-wide request state, which some worker
        // runtimes don't refresh per request. On an authenticated route the auth middleware has
        // verified the user from this request itself; that identity wins on any disagreement.
        $authUser = $request->attributes->get('auth.user');
        if ($authUser instanceof UserIdentity && $this->currentUser?->uuid() !== $authUser->uuid()) {
            $this->currentUser = $authUser;
            $this->currentToken = null;
        }
    }

    /**
     * Helper methods for common response patterns
     */

    /**
     * Create successful response with data
     */
    protected function success(mixed $data = null, string $message = 'Success'): Response
    {
        return Response::success($data, $message);
    }

    /**
     * Create created response (HTTP 201)
     */
    protected function created(mixed $data = null, string $message = 'Created successfully'): Response
    {
        return Response::created($data, $message);
    }

    /**
     * Create validation error response
     *
     * @param array<string, mixed> $errors Field errors plus optional context values
     */
    protected function validationError(array $errors, string $message = 'Validation failed'): Response
    {
        return Response::validation($errors, $message);
    }

    /**
     * Create not found response
     */
    protected function notFound(string $message = 'Resource not found'): Response
    {
        return Response::notFound($message);
    }

    /**
     * Create unauthorized response
     */
    protected function unauthorized(string $message = 'Unauthorized'): Response
    {
        return Response::unauthorized($message);
    }

    /**
     * Create forbidden response
     */
    protected function forbidden(string $message = 'Forbidden'): Response
    {
        return Response::forbidden($message);
    }

    /**
     * Create server error response
     */
    protected function serverError(string $message = 'Internal server error'): Response
    {
        return Response::serverError($message);
    }

    /**
     * Create paginated response
     *
     * @param array<mixed> $data
     * @param array<string, mixed> $meta
     * @param array<string> $groups
     */
    protected function paginated(
        array $data,
        array $meta,
        array $groups = [],
        string $message = 'Data retrieved successfully'
    ): Response {
        return $this->serializeWithMeta($data, $meta, $groups, $message);
    }

    /**
     * Serialization Helper Methods
     */

    /**
     * Create serialized response with serialization groups
     *
     * Generates a JSON response using the framework's serialization system
     * with optional serialization groups for controlling field visibility.
     *
     * **Serialization Groups:**
     * - Control which fields are included in JSON output
     * - Support nested object serialization
     * - Enable different views for same data (public vs admin)
     *
     * **Usage Examples:**
     * ```php
     * // Basic serialization
     * return $this->serializeResponse($userData);
     *
     * // With groups for public API
     * return $this->serializeResponse($userData, ['public']);
     *
     * // With multiple groups
     * return $this->serializeResponse($userData, ['public', 'profile']);
     * ```
     *
     * @param mixed $data Data to serialize (array, object, or primitive)
     * @param array<string> $groups Serialization groups to control field visibility
     * @param string $message Response message for client
     * @return Response JSON response with serialized data
     */
    protected function serializeResponse(mixed $data, array $groups = [], string $message = 'Success'): Response
    {
        $context = SerializationContext::create();

        if (count($groups) > 0) {
            $context->withGroups($groups);
        }

        return Response::success($data, $message, $context);
    }


    /**
     * Create serialized created response
     *
     * @param array<string> $groups
     */
    protected function serializeCreated(
        mixed $data,
        array $groups = [],
        string $message = 'Created successfully'
    ): Response {
        $context = SerializationContext::create();

        if (count($groups) > 0) {
            $context->withGroups($groups);
        }

        return Response::created($data, $message, $context);
    }

    /**
     * Create response with custom serialization context
     */
    protected function serializeWithContext(
        mixed $data,
        SerializationContext $context,
        string $message = 'Success'
    ): Response {
        return Response::success($data, $message, $context);
    }

    /**
     * Create serialized response with metadata (flattened structure)
     *
     * @param array<mixed> $data
     * @param array<string, mixed> $meta
     * @param array<string> $groups
     */
    protected function serializeWithMeta(
        array $data,
        array $meta,
        array $groups = [],
        string $message = 'Data retrieved successfully'
    ): Response {
        $context = SerializationContext::create();

        if (count($groups) > 0) {
            $context->withGroups($groups);
        }

        return Response::successWithMeta($data, $meta, $message, $context);
    }

    /**
     * HTTP Caching Helper Methods
     */

    /**
     * Create cacheable response with HTTP caching headers
     */
    protected function cached(Response $response, int $maxAge = 300, bool $public = false): Response
    {
        $response->setMaxAge($maxAge);

        if ($public) {
            $response->setPublic();
        } else {
            $response->setPrivate();
        }

        // Add ETag for conditional requests
        $content = $response->getContent();
        $response->setEtag(md5($content !== false ? $content : ''));

        return $response;
    }

    /**
     * Create public cacheable response (CDN-friendly)
     */
    protected function publicCached(Response $response, int $maxAge = 3600): Response
    {
        return $this->cached($response, $maxAge, true);
    }

    /**
     * Create private cacheable response (user-specific)
     */
    protected function privateCached(Response $response, int $maxAge = 300): Response
    {
        return $this->cached($response, $maxAge, false);
    }

    /**
     * Create cacheable success response
     */
    protected function cachedSuccess(
        mixed $data,
        string $message = 'Success',
        int $maxAge = 300,
        bool $public = false
    ): Response {
        $response = Response::success($data, $message);
        return $this->cached($response, $maxAge, $public);
    }

    /**
     * Create public cacheable success response (for static/configuration data)
     */
    protected function publicSuccess(mixed $data, string $message = 'Success', int $maxAge = 3600): Response
    {
        return $this->cachedSuccess($data, $message, $maxAge, true);
    }

    /**
     * Create response with Last-Modified header
     */
    protected function withLastModified(Response $response, \DateTime $lastModified): Response
    {
        $response->setLastModified($lastModified);
        return $response;
    }

    /**
     * Check if request is not modified based on ETag or Last-Modified
     */
    protected function checkNotModified(?\DateTime $lastModified = null, ?string $etag = null): ?Response
    {
        $ifModifiedSince = $this->request->headers->get('If-Modified-Since');
        $ifNoneMatch = $this->request->headers->get('If-None-Match');

        $notModified = false;

        // Check If-Modified-Since
        if ($ifModifiedSince !== null && $lastModified !== null) {
            $ifModifiedSinceDate = \DateTime::createFromFormat('D, d M Y H:i:s T', $ifModifiedSince);
            if ($ifModifiedSinceDate !== false && $lastModified <= $ifModifiedSinceDate) {
                $notModified = true;
            }
        }

        // Check If-None-Match (ETag)
        if ($ifNoneMatch !== null && $etag !== null) {
            if ($ifNoneMatch === $etag || $ifNoneMatch === '"' . $etag . '"') {
                $notModified = true;
            }
        }

        if ($notModified) {
            $response = new Response('', 304);
            if ($etag !== null) {
                $response->setEtag($etag);
            }
            if ($lastModified !== null) {
                $response->setLastModified($lastModified);
            }
            return $response;
        }

        return null;
    }

    /**
     * Validate request data with built-in validation rules
     *
     * Performs basic validation on request data and returns validation error
     * response if any rules fail. Provides common validation patterns for
     * quick field validation without external validator dependencies.
     *
     * **Supported Validation Rules:**
     * - `required`: Field must be present and non-empty
     * - `email`: Field must be valid email format
     * - `max:N`: Field length must not exceed N characters
     *
     * **Usage Examples:**
     * ```php
     * $rules = [
     *     'email' => 'required|email',
     *     'name' => 'required|max:100',
     *     'phone' => 'max:20'
     * ];
     *
     * $validationError = $this->validateRequest($requestData, $rules);
     * if ($validationError) {
     *     return $validationError; // Return 422 validation error response
     * }
     * ```
     *
     * @param array<string, mixed> $data Request data to validate
     * @param array<string, string> $rules Validation rules keyed by field name
     * @return Response|null Validation error response if validation fails, null if valid
     */
    protected function validateRequest(array $data, array $rules): ?Response
    {
        $errors = [];

        foreach ($rules as $field => $rule) {
            $isRequired = str_contains($rule, 'required');
            $value = $data[$field] ?? null;

            if ($isRequired && ($value === null || $value === '')) {
                $errors[$field] = "{$field} is required";
                continue;
            }

            if ($value !== null && str_contains($rule, 'email')) {
                if (filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                    $errors[$field] = "{$field} must be a valid email";
                }
            }

            if ($value !== null && preg_match('/max:(\d+)/', $rule, $matches) === 1) {
                $maxLength = (int) $matches[1];
                if (strlen((string) $value) > $maxLength) {
                    $errors[$field] = "{$field} must not exceed {$maxLength} characters";
                }
            }
        }

        return count($errors) === 0 ? null : $this->validationError($errors);
    }

    /**
     * Handle exceptions and return appropriate HTTP error response
     *
     * Centralizes exception handling across all controllers with proper
     * error logging and user-friendly error responses. Converts framework
     * exceptions to appropriate HTTP status codes.
     *
     * **Exception Handling:**
     * - ValidationException: Returns 422 with field-specific errors
     * - Other exceptions: Returns 500 with generic error message
     * - All exceptions logged for debugging and monitoring
     *
     * **Security Features:**
     * - Prevents sensitive error details from leaking to clients
     * - Comprehensive error logging for troubleshooting
     * - Consistent error response format across application
     *
     * @param \Exception $e Exception to handle and convert to HTTP response
     * @return Response Appropriate HTTP error response based on exception type
     */
    protected function handleException(\Exception $e): Response
    {
        if ($e instanceof ValidationException) {
            return $this->validationError($e->errors(), $e->getMessage());
        }

        // Log the exception for debugging
        FrameworkLogger::for($this->context)->error('Controller exception', [
            'exception' => get_class($e),
            'error' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);

        return $this->serverError('An unexpected error occurred');
    }

    /**
     * Extract request data with automatic content-type detection
     *
     * Intelligently parses request body based on Content-Type header,
     * supporting both JSON and form-encoded data formats. Provides
     * unified access to request data regardless of encoding.
     *
     * **Supported Content Types:**
     * - `application/json`: Parses JSON body to associative array
     * - `application/x-www-form-urlencoded`: Uses standard form data
     * - `multipart/form-data`: Uses standard form data
     *
     * **Usage Examples:**
     * ```php
     * // Works with JSON requests
     * $data = $this->getRequestData();
     * $email = $data['email'] ?? null;
     *
     * // Works with form requests
     * $data = $this->getRequestData();
     * $name = $data['name'] ?? null;
     * ```
     *
     * @return array<string, mixed> Parsed request data as associative array
     */
    protected function getRequestData(): array
    {
        $contentType = $this->request->headers->get('Content-Type', '') ?? '';

        if (str_contains($contentType, 'application/json')) {
            $content = $this->request->getContent();
            return $content !== '' ? json_decode($content, true) ?? [] : [];
        }

        return $this->request->request->all();
    }

    /**
     * Extract PUT/PATCH request data with format detection
     *
     * Handles PUT and PATCH request data parsing for both JSON and
     * form-encoded content. Essential for RESTful API endpoints that
     * update resources using HTTP PUT/PATCH methods.
     *
     * **Content Type Handling:**
     * - JSON: Decodes JSON body to associative array
     * - Form-encoded: Parses URL-encoded body data
     * - Raw data: Handles custom content formats
     *
     * **HTTP Method Support:**
     * - PUT: Complete resource updates
     * - PATCH: Partial resource updates
     * - Works with browsers that don't natively support PUT/PATCH
     *
     * @return array<string, mixed> Parsed request data for PUT/PATCH operations
     */
    protected function getPutData(): array
    {
        $contentType = $this->request->headers->get('Content-Type', '') ?? '';

        if (str_contains($contentType, 'application/json')) {
            $content = $this->request->getContent();
            return $content !== '' ? json_decode($content, true) ?? [] : [];
        }

        // For form-encoded PUT data
        $content = $this->request->getContent();
        parse_str($content, $parsedData);
        // Ensure all keys are strings for return type compliance
        $data = [];
        foreach ($parsedData as $key => $value) {
            $data[(string) $key] = $value;
        }
        return $data;
    }
}
