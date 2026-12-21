<?php

declare(strict_types=1);

namespace Glueful\Tests\Integration\Auth;

use Glueful\Auth\AuthenticationService;
use Glueful\Tests\Support\Auth\AuthAppTestCase;

/**
 * A password never buys a session on an account with two-factor on, whatever else the login body
 * carries and whichever entry point checks it.
 */
final class PasswordLoginTwoFactorGateTest extends AuthAppTestCase
{
    private const PASSWORD_LOGIN = ['username' => 'amy', 'password' => self::PASSWORD];

    public function testAPasswordLoginGetsAChallenge(): void
    {
        $this->enableTwoFactor();

        $response = $this->post('/api/v1/auth/login', self::PASSWORD_LOGIN);

        self::assertSame(200, $response['status']);
        self::assertTrue($response['data']['two_factor_required'] ?? false);
        self::assertSame(0, $this->sessionCount());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function extraFields(): iterable
    {
        yield 'token, no provider' => [['token' => 'x']];
        yield 'api_key, no provider' => [['api_key' => 'x']];
        yield 'token, null provider' => [['token' => 'x', 'provider' => null]];
        yield 'token, empty provider' => [['token' => 'x', 'provider' => '']];
        yield 'api_key, empty provider' => [['api_key' => 'x', 'provider' => '']];
        yield 'token not a string' => [['token' => ['x']]];
        yield 'token false' => [['token' => false]];
        yield 'api_key not a string' => [['api_key' => 1]];
    }

    /**
     * @dataProvider extraFields
     * @param array<string, mixed> $extra
     */
    public function testExtraFieldsDoNotSkipTheChallenge(array $extra): void
    {
        $this->enableTwoFactor();

        $response = $this->post('/api/v1/auth/login', self::PASSWORD_LOGIN + $extra);

        self::assertSame(0, $this->sessionCount());
        self::assertArrayNotHasKey('access_token', $response['data']);
        self::assertTrue($response['data']['two_factor_required'] ?? false);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unusableProviderExchanges(): iterable
    {
        yield 'token is an array' => [['provider' => 'jwt', 'token' => ['x']]];
        yield 'token is a number' => [['provider' => 'jwt', 'token' => 1]];
        yield 'token is false' => [['provider' => 'jwt', 'token' => false]];
        yield 'api_key is an array' => [['provider' => 'api_key', 'api_key' => ['x']]];
        yield 'api_key is a number' => [['provider' => 'api_key', 'api_key' => 1]];
        yield 'unknown provider' => [['provider' => 'nope', 'token' => 'x']];
        yield 'provider is an array' => [['provider' => ['jwt'], 'token' => 'x']];
        yield 'provider is a number' => [['provider' => 1]];
    }

    /**
     * @dataProvider unusableProviderExchanges
     * @param array<string, mixed> $body
     */
    public function testAnUnusableProviderExchangeIsRefused(array $body): void
    {
        $this->enableTwoFactor();

        $response = $this->post('/api/v1/auth/login', self::PASSWORD_LOGIN + $body);

        self::assertSame(401, $response['status']);
        self::assertSame(0, $this->sessionCount());
    }

    public function testAuthenticateRefusesAPasswordWhenTheAccountHasTwoFactor(): void
    {
        $this->enableTwoFactor();

        $service = $this->app->getContainer()->get(AuthenticationService::class);

        self::assertNull($service->authenticate(self::PASSWORD_LOGIN));
        self::assertNull($service->authenticate(self::PASSWORD_LOGIN + ['token' => 'x']));
        self::assertNull($service->authenticate(self::PASSWORD_LOGIN, 'jwt'));
        self::assertSame(0, $this->sessionCount());
    }

    public function testAPasswordLoginWithoutTwoFactorStillSignsIn(): void
    {
        $response = $this->post('/api/v1/auth/login', self::PASSWORD_LOGIN + ['token' => 'x']);

        self::assertSame(200, $response['status']);
        self::assertNotSame('', $response['data']['access_token'] ?? '');

        $service = $this->app->getContainer()->get(AuthenticationService::class);
        self::assertNotSame('', $service->authenticate(self::PASSWORD_LOGIN)['access_token'] ?? '');
        self::assertSame(2, $this->sessionCount());
    }
}
