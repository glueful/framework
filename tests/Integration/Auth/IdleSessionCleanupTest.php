<?php

declare(strict_types=1);

namespace Glueful\Tests\Integration\Auth;

use Glueful\Application;
use Glueful\Auth\RefreshTokenStore;
use Glueful\Auth\SessionStore;
use Glueful\Database\Connection;
use Glueful\Framework;
use Glueful\Tasks\SessionCleanupTask;
use PHPUnit\Framework\TestCase;

/**
 * auth_sessions.expires_at is the access token's expiry. Cleanup expired every session past it,
 * and a refresh needs an active session, so a user idle for longer than an access token when the
 * nightly job ran had to sign in again with days left on the refresh token. Cleanup must keep a
 * session that a refresh token can still continue.
 */
final class IdleSessionCleanupTest extends TestCase
{
    private const HOUR = 3600;

    private string $appPath;
    private Application $app;

    protected function setUp(): void
    {
        parent::setUp();

        $this->appPath = sys_get_temp_dir() . '/glueful-idle-cleanup-' . uniqid('', true);
        mkdir($this->appPath . '/config', 0755, true);
        mkdir($this->appPath . '/logs', 0755, true);

        $this->writeConfig('app', [
            'name' => 'T',
            'version_full' => '1.0.0',
            'env' => 'testing',
            'debug' => true,
            'paths' => ['logs' => $this->appPath . '/logs/'],
        ]);
        // A file, not :memory:, because the task opens a connection of its own.
        $this->writeConfig('database', [
            'engine' => 'sqlite',
            'sqlite' => ['primary' => $this->appPath . '/test.sqlite'],
            'pooling' => ['enabled' => false],
        ]);
        $this->writeConfig('cache', [
            'enabled' => true,
            'default' => 'array',
            'stores' => ['array' => ['driver' => 'array']],
        ]);
        $this->writeConfig('session', ['jwt_key' => 'test']);

        $this->app = Framework::create($this->appPath)->boot(allowReboot: true);

        $schema = $this->db()->getSchemaBuilder();
        $migrations = dirname(__DIR__, 3) . '/migrations/auth';
        require_once $migrations . '/001_CreateAuthSessionsTable.php';
        require_once $migrations . '/002_CreateAuthRefreshTokensTable.php';
        (new \Glueful\Migrations\CreateAuthSessionsTable())->up($schema);
        (new \Glueful\Migrations\CreateAuthRefreshTokensTable())->up($schema);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->appPath, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->appPath);

        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function cleaners(): iterable
    {
        yield 'the scheduled task' => ['task'];
        yield 'SessionStore::cleanupExpired()' => ['store'];
    }

    /** @dataProvider cleaners */
    public function testAnIdleUserCanStillRefreshAfterCleanup(string $cleaner): void
    {
        $this->session('idle', accessExpiresIn: -self::HOUR);
        $this->refreshToken('idle', 'idle-token', expiresIn: 24 * self::HOUR);

        self::assertSame(0, $this->clean($cleaner));
        self::assertSame('active', $this->statusOf('idle'));

        $rotated = $this->refreshTokens()->rotateActiveToken('idle-token', 'next-token', self::HOUR);
        self::assertSame('idle', $rotated['session_uuid'] ?? null);
        self::assertTrue(
            $this->store()->updateTokens('idle', ['access_token' => 'next-access', 'expires_in' => self::HOUR])
        );
    }

    /** @dataProvider cleaners */
    public function testASessionWhoseRefreshTokenRanOutIsExpired(string $cleaner): void
    {
        $this->session('over', accessExpiresIn: -24 * self::HOUR);
        $this->refreshToken('over', 'over-token', expiresIn: -self::HOUR);

        self::assertSame(1, $this->clean($cleaner));
        self::assertSame('expired', $this->statusOf('over'));
    }

    /** @dataProvider cleaners */
    public function testOnlyAnActiveRefreshTokenKeepsASession(string $cleaner): void
    {
        foreach (['consumed', 'revoked', 'expired'] as $status) {
            $this->session($status, accessExpiresIn: -self::HOUR);
            $this->refreshToken($status, $status . '-token', expiresIn: self::HOUR, status: $status);
        }
        // Another session's live token must not keep these.
        $this->session('other', accessExpiresIn: -self::HOUR);
        $this->refreshToken('other', 'other-token', expiresIn: self::HOUR);

        self::assertSame(3, $this->clean($cleaner));
        self::assertSame('expired', $this->statusOf('consumed'));
        self::assertSame('expired', $this->statusOf('revoked'));
        self::assertSame('expired', $this->statusOf('expired'));
        self::assertSame('active', $this->statusOf('other'));
    }

    /**
     * A provider that never issues a refresh token has only the session's own expiry.
     *
     * @dataProvider cleaners
     */
    public function testASessionWithoutARefreshTokenEndsWithItsOwnExpiry(string $cleaner): void
    {
        $this->session('ended', accessExpiresIn: -self::HOUR, provider: 'saml');
        $this->session('running', accessExpiresIn: self::HOUR, provider: 'saml');

        self::assertSame(1, $this->clean($cleaner));
        self::assertSame('expired', $this->statusOf('ended'));
        self::assertSame('active', $this->statusOf('running'));
    }

    /** @dataProvider cleaners */
    public function testARevokedSessionStaysRevoked(string $cleaner): void
    {
        $this->session('gone', accessExpiresIn: -self::HOUR);
        $this->db()->table('auth_sessions')->where('uuid', 'gone')->update(['status' => 'revoked']);

        self::assertSame(0, $this->clean($cleaner));
        self::assertSame('revoked', $this->statusOf('gone'));
    }

    private function clean(string $cleaner): int
    {
        if ($cleaner === 'store') {
            return $this->store()->cleanupExpired();
        }

        $stats = (new SessionCleanupTask($this->app->getContext()))->handle();
        self::assertSame([], $stats['errors']);

        return $stats['expired_access'];
    }

    private function session(string $uuid, int $accessExpiresIn, string $provider = 'jwt'): void
    {
        self::assertTrue($this->store()->create(
            ['uuid' => 'user-1', 'session_id' => $uuid],
            ['access_token' => 'access-' . $uuid, 'expires_in' => $accessExpiresIn],
            $provider
        ));
    }

    private function refreshToken(string $session, string $token, int $expiresIn, string $status = 'active'): void
    {
        self::assertTrue($this->refreshTokens()->issue($session, 'user-1', $token, self::HOUR));
        $this->db()->table('auth_refresh_tokens')->where('session_uuid', $session)->update([
            'status' => $status,
            'expires_at' => date('Y-m-d H:i:s', time() + $expiresIn),
        ]);
    }

    private function statusOf(string $uuid): string
    {
        $row = $this->db()->table('auth_sessions')->select(['status'])->where('uuid', $uuid)->first();

        return (string) ($row['status'] ?? '');
    }

    private function db(): Connection
    {
        return $this->app->getContainer()->get(Connection::class);
    }

    private function store(): SessionStore
    {
        return $this->app->getContainer()->get(SessionStore::class);
    }

    private function refreshTokens(): RefreshTokenStore
    {
        return $this->app->getContainer()->get(RefreshTokenStore::class);
    }

    /** @param array<string, mixed> $config */
    private function writeConfig(string $name, array $config): void
    {
        file_put_contents(
            $this->appPath . '/config/' . $name . '.php',
            "<?php\nreturn " . var_export($config, true) . ";\n"
        );
    }
}
