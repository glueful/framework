<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Auth;

use Glueful\Auth\Interfaces\SessionStoreInterface;
use Glueful\Auth\JwtAuthenticationProvider;
use Glueful\Auth\JWTService;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Container\Container;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A bearer token's signature and expiry are verified before the session store is asked about
 * it: a forged, malformed or expired token is refused without a cache or database read. The
 * token is read from the request being authenticated before any other source.
 */
final class JwtAuthenticationOrderTest extends TestCase
{
    private ?string $previousKey = null;

    /** @var list<string> */
    private array $lookups = [];

    protected function setUp(): void
    {
        $property = (new \ReflectionClass(JWTService::class))->getProperty('key');
        $this->previousKey = $property->getValue();
        $property->setValue(null, 'jwt-order-test-key');
    }

    protected function tearDown(): void
    {
        (new \ReflectionClass(JWTService::class))->getProperty('key')->setValue(null, $this->previousKey);
    }

    public function testAForgedTokenNeverReachesTheSessionStore(): void
    {
        $valid = JWTService::generate(['sub' => 'user-1', 'sid' => 'session-1'], 900);
        [$header, $payload] = explode('.', $valid);
        $forged = $header . '.' . $payload . '.' . rtrim(strtr(base64_encode('not-the-signature'), '+/', '-_'), '=');

        $provider = $this->provider();
        self::assertNull($provider->authenticate($this->requestWith($forged)));
        self::assertSame('Invalid or expired authentication token', $provider->getError());
        self::assertSame([], $this->lookups);
    }

    public function testAnExpiredOrMalformedTokenNeverReachesTheSessionStore(): void
    {
        $expired = JWTService::generate(['sub' => 'user-1', 'sid' => 'session-1'], -60);

        $provider = $this->provider();
        self::assertNull($provider->authenticate($this->requestWith($expired)));
        self::assertNull($provider->authenticate($this->requestWith('not-a-jwt')));
        self::assertSame([], $this->lookups);
    }

    public function testAValidTokenIsThenCheckedAgainstItsSession(): void
    {
        $token = JWTService::generate(['sub' => 'user-1', 'sid' => 'session-1'], 900);

        $user = $this->provider(['uuid' => 'session-1', 'user_uuid' => 'user-1'])
            ->authenticate($this->requestWith($token));

        self::assertSame([$token], $this->lookups);
        self::assertSame('user-1', $user['uuid'] ?? null);
        self::assertSame('session-1', $user['session_uuid'] ?? null);
    }

    public function testAValidTokenWithoutASessionIsRefused(): void
    {
        $token = JWTService::generate(['sub' => 'user-1', 'sid' => 'revoked'], 900);

        $provider = $this->provider(null);
        self::assertNull($provider->authenticate($this->requestWith($token)));
        self::assertSame([$token], $this->lookups);
    }

    /** @param array<string, mixed>|null $session */
    private function provider(?array $session = null): JwtAuthenticationProvider
    {
        $store = $this->createMock(SessionStoreInterface::class);
        $store->method('getByAccessToken')->willReturnCallback(function (string $token) use ($session): ?array {
            $this->lookups[] = $token;
            return $session;
        });

        $context = ApplicationContext::forTesting(dirname(__DIR__, 3));
        $context->setContainer(new Container([SessionStoreInterface::class => $store]));

        return new JwtAuthenticationProvider($context);
    }

    private function requestWith(string $token): Request
    {
        return Request::create('/', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
    }
}
