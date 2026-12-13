<?php

namespace Glueful\Tasks;

use Glueful\Auth\RefreshTokenStore;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;

// @schedule:  0 0 * * *
// This job runs Daily at midnight

class SessionCleanupTask
{
    /** @var array{expired_access: int, expired_refresh: int, old_revoked: int, old_refresh_rows: int, errors: string[]} */
    private array $stats = [
        'expired_access' => 0,
        'expired_refresh' => 0,
        'old_revoked' => 0,
        'old_refresh_rows' => 0,
        'errors' => []
    ];

    private static Connection $connection;
    private ?ApplicationContext $context;

    public function __construct(?ApplicationContext $context = null)
    {
        $this->context = $context;
        self::$connection = Connection::fromContext($this->context);
    }

    /**
     * Expire the sessions that have ended. An access token that has run out is not enough: an
     * idle user refreshes it, and a refresh needs an active session.
     */
    public function cleanExpiredAccessTokens(): void
    {
        try {
            $now = date('Y-m-d H:i:s');
            // Raw because the query builder's UPDATE takes no subquery.
            $statement = self::$connection->getPDO()->prepare(
                "UPDATE auth_sessions SET status = 'expired', updated_at = ?"
                . " WHERE status = 'active' AND expires_at < ? AND " . RefreshTokenStore::SESSION_HAS_NO_LIVE_TOKEN
            );
            $statement->execute([$now, $now, $now]);

            $this->stats['expired_access'] = $statement->rowCount();
        } catch (\Exception $e) {
            $this->stats['errors'][] = "Failed to clean expired access tokens: " . $e->getMessage();
        }
    }

    public function cleanExpiredRefreshTokens(): void
    {
        try {
            $affected = self::$connection->table('auth_refresh_tokens')
                ->where('status', 'active')
                ->where('expires_at', '<', date('Y-m-d H:i:s'))
                ->update(['status' => 'expired']);

            $this->stats['expired_refresh'] = $affected;
        } catch (\Exception $e) {
            $this->stats['errors'][] = "Failed to clean expired refresh tokens: " . $e->getMessage();
        }
    }

    public function cleanOldRefreshTokenRows(): void
    {
        try {
            $retentionDays = (int) $this->getConfig('session.cleanup.refresh_token_retention_days', 30);
            $cutoffTimestamp = strtotime("-{$retentionDays} days");
            if ($cutoffTimestamp === false) {
                throw new \RuntimeException("Invalid retention window: {$retentionDays} days");
            }
            $cutoffDate = date('Y-m-d H:i:s', $cutoffTimestamp);

            $affected = self::$connection->table('auth_refresh_tokens')
                ->whereIn('status', ['consumed', 'revoked', 'expired'])
                ->where('created_at', '<', $cutoffDate)
                ->delete();

            $this->stats['old_refresh_rows'] = $affected;
        } catch (\Exception $e) {
            $this->stats['errors'][] = "Failed to clean old refresh token rows: " . $e->getMessage();
        }
    }

    /**
     * Delete revoked and expired sessions past their retention. A session stays until the last
     * refresh-token row kept for it is gone: those rows have a retention of their own and
     * reference the session, so one of them would fail the delete for every session.
     */
    public function cleanOldRevokedSessions(): void
    {
        try {
            // Get configurable retention period, default to 30 days
            $retentionDays = (int) $this->getConfig('session.cleanup.revoked_retention_days', 30);
            $cutoffTimestamp = strtotime("-{$retentionDays} days");
            if ($cutoffTimestamp === false) {
                throw new \RuntimeException("Invalid retention window: {$retentionDays} days");
            }
            $cutoffDate = date('Y-m-d H:i:s', $cutoffTimestamp);
            $statement = self::$connection->getPDO()->prepare(
                "DELETE FROM auth_sessions WHERE status IN ('revoked', 'expired') AND updated_at < ?"
                . ' AND NOT EXISTS (SELECT 1 FROM auth_refresh_tokens'
                . ' WHERE auth_refresh_tokens.session_uuid = auth_sessions.uuid)'
            );
            $statement->execute([$cutoffDate]);

            $this->stats['old_revoked'] = $statement->rowCount();
        } catch (\Exception $e) {
            $this->stats['errors'][] = "Failed to clean old ended sessions: " . $e->getMessage();
        }
    }

    public function logResults(): void
    {
        $timestamp = date('Y-m-d H:i:s');
        $message = sprintf(
            "[%s] Session cleanup completed:\n" .
            "- Ended sessions expired: %d\n" .
            "- Expired refresh tokens: %d\n" .
            "- Old ended sessions removed: %d\n" .
            "- Old refresh token rows removed: %d\n",
            $timestamp,
            $this->stats['expired_access'],
            $this->stats['expired_refresh'],
            $this->stats['old_revoked'],
            $this->stats['old_refresh_rows']
        );

        if (count($this->stats['errors']) > 0) {
            $message .= "Errors:\n- " . implode("\n- ", $this->stats['errors']) . "\n";
        }

        $logFile = rtrim((string) $this->getConfig('app.paths.logs', './storage/logs/'), '/') . '/session-cleanup.log';
        $logDir = dirname($logFile);

        if (!is_dir($logDir)) {
            mkdir($logDir, 0755, true);
        }

        file_put_contents($logFile, $message . "\n", FILE_APPEND);
    }

    public function run(): void
    {
        $this->cleanExpiredAccessTokens();
        $this->cleanExpiredRefreshTokens();
        $this->cleanOldRefreshTokenRows(); // first: sessions wait for their refresh-token rows
        $this->cleanOldRevokedSessions();
        $this->logResults();
    }

    private function getConfig(string $key, mixed $default = null): mixed
    {
        if ($this->context === null) {
            return $default;
        }

        return config($this->context, $key, $default);
    }

    /**
     * @param array<string, mixed> $parameters
     * @return array{expired_access: int, expired_refresh: int,
     *     old_revoked: int, old_refresh_rows: int, errors: string[]}
     */
    public function handle(array $parameters = []): array
    {
        $this->run();
        return $this->stats;
    }
}

// chmod +x /Users/michaeltawiahsowah/Sites/localhost/glueful/cron/clean-sessions.php

# Run every hour
// 0 * * * * /usr/bin/php /Users/michaeltawiahsowah/Sites/localhost/glueful/cron/clean-sessions.php

# OR run every 6 hours
// 0 */6 * * * /usr/bin/php /Users/michaeltawiahsowah/Sites/localhost/glueful/cron/clean-sessions.php

# OR run once daily at midnight
// 0 0 * * * /usr/bin/php /Users/michaeltawiahsowah/Sites/localhost/glueful/cron/clean-sessions.php
