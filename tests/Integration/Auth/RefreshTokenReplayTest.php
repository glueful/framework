<?php

declare(strict_types=1);

namespace Glueful\Tests\Integration\Auth;

use Glueful\Auth\RefreshTokenStore;
use Glueful\Auth\UserIdentity;
use Glueful\Tests\Support\Auth\AuthAppTestCase;

/**
 * A refresh token works once. A used one coming back later means two parties hold the session's
 * tokens, so the session ends; coming back at once, it is the same client refreshing twice.
 */
final class RefreshTokenReplayTest extends AuthAppTestCase
{
    public function testReplayOfAUsedTokenEndsTheSession(): void
    {
        $first = $this->login();
        $second = $this->refresh($first['refresh_token'])['data'];
        self::assertTrue($this->accepts($second['access_token']), 'the session works before the replay');

        $this->rotationHappened(secondsAgo: RefreshTokenStore::REPLAY_GRACE_SECONDS + 5);

        self::assertSame(401, $this->refresh($first['refresh_token'])['status']);
        self::assertSame('revoked', $this->sessionStatus());
        self::assertSame(401, $this->refresh($second['refresh_token'])['status'], 'nobody can continue it');
        self::assertFalse($this->accepts($second['access_token']), 'nor use its access token');
    }

    public function testReplayIsDetectedHoweverManyRotationsLater(): void
    {
        $first = $this->login();
        $latest = $this->refresh($first['refresh_token'])['data'];
        $latest = $this->refresh($latest['refresh_token'])['data'];
        $this->rotationHappened(secondsAgo: 3600);

        $this->refresh($first['refresh_token']);

        self::assertSame('revoked', $this->sessionStatus());
        self::assertSame(401, $this->refresh($latest['refresh_token'])['status']);
    }

    public function testASecondRefreshAtTheSameMomentLeavesTheSessionAlone(): void
    {
        $first = $this->login();
        $second = $this->refresh($first['refresh_token'])['data'];

        self::assertSame(401, $this->refresh($first['refresh_token'])['status']);

        self::assertSame('active', $this->sessionStatus());
        self::assertSame(200, $this->refresh($second['refresh_token'])['status']);
    }

    /** Both requests saw the token active; the second gets the row lock after the first rotated. */
    public function testTheLoserOfARotationRaceDoesNotRevokeTheSession(): void
    {
        $first = $this->login();
        $tokens = $this->app->getContainer()->get(RefreshTokenStore::class);

        self::assertNotNull($tokens->rotateActiveToken($first['refresh_token'], 'winner', 3600));
        self::assertNull($tokens->rotateActiveToken($first['refresh_token'], 'loser', 3600));

        self::assertSame('active', $this->sessionStatus());
        self::assertNotNull($tokens->getActiveSessionByRefreshToken('winner'));
        self::assertNull($tokens->getActiveSessionByRefreshToken('loser'));
    }

    public function testATokenThatWasNeverIssuedChangesNothing(): void
    {
        $this->login();
        $before = $this->rows();

        self::assertSame(401, $this->refresh('never-issued')['status']);

        self::assertSame($before, $this->rows());
    }

    public function testADisabledAccountCannotRefresh(): void
    {
        $first = $this->login();
        $this->setUserStatus('suspended');

        self::assertSame(401, $this->refresh($first['refresh_token'])['status']);

        // Refused before the rotation, so an account that is allowed back keeps its session.
        $this->setUserStatus('active');
        self::assertSame(200, $this->refresh($first['refresh_token'])['status']);
    }

    /** A user store that reports no status has no opinion, as at login. */
    public function testAnAccountWithoutAStatusCanRefresh(): void
    {
        $first = $this->login();
        $this->users->add(new UserIdentity(self::USER, email: 'amy@x.test', username: 'amy'));

        self::assertSame(200, $this->refresh($first['refresh_token'])['status']);
    }

    /** @return array<string, mixed> */
    private function login(): array
    {
        $response = $this->post('/api/v1/auth/login', ['username' => 'amy', 'password' => self::PASSWORD]);
        self::assertSame(200, $response['status']);

        return $response['data'];
    }

    /** @return array{status: int, data: array<string, mixed>} */
    private function refresh(string $token): array
    {
        return $this->post('/api/v1/auth/refresh-token', ['refresh_token' => $token]);
    }

    private function accepts(string $accessToken): bool
    {
        return $this->post('/api/v1/auth/validate-token', [], $accessToken)['status'] === 200;
    }

    private function rotationHappened(int $secondsAgo): void
    {
        $this->db()->table('auth_refresh_tokens')->where('status', 'consumed')
            ->update(['consumed_at' => date('Y-m-d H:i:s', time() - $secondsAgo)]);
    }

    private function sessionStatus(): string
    {
        $row = $this->db()->table('auth_sessions')->select(['status'])->first();

        return (string) ($row['status'] ?? '');
    }

    /** @return array<string, mixed> */
    private function rows(): array
    {
        return [
            $this->db()->table('auth_sessions')->get(),
            $this->db()->table('auth_refresh_tokens')->get(),
        ];
    }
}
