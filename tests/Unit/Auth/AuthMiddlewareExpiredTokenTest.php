<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Auth;

use Glueful\Auth\ApiKeyAuthenticationProvider;
use Glueful\Auth\AuthenticationManager;
use Glueful\Auth\Interfaces\SessionStoreInterface;
use Glueful\Auth\JwtAuthenticationProvider;
use Glueful\Auth\JWTService;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Cache\CacheStore;
use Glueful\Container\Container;
use Glueful\Database\Connection;
use Glueful\Events\EventDispatcher;
use Glueful\Events\EventService;
use Glueful\Events\Http\HttpAuthFailureEvent;
use Glueful\Events\ListenerProvider;
use Glueful\Routing\Middleware\AuthMiddleware;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A client refreshes when a 401 says TOKEN_EXPIRED. The JWT provider refuses an expired token
 * like any bad one, so the middleware answered UNAUTHORIZED "Invalid credentials" and no client
 * was ever told to refresh. Only a token this application signed may be called expired.
 */
final class AuthMiddlewareExpiredTokenTest extends TestCase
{
    private const CLAIMS = ['sub' => 'user-1', 'sid' => 'session-1', 'ver' => 1];

    private ?string $previousKey = null;

    /** @var list<string> */
    private array $failures = [];

    protected function setUp(): void
    {
        $property = (new \ReflectionClass(JWTService::class))->getProperty('key');
        $this->previousKey = $property->getValue();
        $property->setValue(null, 'expired-token-test-key');
    }

    protected function tearDown(): void
    {
        (new \ReflectionClass(JWTService::class))->getProperty('key')->setValue(null, $this->previousKey);
    }

    public function testAnExpiredTokenIsAnsweredWithTokenExpired(): void
    {
        $response = $this->send(JWTService::generate(self::CLAIMS, -60));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame([
            'success' => false,
            'message' => 'Access token expired',
            'code' => 401,
            'error_code' => 'TOKEN_EXPIRED',
            'refresh_available' => true,
        ], json_decode((string) $response->getContent(), true));
        self::assertSame(['token_expired'], $this->failures);
    }

    public function testAnExpiredTokenOnAnOptionalRouteIsAnsweredTheSameWay(): void
    {
        $response = $this->send(JWTService::generate(self::CLAIMS, -60), ['jwt', 'api_key'], 'optional');

        self::assertSame('TOKEN_EXPIRED', $this->errorCode($response));
    }

    /** @return iterable<string, array{callable(): string}> */
    public static function unusableTokens(): iterable
    {
        yield 'expired, signature replaced' => [static function (): string {
            [$header, $payload] = explode('.', JWTService::generate(self::CLAIMS, -60));
            return $header . '.' . $payload . '.' . self::encode('not-the-signature');
        }];
        yield 'expired, claims rewritten' => [static function (): string {
            [$header, , $signature] = explode('.', JWTService::generate(self::CLAIMS, -60));
            $claims = ['sub' => 'user-2', 'exp' => time() - 60];
            return $header . '.' . self::encode((string) json_encode($claims)) . '.' . $signature;
        }];
        yield 'expired and not valid yet' => [
            static fn (): string => JWTService::generate(self::CLAIMS + ['nbf' => time() + 3600], -60),
        ];
        yield 'not a JWT' => [static fn (): string => 'not-a-jwt'];
        yield 'three parts of nothing' => [static fn (): string => 'a.b.c'];
    }

    /**
     * @dataProvider unusableTokens
     * @param callable(): string $token
     */
    public function testAForgedOrMalformedTokenStaysUnauthorized(callable $token): void
    {
        $response = $this->send($token());

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('UNAUTHORIZED', $this->errorCode($response));
        self::assertSame(['authentication_failed'], $this->failures);
    }

    public function testARouteThatTakesNoJwtDoesNotCallOneExpired(): void
    {
        $response = $this->send(JWTService::generate(self::CLAIMS, -60), ['api_key']);

        self::assertSame('UNAUTHORIZED', $this->errorCode($response));
    }

    /** @param list<string> $providers */
    private function send(string $token, array $providers = ['jwt', 'api_key'], string ...$params): Response
    {
        $listeners = new ListenerProvider();
        $events = new EventService(new EventDispatcher($listeners), $listeners);
        $events->addListener(HttpAuthFailureEvent::class, function (HttpAuthFailureEvent $event): void {
            $this->failures[] = $event->reason;
        });

        // Neither an expired nor a forged token may cost a session, cache or database lookup.
        $sessions = $this->createMock(SessionStoreInterface::class);
        $sessions->expects(self::never())->method(self::anything());
        $cache = $this->createMock(CacheStore::class);
        $cache->expects(self::never())->method(self::anything());
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method(self::anything());

        $context = ApplicationContext::forTesting(dirname(__DIR__, 3));
        $container = new Container([
            SessionStoreInterface::class => $sessions,
            CacheStore::class => $cache,
            Connection::class => $db,
            EventService::class => $events,
        ]);
        $context->setContainer($container);

        $manager = new AuthenticationManager(new JwtAuthenticationProvider($context));
        $manager->registerProvider('jwt', new JwtAuthenticationProvider($context));
        $manager->registerProvider('api_key', new ApiKeyAuthenticationProvider($context));

        $request = Request::create('/private', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);

        return (new AuthMiddleware($manager, $container, $providers, [], $context))->handle(
            $request,
            static fn (): Response => self::fail('The handler must not run.'),
            ...$params
        );
    }

    private function errorCode(Response $response): mixed
    {
        return json_decode((string) $response->getContent(), true)['error_code'] ?? null;
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
