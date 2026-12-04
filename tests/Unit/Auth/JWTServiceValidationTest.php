<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Auth;

use Glueful\Auth\JWTService;
use Glueful\Bootstrap\ApplicationContext;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class JWTServiceValidationTest extends TestCase
{
    private const KEY = 'jwt-validation-test-key';

    protected function setUp(): void
    {
        parent::setUp();

        $ref = new ReflectionClass(JWTService::class);
        $ref->getProperty('key')->setValue(null, self::KEY);
    }

    protected function tearDown(): void
    {
        $ref = new ReflectionClass(JWTService::class);
        $ref->getProperty('key')->setValue(null, null);
        $ref->getProperty('algorithm')->setValue(null, 'HS256');
        $ref->getProperty('context')->setValue(null, null);
        parent::tearDown();
    }

    public function testDecodeRejectsTokenWithoutExpiration(): void
    {
        $token = $this->sign(['sub' => 'user-1', 'iat' => time()]);

        $this->assertNull(JWTService::decode($token));
    }

    public function testDecodeRejectsTokenBeforeNotBefore(): void
    {
        $token = $this->sign([
            'sub' => 'user-1',
            'iat' => time(),
            'nbf' => time() + 120,
            'exp' => time() + 3600,
        ]);

        $this->assertNull(JWTService::decode($token));
    }

    public function testDecodeRejectsTokenIssuedInTheFuture(): void
    {
        $token = $this->sign([
            'sub' => 'user-1',
            'iat' => time() + 120,
            'exp' => time() + 3600,
        ]);

        $this->assertNull(JWTService::decode($token));
    }

    public function testDecodeToleratesSmallClockDriftOnIssuedAt(): void
    {
        $token = $this->sign([
            'sub' => 'user-1',
            'iat' => time() + 30,
            'exp' => time() + 3600,
        ]);

        $this->assertIsArray(JWTService::decode($token));
    }

    public function testSetContextDropsTheCachedKey(): void
    {
        // The key cached in setUp() signs this token; a new context must not keep verifying with it.
        $token = $this->sign(['sub' => 'user-1', 'iat' => time(), 'exp' => time() + 3600]);
        self::assertIsArray(JWTService::decode($token));

        $context = ApplicationContext::forTesting(dirname(__DIR__, 3));
        $context->mergeConfigDefaults('session', ['jwt_key' => 'a-different-key', 'jwt_algorithm' => 'HS256']);
        JWTService::setContext($context);

        self::assertNull(JWTService::decode($token));
        self::assertIsArray(JWTService::decode(JWTService::generate(['sub' => 'user-1'])));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function sign(array $payload): string
    {
        $headerEncoded = $this->base64UrlEncode(json_encode(['typ' => 'JWT', 'alg' => 'HS256']));
        $payloadEncoded = $this->base64UrlEncode(json_encode($payload));
        $data = $headerEncoded . '.' . $payloadEncoded;
        $signature = hash_hmac('sha256', $data, self::KEY, true);

        return $data . '.' . $this->base64UrlEncode($signature);
    }

    private function base64UrlEncode(string|false $data): string
    {
        $data = $data === false ? '' : $data;
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
