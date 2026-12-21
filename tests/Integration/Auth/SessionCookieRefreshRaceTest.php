<?php

declare(strict_types=1);

namespace Glueful\Tests\Integration\Auth;

use Glueful\Auth\RefreshTokenStore;
use Glueful\Auth\SessionStateCache;
use Glueful\Tests\Support\Auth\AuthAppTestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Two tabs refreshing at once send the same refresh cookie. One gets new cookies; the other is
 * refused, and its response may reach the browser last, so it must not expire them.
 */
final class SessionCookieRefreshRaceTest extends AuthAppTestCase
{
    protected function beforeBoot(): void
    {
        $this->writeConfig('auth', ['session_cookie' => ['enabled' => true]]);
    }

    public function testTheLoserOfARefreshRaceLeavesTheCookiesAlone(): void
    {
        $token = $this->login();
        $winner = $this->refresh($token);
        self::assertSame(200, $winner->getStatusCode());

        $loser = $this->refresh($token);

        self::assertSame(401, $loser->getStatusCode());
        self::assertSame([], $loser->headers->getCookies());
        self::assertSame(200, $this->refresh($this->refreshCookie($winner))->getStatusCode());
    }

    public function testTheLosersResponseSaysToTryAgain(): void
    {
        $token = $this->login();
        $this->refresh($token);

        $body = $this->body($this->refresh($token));

        self::assertFalse($body['success']);
        self::assertSame('TOKEN_ALREADY_REFRESHED', $body['error_code'] ?? null);
    }

    /** Both requests saw the token active; the second gets the row lock after the first rotated. */
    public function testARaceLostAtTheRotationItselfLeavesTheCookiesAlone(): void
    {
        $token = $this->login();
        $this->users->onNextFind(function () use ($token): void {
            $store = $this->app->getContainer()->get(RefreshTokenStore::class);
            self::assertNotNull($store->rotateActiveToken($token, 'winner', 3600));
        });

        $loser = $this->refresh($token);

        self::assertSame(401, $loser->getStatusCode());
        self::assertSame([], $loser->headers->getCookies());
        self::assertSame('TOKEN_ALREADY_REFRESHED', $this->body($loser)['error_code'] ?? null);
        self::assertSame(200, $this->refresh('winner')->getStatusCode());
    }

    /** As above with two processes: the winner has written its rotation but not committed it yet. */
    public function testTheLoserWaitsForAWinnerThatHasNotCommitted(): void
    {
        $token = $this->login();
        $finish = $this->writeInAnotherProcess("UPDATE auth_refresh_tokens SET status = 'consumed', consumed_at = ?");

        $loser = $this->refresh($token);
        $finish();

        self::assertSame(401, $loser->getStatusCode());
        self::assertSame([], $loser->headers->getCookies());
        self::assertSame('TOKEN_ALREADY_REFRESHED', $this->body($loser)['error_code'] ?? null);
    }

    /** The winner's last step, with another request writing at that moment. */
    public function testTheWinnerWaitsForAnotherWriter(): void
    {
        $this->login();
        $session = $this->db()->table('auth_sessions')->first();
        $finish = $this->writeInAnotherProcess('UPDATE auth_refresh_tokens SET created_at = ?');

        $persisted = $this->app->getContainer()->get(SessionStateCache::class)
            ->persistRotatedSession((string) $session['uuid'], ['access_token' => 'new', 'expires_in' => 900]);
        $finish();

        self::assertTrue($persisted);
    }

    public function testANeverIssuedTokenClearsTheCookies(): void
    {
        $this->login();

        $this->assertSignedOut($this->refresh('never-issued'));
    }

    public function testAnExpiredTokenClearsTheCookies(): void
    {
        $token = $this->login();
        $this->db()->table('auth_refresh_tokens')->where('status', 'active')
            ->update(['expires_at' => date('Y-m-d H:i:s', time() - 60)]);

        $this->assertSignedOut($this->refresh($token));
    }

    public function testAReplayAfterTheGracePeriodClearsTheCookies(): void
    {
        $token = $this->login();
        $this->refresh($token);
        $this->db()->table('auth_refresh_tokens')->where('status', 'consumed')->update([
            'consumed_at' => date('Y-m-d H:i:s', time() - RefreshTokenStore::REPLAY_GRACE_SECONDS - 5),
        ]);

        $this->assertSignedOut($this->refresh($token));
    }

    /** Also when the token was used a moment ago: there are no new cookies to protect. */
    public function testAnEndedSessionClearsTheCookies(): void
    {
        $token = $this->login();
        $winner = $this->refresh($token);
        $this->db()->table('auth_sessions')->where('user_uuid', self::USER)->update(['status' => 'revoked']);

        $this->assertSignedOut($this->refresh($token));
        $this->assertSignedOut($this->refresh($this->refreshCookie($winner)));
    }

    public function testAnAccountThatMayNotSignInClearsTheCookies(): void
    {
        $token = $this->login();
        $this->setUserStatus('suspended');

        $this->assertSignedOut($this->refresh($token));
    }

    /**
     * Run a statement (its parameter is the current time) in a process that commits it 0.3 seconds
     * from now. Returns once it has the write lock.
     *
     * @return \Closure(): void Waits for the process to end
     */
    private function writeInAnotherProcess(string $sql): \Closure
    {
        $process = proc_open([PHP_BINARY, '-r', <<<'PHP'
            $db = new PDO('sqlite:' . $argv[1]);
            $db->exec('BEGIN IMMEDIATE');
            $db->prepare($argv[2])->execute([$argv[3]]);
            echo "locked\n";
            usleep(300000);
            $db->exec('COMMIT');
            PHP, $this->appPath . '/test.sqlite', $sql, date('Y-m-d H:i:s')], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        self::assertSame("locked\n", fgets($pipes[1]));

        return static function () use ($process, $pipes): void {
            fclose($pipes[1]);
            self::assertSame(0, proc_close($process));
        };
    }

    private function login(): string
    {
        $response = $this->post('/api/v1/auth/login', ['username' => 'amy', 'password' => self::PASSWORD]);
        self::assertSame(200, $response['status']);

        return (string) $response['data']['refresh_token'];
    }

    private function refresh(string $token): Response
    {
        return $this->app->handle(Request::create(
            'https://app.example.test/api/v1/auth/session/refresh',
            'POST',
            cookies: ['gf_refresh' => $token],
            server: ['HTTP_SEC_FETCH_SITE' => 'same-origin'],
        ));
    }

    private function refreshCookie(Response $response): string
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === 'gf_refresh') {
                return (string) $cookie->getValue();
            }
        }
        self::fail('The response sets no refresh cookie.');
    }

    private function assertSignedOut(Response $response): void
    {
        self::assertSame(401, $response->getStatusCode());
        self::assertSame(['success' => false, 'message' => 'Session expired.'], $this->body($response));
        $expired = array_filter($response->headers->getCookies(), static fn(Cookie $c): bool => $c->isCleared());
        self::assertEqualsCanonicalizing(
            ['gf_session', 'gf_refresh'],
            array_map(static fn(Cookie $c): string => $c->getName(), $expired)
        );
    }

    /** @return array<string, mixed> */
    private function body(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
