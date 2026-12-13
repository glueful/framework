<?php

declare(strict_types=1);

namespace Glueful\Tests\Integration\Auth;

use Glueful\Application;
use Glueful\Auth\RefreshTokenStore;
use Glueful\Auth\SessionStore;
use Glueful\Database\Connection;
use Glueful\Framework;
use Glueful\Queue\JobHandlerResolver;
use Glueful\Queue\Jobs\SessionCleanupJob;
use Glueful\Tasks\SessionCleanupTask;
use PHPUnit\Framework\TestCase;

/**
 * auth_sessions.expires_at is the access token's expiry. Cleanup expired every session past it,
 * and a refresh needs an active session, so a user idle for longer than an access token when the
 * nightly job ran had to sign in again with days left on the refresh token. Cleanup must keep a
 * session that a refresh token can still continue, and delete ended ones after their retention.
 */
final class SessionCleanupTest extends TestCase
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
        $this->writeConfig('session', [
            'jwt_key' => 'test',
            'cleanup' => ['revoked_retention_days' => 10, 'refresh_token_retention_days' => 20],
        ]);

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

    /** @return iterable<string, array{string}> */
    public static function endings(): iterable
    {
        yield 'revoked' => ['revoked'];
        yield 'expired' => ['expired'];
    }

    /** @dataProvider endings */
    public function testAnEndedSessionIsDeletedOnceItsRetentionPasses(string $status): void
    {
        $this->endedSession('old', $status, daysAgo: 11);
        $this->endedSession('recent', $status, daysAgo: 9);
        $this->session('running', accessExpiresIn: self::HOUR);

        self::assertSame(1, $this->runTask()['old_revoked']);
        self::assertSame('', $this->statusOf('old'));
        self::assertSame($status, $this->statusOf('recent'));
        self::assertSame('active', $this->statusOf('running'));
    }

    /**
     * Refresh rows are kept longer than sessions and reference them, so one kept row failed the
     * whole delete and no ended session was ever removed.
     */
    public function testASessionOutlivesTheRefreshTokenRowsStillKeptForIt(): void
    {
        foreach (['kept' => 15, 'gone' => 25] as $uuid => $daysAgo) {
            $this->endedSession($uuid, 'revoked', $daysAgo);
            $this->refreshToken($uuid, $uuid . '-token', expiresIn: -self::HOUR, status: 'consumed');
            $this->db()->table('auth_refresh_tokens')->where('session_uuid', $uuid)
                ->update(['created_at' => $this->daysAgo($daysAgo)]);
        }

        $stats = $this->runTask();

        self::assertSame(1, $stats['old_refresh_rows']);
        self::assertSame(1, $stats['old_revoked']);
        self::assertSame('revoked', $this->statusOf('kept'));
        self::assertSame('', $this->statusOf('gone'));
    }

    /** @return iterable<string, array{string}> */
    public static function cleanupTypes(): iterable
    {
        foreach (['expired', 'revoked', 'inactive', 'all'] as $type) {
            yield $type => [$type];
        }
    }

    /**
     * The job ran the expiry steps and then the whole task, whose counts (all zero by then)
     * replaced the first ones, and it built the task without the application context, so the
     * application's database, log path and retention settings were not used.
     *
     * @dataProvider cleanupTypes
     */
    public function testTheScheduledJobCleansTheApplicationOnceAndReportsIt(string $type): void
    {
        $this->session('over', accessExpiresIn: -self::HOUR);
        $this->refreshToken('over', 'over-token', expiresIn: -self::HOUR);
        $this->endedSession('old', 'revoked', daysAgo: 11);

        JobHandlerResolver::resolve(
            SessionCleanupJob::class,
            ['cleanupType' => $type],
            $this->app->getContext()
        )->handle();

        self::assertSame('expired', $this->statusOf('over'));
        self::assertSame('', $this->statusOf('old'));
        $log = (string) @file_get_contents($this->appPath . '/logs/session-cleanup.log');
        self::assertSame(1, substr_count($log, 'Session cleanup completed'));
        self::assertStringContainsString('- Ended sessions expired: 1', $log);
        self::assertStringContainsString('- Expired refresh tokens: 1', $log);
        self::assertStringContainsString('- Old ended sessions removed: 1', $log);
    }

    public function testTheJobRefusesAnUnknownType(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new SessionCleanupJob(['cleanupType' => 'everything'], $this->app->getContext()))->handle();
    }

    private function clean(string $cleaner): int
    {
        if ($cleaner === 'store') {
            return $this->store()->cleanupExpired();
        }

        return $this->runTask()['expired_access'];
    }

    /**
     * @return array{expired_access: int, expired_refresh: int, old_revoked: int, old_refresh_rows: int,
     *     errors: string[]}
     */
    private function runTask(): array
    {
        $stats = (new SessionCleanupTask($this->app->getContext()))->handle();
        self::assertSame([], $stats['errors']);

        return $stats;
    }

    private function endedSession(string $uuid, string $status, int $daysAgo): void
    {
        $this->session($uuid, accessExpiresIn: -self::HOUR);
        $this->db()->table('auth_sessions')->where('uuid', $uuid)
            ->update(['status' => $status, 'updated_at' => $this->daysAgo($daysAgo)]);
    }

    private function daysAgo(int $days): string
    {
        return date('Y-m-d H:i:s', time() - $days * 24 * self::HOUR);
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
