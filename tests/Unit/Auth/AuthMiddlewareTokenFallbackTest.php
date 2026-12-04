<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Auth;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Routing\Middleware\AuthMiddleware;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Request;

final class AuthMiddlewareTokenFallbackTest extends TestCase
{
    public function testQueryTokenFallbackIsDisabledByDefault(): void
    {
        $middleware = new AuthMiddleware(context: $this->context(false));

        $this->assertNull($this->extractFallback($middleware, Request::create('/private?token=secret-token')));
    }

    public function testQueryTokenFallbackCanBeExplicitlyEnabled(): void
    {
        $middleware = new AuthMiddleware(context: $this->context(true));

        $this->assertSame('secret-token', $this->extractFallback(
            $middleware,
            Request::create('/private?token=secret-token')
        ));
    }

    public function testABearerTokenOnTheRequestIsReadWithoutTouchingTheContainer(): void
    {
        // No container: TokenManager cannot resolve a RequestContext and throws. The request's
        // own header must win before that lookup is ever reached.
        $middleware = new AuthMiddleware(context: $this->context(false));
        $request = Request::create('/private');
        $request->headers->set('Authorization', 'Bearer request-token');

        $this->assertSame('request-token', $this->extractCredentials($middleware, $request));
    }

    public function testAnApiKeyOnTheRequestIsReadBeforeTheServerLevelLookup(): void
    {
        $middleware = new AuthMiddleware(null, null, ['api_key'], [], $this->context(false));
        $request = Request::create('/private');
        $request->headers->set('X-API-Key', 'request-key');

        $this->assertSame('request-key', $this->extractCredentials($middleware, $request));
    }

    public function testARequestWithoutCredentialsIsNotAnErrorWhenNoContainerIsBound(): void
    {
        $middleware = new AuthMiddleware(context: $this->context(false));

        $this->assertNull($this->extractCredentials($middleware, Request::create('/private')));
    }

    public function testLogsCarryAFingerprintNotASliceOfTheCredential(): void
    {
        $method = new ReflectionMethod(AuthMiddleware::class, 'tokenFingerprint');
        $fingerprint = $method->invoke(null, 'gk_live_secretmaterial');

        $this->assertIsString($fingerprint);
        $this->assertSame(12, strlen($fingerprint));
        $this->assertStringNotContainsString('gk_live', $fingerprint);
        $this->assertSame($fingerprint, $method->invoke(null, 'gk_live_secretmaterial'));
    }

    private function extractCredentials(AuthMiddleware $middleware, Request $request): ?string
    {
        $token = (new ReflectionMethod($middleware, 'extractAuthenticationCredentials'))->invoke($middleware, $request);

        return is_string($token) ? $token : null;
    }

    private function context(bool $allowQueryParam): ApplicationContext
    {
        $context = ApplicationContext::forTesting(dirname(__DIR__, 3));
        $context->mergeConfigDefaults('security', [
            'tokens' => [
                'allow_query_param' => $allowQueryParam,
            ],
        ]);
        return $context;
    }

    private function extractFallback(AuthMiddleware $middleware, Request $request): ?string
    {
        $method = new ReflectionMethod($middleware, 'extractTokenFromRequest');
        $method->setAccessible(true);
        $token = $method->invoke($middleware, $request);

        return is_string($token) ? $token : null;
    }
}
