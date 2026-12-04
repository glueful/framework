<?php

namespace Glueful\Console\Commands\Security;

use Glueful\Console\Commands\Security\BaseSecurityCommand;
use Glueful\Cache\CacheStore;
use Glueful\Database\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Glueful\Logging\FrameworkLogger;

/**
 * Security Revoke Tokens Command
 * - Mass authentication token revocation
 * - Selective token revocation by user or criteria
 * - Session invalidation and cleanup
 * - Security event logging and notifications
 * - Emergency access control management
 * @package Glueful\Console\Commands\Security
 */
#[AsCommand(
    name: 'security:revoke-tokens',
    description: 'Revoke authentication tokens'
)]
class RevokeTokensCommand extends BaseSecurityCommand
{
    private Connection $db;

    protected function configure(): void
    {
        $this->setDescription('Revoke authentication tokens')
             ->setHelp('This command revokes authentication tokens to immediately ' .
                      'terminate user sessions and require re-authentication.')
             ->addOption(
                 'user',
                 'u',
                 InputOption::VALUE_REQUIRED,
                 'Revoke tokens for specific user only'
             )
             ->addOption(
                 'all',
                 'a',
                 InputOption::VALUE_NONE,
                 'Revoke all tokens for all users (emergency use)'
             )
             ->addOption(
                 'type',
                 't',
                 InputOption::VALUE_REQUIRED,
                 'Token type to revoke (access, refresh, all)',
                 'all'
             )
             ->addOption(
                 'older-than',
                 null,
                 InputOption::VALUE_REQUIRED,
                 'Revoke tokens older than specified time (e.g., "7 days", "1 hour")'
             )
             ->addOption(
                 'force',
                 'f',
                 InputOption::VALUE_NONE,
                 'Force revocation without confirmation'
             )
             ->addOption(
                 'reason',
                 'r',
                 InputOption::VALUE_REQUIRED,
                 'Reason for token revocation (for audit log)'
             );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Initialize database connection
        $this->db = Connection::fromContext($this->context);
        $userOption = $input->getOption('user');
        $user = $userOption !== null ? (string) $userOption : null;
        $all = (bool) $input->getOption('all');
        $type = (string) $input->getOption('type');
        $olderThanOption = $input->getOption('older-than');
        $olderThan = $olderThanOption !== null ? (string) $olderThanOption : null;
        $force = (bool) $input->getOption('force');
        $reasonOption = $input->getOption('reason');
        $reason = $reasonOption !== null ? (string) $reasonOption : null;

        // Validate options
        if ($user === null && $all !== true && $olderThan === null) {
            $this->error('Please specify --user, --all, or --older-than option');
            return self::FAILURE;
        }

        if ($user !== null && $all === true) {
            $this->error('Cannot specify both --user and --all options');
            return self::FAILURE;
        }

        $validTypes = ['access', 'refresh', 'all'];
        if (!in_array($type, $validTypes, true)) {
            $this->error("Invalid token type: {$type}");
            $this->info('Valid types: ' . implode(', ', $validTypes));
            return self::FAILURE;
        }

        $this->info('🔒 Revoking Authentication Tokens');
        $this->line('');

        try {
            $cacheStore = $this->getService(CacheStore::class);
            $sessionStore = $this->getService(\Glueful\Auth\SessionStore::class);

            // Step 1: Get all active sessions from database. Sessions are keyed by uuid in the
            // refresh-token-store design — auth_sessions has no access_token/refresh_token columns,
            // so select the columns that exist.
            $this->info('📊 Retrieving all active sessions...');
            $sessionsQuery = $this->db->table('auth_sessions')
                ->select(['uuid', 'user_uuid'])
                ->where('status', 'active');

            if ($user !== null) {
                // Resolve the principal uuid via the identity provider (identifier-agnostic).
                $identity = app($this->getContext(), \Glueful\Auth\Contracts\UserProviderInterface::class)
                    ->findByLogin($user);
                if ($identity === null) {
                    $this->error("User not found: {$user}");
                    return self::FAILURE;
                }
                $sessionsQuery->where('user_uuid', '=', $identity->uuid());
            }

            if ($olderThan !== null) {
                $timestamp = strtotime("-{$olderThan}");
                if ($timestamp === false) {
                    $this->error('Invalid time format for --older-than option');
                    return self::FAILURE;
                }
                $sessionsQuery->where('created_at', '<', date('Y-m-d H:i:s', $timestamp));
            }

            $activeSessions = $sessionsQuery->get();
            $totalSessions = count($activeSessions);
            $this->info("Found {$totalSessions} active sessions to revoke");

            if ($totalSessions === 0) {
                $this->warning('No active sessions found to revoke');
                return self::SUCCESS;
            }

            // Confirmation if not forced
            if ($force !== true) {
                $this->line('');
                if ($all === true) {
                    $this->warning('⚠️ This will LOG OUT ALL USERS and require them to re-authenticate!');
                } else {
                    $this->warning('⚠️ This will invalidate active sessions and require re-authentication!');
                }

                if (!$this->confirm('Are you sure you want to proceed with token revocation?', false)) {
                    $this->info('Token revocation cancelled.');
                    return self::SUCCESS;
                }
            }

            // Get reason if not provided
            if ($reason === null && $force !== true) {
                $reason = $this->ask('Please provide a reason for token revocation');
            }

            // Step 2: Revoke each session individually (following original pattern)
            $revokedCount = 0;
            $failedCount = 0;

            $this->info('🔄 Revoking individual sessions...');

            foreach ($activeSessions as $session) {
                try {
                    // Revoke by session UUID — SessionStore marks the row revoked and clears the
                    // session's cached token mappings. Any residual cache is flushed in step 3.
                    if ($sessionStore->revoke($session['uuid'])) {
                        $revokedCount++;
                    } else {
                        $failedCount++;
                        $this->warning("Failed to revoke session: {$session['uuid']}");
                    }
                } catch (\Exception $e) {
                    $failedCount++;
                    $this->warning("Error revoking session {$session['uuid']}: {$e->getMessage()}");
                }
            }

            // Step 3: Clear all token mappings from cache (bulk operation)
            $this->info('🧹 Clearing token cache mappings...');
            try {
                // Clear all token-related cache entries
                $cacheStore->flush();
                $this->info('✅ Token cache cleared successfully');
            } catch (\Exception $e) {
                $this->warning("Cache clearing failed: {$e->getMessage()}");
            }

            // Step 4: Log the bulk revocation event
            FrameworkLogger::for($this->getContext())->notice('Security: Bulk token revocation', [
                'total' => $totalSessions,
                'revoked' => $revokedCount,
                'failed' => $failedCount,
                'reason' => $reason ?? 'emergency_security_procedure',
            ]);

            // Step 5: Display results
            $this->line('');
            $this->info('📊 Token Revocation Summary');
            $this->line('══════════════════════════════');
            $this->info("Total sessions found: {$totalSessions}");
            $this->success("Successfully revoked: {$revokedCount}");

            if ($failedCount > 0) {
                $this->warning("Failed to revoke: {$failedCount}");
            }

            $this->line('');

            if ($revokedCount === $totalSessions) {
                $this->success('🎉 All authentication tokens have been successfully revoked');
                $this->info('All users will need to re-authenticate on their next request');
                return self::SUCCESS;
            } else {
                $this->warning('⚠️ Some token revocations failed - check logs for details');
                return self::FAILURE;
            }
        } catch (\Exception $e) {
            $this->error("Token revocation failed: " . $e->getMessage());
            return self::FAILURE;
        }
    }
}
