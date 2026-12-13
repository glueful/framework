<?php

declare(strict_types=1);

namespace Glueful\Auth;

use Glueful\Auth\Contracts\UserProviderInterface;
use Glueful\Auth\Interfaces\SessionStoreInterface;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Helpers\CacheHelper;
use Glueful\Logging\FrameworkLogger;

class RefreshService
{
    private readonly IdentityResolver $identityResolver;

    /**
     * @param SessionRepository $sessionRepository Deprecated and unused; kept for constructor
     *        backward compatibility. Will be removed in the next major version.
     */
    public function __construct( // @phpstan-ignore constructor.unusedParameter ($sessionRepository: BC only)
        private readonly RefreshTokenRepository $refreshTokenRepository,
        SessionRepository $sessionRepository,
        private readonly AccessTokenIssuer $accessTokenIssuer,
        private readonly ProviderTokenIssuer $providerTokenIssuer,
        private readonly SessionStateCache $sessionStateCache,
        private readonly SessionStoreInterface $sessionStore,
        private readonly UserProviderInterface $userProvider,
        private readonly ?ApplicationContext $context = null,
        ?IdentityResolver $identityResolver = null
    ) {
        $this->identityResolver = $identityResolver ?? new IdentityResolver([]);
    }

    /** @return array<string, mixed>|null */
    public function refresh(string $refreshToken): ?array
    {
        $startedAt = microtime(true);
        $this->incrementMetric('auth_refresh_requests_total');

        $session = $this->refreshTokenRepository->findActiveSessionByToken($refreshToken);
        if ($session === null) {
            $replayed = $this->refreshTokenRepository->findReplayedSession($refreshToken);
            if ($replayed === null) {
                return $this->fail('invalid_refresh_token', $startedAt);
            }
            // Two parties hold this session's tokens and there is no telling which is the user.
            $this->endSession($replayed['session_uuid']);
            return $this->fail('replayed', $startedAt, $replayed['session_uuid'], $replayed['user_uuid']);
        }

        $provider = (string) ($session['provider'] ?? 'jwt');
        $rememberMe = (bool) ($session['remember_me'] ?? false);
        $refreshTtl = $this->sessionStore->getRefreshTtl($provider, $rememberMe);
        $accessTtl = $this->sessionStore->getAccessTtl($provider, $rememberMe);

        $sessionUuid = (string) ($session['session_uuid'] ?? '');
        $userUuid = (string) ($session['user_uuid'] ?? '');
        if ($sessionUuid === '' || $userUuid === '') {
            return $this->fail('invalid_session_context', $startedAt, $sessionUuid, $userUuid);
        }

        // Before the rotation, so a refusal costs the token nothing: an account that is allowed
        // back keeps its session.
        $identity = $this->userProvider->findByUuid($userUuid);
        if ($identity === null) {
            return $this->fail('user_not_found', $startedAt, $sessionUuid, $userUuid);
        }
        if (!$this->identityResolver->allowsLogin($identity)) {
            return $this->fail('user_disabled', $startedAt, $sessionUuid, $userUuid);
        }

        $rotated = null;
        if ($provider === 'jwt') {
            $nextRefreshToken = bin2hex(random_bytes(32));
            $rotated = $this->refreshTokenRepository->rotateOneTimeToken($refreshToken, $nextRefreshToken, $refreshTtl);
            if ($rotated === null) {
                return $this->fail('rotate_failed', $startedAt, $sessionUuid, $userUuid);
            }

            $sessionData = [
                'uuid' => $userUuid,
                'created_at' => (string) ($rotated['session_created_at'] ?? date('Y-m-d H:i:s')),
                'provider' => $provider,
                'remember_me' => $rememberMe,
                'refresh_token' => $refreshToken,
                'sid' => $sessionUuid,
                'ver' => (int) ($rotated['session_version'] ?? 1),
            ];
            $tokens = $this->accessTokenIssuer->issuePair($sessionData, $accessTtl, $refreshTtl, $nextRefreshToken);
        } else {
            $sessionData = [
                'uuid' => $userUuid,
                'created_at' => (string) ($session['session_created_at'] ?? date('Y-m-d H:i:s')),
                'provider' => $provider,
                'remember_me' => $rememberMe,
                'refresh_token' => $refreshToken,
                'sid' => $sessionUuid,
                'ver' => (int) ($session['session_version'] ?? 1),
            ];
            $tokens = $this->providerTokenIssuer->refresh($refreshToken, $provider, $sessionData);
            if ($tokens === null || $tokens === []) {
                $this->endSession($sessionUuid);
                return $this->fail('provider_refresh_failed', $startedAt, $sessionUuid, $userUuid);
            }

            $newRefresh = (string) ($tokens['refresh_token'] ?? '');
            $rotated = $this->refreshTokenRepository->rotateOneTimeToken(
                $refreshToken,
                $newRefresh,
                $refreshTtl
            );
            if ($rotated === null) {
                return $this->fail('rotate_failed', $startedAt, $sessionUuid, $userUuid);
            }
        }

        $lockWaitMs = (int) ($rotated['lock_wait_ms'] ?? 0);
        if ($lockWaitMs > 0) {
            $this->incrementMetric('auth_refresh_lock_wait_ms_total', $lockWaitMs);
            $this->incrementMetric('auth_refresh_lock_wait_samples_total');
        }

        if (!is_string($tokens['access_token'] ?? null) || !is_string($tokens['refresh_token'] ?? null)) {
            $this->endSession($sessionUuid);
            return $this->fail('session_persist_failed', $startedAt, $sessionUuid, $userUuid);
        }
        /** @var array{access_token: string, refresh_token: string, expires_in?: int} $tokens */
        $persisted = $this->sessionStateCache->persistRotatedSession($sessionUuid, $tokens);
        if ($persisted === false) {
            $this->endSession($sessionUuid);
            return $this->fail('session_persist_failed', $startedAt, $sessionUuid, $userUuid);
        }

        $this->incrementMetric('auth_refresh_success_total');
        $this->recordLatency($startedAt);
        $this->logEvent('refresh_success', [
            'session_uuid' => $sessionUuid,
            'user_uuid' => $userUuid,
            'provider' => $provider,
            'lock_wait_ms' => $lockWaitMs,
            'reason_code' => 'success',
        ]);

        return [
            'access_token' => (string) $tokens['access_token'],
            'refresh_token' => (string) $tokens['refresh_token'],
            'expires_in' => (int) ($tokens['expires_in'] ?? $accessTtl),
            'token_type' => 'Bearer',
            'user' => $this->userPayload($identity),
        ];
    }

    /** After refresh() refused the token: whether another refresh of it won a moment ago. */
    public function lostRace(string $refreshToken): bool
    {
        return $this->refreshTokenRepository->wasJustRotated($refreshToken);
    }

    private function fail(string $reason, float $startedAt, string $sessionUuid = '', string $userUuid = ''): null
    {
        $this->incrementMetric('auth_refresh_fail_total');
        $this->incrementMetric('auth_refresh_fail_reason_' . $reason . '_total');
        $this->recordLatency($startedAt);
        $this->logEvent('refresh_failed', [
            'session_uuid' => $sessionUuid,
            'user_uuid' => $userUuid,
            'reason_code' => $reason,
        ]);

        return null;
    }

    /** Revoke the session (and its cached copy, which needs it still active) and its tokens. */
    private function endSession(string $sessionUuid): void
    {
        $this->sessionStateCache->invalidateSession($sessionUuid);
        $this->refreshTokenRepository->revokeSessionFamily($sessionUuid);
    }

    /** @return array<string, mixed> */
    private function userPayload(UserIdentity $identity): array
    {
        // Identity-only (clean break): the refreshed payload carries uuid/email/username, not
        // rich profile (name/given_name/family_name/picture/locale). Profile is a glueful/users
        // concern now; TokenManager::getProfile() and the profile-in-token shape were removed.
        return [
            'id' => $identity->uuid(),
            'email' => $identity->email(),
            'username' => $identity->username(),
            'updated_at' => time(),
        ];
    }

    private function incrementMetric(string $name, int $value = 1): void
    {
        $cache = CacheHelper::createCacheInstance($this->context);
        if ($cache === null) {
            return;
        }

        try {
            $cache->increment('metrics:auth:' . $name, $value);
        } catch (\Throwable) {
            // best effort
        }
    }

    private function recordLatency(float $startedAt): void
    {
        $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);
        $this->incrementMetric('auth_refresh_latency_ms_total', $latencyMs);
        $this->incrementMetric('auth_refresh_latency_samples_total');
    }

    /** @param array<string, mixed> $context */
    private function logEvent(string $event, array $context): void
    {
        $context['event'] = $event;
        $context['component'] = 'auth.refresh';
        $logger = FrameworkLogger::for($this->context);
        if ($event === 'refresh_failed') {
            $logger->warning('[AuthRefresh] Token refresh failed', $context);
        } else {
            $logger->info('[AuthRefresh] Token refresh event', $context);
        }
    }
}
