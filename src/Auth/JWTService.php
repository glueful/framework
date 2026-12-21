<?php

declare(strict_types=1);

namespace Glueful\Auth;

use Glueful\Bootstrap\ApplicationContext;

/**
 * JWT (JSON Web Token) Service
 *
 * Handles JWT token generation, validation, and management.
 * Provides secure token-based authentication for the API.
 */
class JWTService
{
    /** Allowance for clock drift between nodes when checking `nbf` and `iat`. */
    private const CLOCK_SKEW_SECONDS = 60;

    /** @var string|null JWT secret key, read from the context on first use */
    private static ?string $key = null;

    /** @var string Default hashing algorithm */
    private static string $algorithm = 'HS256';
    private static ?ApplicationContext $context = null;

    /**
     * Initialize JWT service
     *
     * Sets up JWT secret key from configuration.
     *
     * @throws \RuntimeException If JWT key is not configured
     */
    private static function initialize(): string
    {
        if (self::$key === null) {
            if (self::$context === null) {
                throw new \RuntimeException('JWT key not configured');
            }
            $configured = config(self::$context, 'session.jwt_key');
            if (!is_string($configured) || $configured === '') {
                throw new \RuntimeException('JWT key not configured');
            }
            self::$key = $configured;

            $configuredAlgorithm = config(self::$context, 'session.jwt_algorithm', 'HS256');
            if (!is_string($configuredAlgorithm)) {
                throw new \RuntimeException('JWT algorithm is invalid');
            }
            $normalizedAlgorithm = strtoupper($configuredAlgorithm);
            if (!in_array($normalizedAlgorithm, ['HS256', 'HS384', 'HS512'], true)) {
                throw new \RuntimeException('Unsupported JWT algorithm. Allowed: HS256, HS384, HS512');
            }
            self::$algorithm = $normalizedAlgorithm;
        }

        return self::$key;
    }

    /**
     * Point the service at a context. The key and algorithm are re-read from it on next use,
     * so switching contexts never keeps signing with the previous one's key.
     */
    public static function setContext(ApplicationContext $context): void
    {
        self::$context = $context;
        self::$key = null;
        self::$algorithm = 'HS256';
    }

    /**
     * Generate new JWT token
     *
     * Creates a signed JWT token with provided payload and expiration.
     *
     * @param array<string, mixed> $payload Token payload data
     * @param int $expiration Token lifetime in seconds
     * @return string Generated JWT token
     */
    public static function generate(array $payload, int $expiration = 900): string
    {
        $key = self::initialize();

        // Lock to HS256 to match signing logic
        $header = [
            'typ' => 'JWT',
            'alg' => self::$algorithm
        ];

        $payload['iat'] = time();  // Issued at
        $payload['exp'] = time() + $expiration;  // Expiration
        $payload['jti'] = bin2hex(random_bytes(16));  // JWT ID

        $headerEncoded = self::base64UrlEncode(json_encode($header, JSON_THROW_ON_ERROR));
        $payloadEncoded = self::base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));

        $data = $headerEncoded . '.' . $payloadEncoded;
        $signature = hash_hmac(self::getHmacAlgorithm(self::$algorithm), $data, $key, true);

        $signatureEncoded = self::base64UrlEncode($signature);

        return $headerEncoded . '.' . $payloadEncoded . '.' . $signatureEncoded;
    }

    /**
     * Decode JWT token
     *
     * Verifies and decodes JWT token into payload data.
     *
     * @param string $token JWT token to decode
     * @return array<string, mixed>|null Decoded payload or null if invalid
     */
    public static function decode(string $token): ?array
    {
        $payload = self::signedPayload($token);

        return $payload !== null && self::hasStarted($payload) && !self::hasEnded($payload) ? $payload : null;
    }

    /**
     * Whether expiry is the only thing wrong with a token: this application signed it, it was
     * valid, and its `exp` has passed. A forged or malformed token is not "expired".
     */
    public static function hasOnlyExpired(string $token): bool
    {
        $payload = self::signedPayload($token);

        return $payload !== null
            && self::isNumericDate($payload['exp'] ?? null)
            && self::hasStarted($payload)
            && self::hasEnded($payload);
    }

    /**
     * The token's claims when its signature verifies, whatever its dates say, else null.
     *
     * @return array<string, mixed>|null
     */
    private static function signedPayload(string $token): ?array
    {
        $key = self::initialize();

        // Revocation is enforced via DB-backed checks outside this class

        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }

        [$headerEncoded, $payloadEncoded, $signatureEncoded] = $parts;

        $header = json_decode(self::base64UrlDecode($headerEncoded), true);
        if (!is_array($header)) {
            return null;
        }

        $headerAlgorithm = isset($header['alg']) ? strtoupper((string) $header['alg']) : '';
        if ($headerAlgorithm !== self::$algorithm) {
            return null;
        }

        // Verify signature
        $signature = hash_hmac(
            self::getHmacAlgorithm(self::$algorithm),
            $headerEncoded . '.' . $payloadEncoded,
            $key,
            true
        );

        $signatureProvided = self::base64UrlDecode($signatureEncoded);
        if (!hash_equals($signature, $signatureProvided)) {
            return null;
        }

        // Decode payload
        $payload = json_decode(self::base64UrlDecode($payloadEncoded), true);

        return is_array($payload) ? $payload : null;
    }

    /**
     * `exp` is required: a token without a usable one counts as ended.
     *
     * @param array<string, mixed> $payload
     */
    private static function hasEnded(array $payload): bool
    {
        return !self::isNumericDate($payload['exp'] ?? null) || (int) $payload['exp'] <= time();
    }

    /**
     * `nbf` and `iat` are optional, but must be dates that have been reached when present.
     *
     * @param array<string, mixed> $payload
     */
    private static function hasStarted(array $payload): bool
    {
        $latest = time() + self::CLOCK_SKEW_SECONDS;
        foreach (['nbf', 'iat'] as $claim) {
            if (
                isset($payload[$claim])
                && (!self::isNumericDate($payload[$claim]) || (int) $payload[$claim] > $latest)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Verify JWT token
     *
     * Checks if token is valid and not expired.
     *
     * @param string $token JWT token to verify
     * @return bool True if token is valid
     */
    public static function verify(string $token): bool
    {
        return self::decode($token) !== null;
    }

    /**
     * Base64URL encode
     *
     * Encodes data for use in URL-safe JWT.
     *
     * @param string $data Data to encode
     * @return string Base64URL encoded string
     */
    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * Base64URL decode
     *
     * Decodes Base64URL encoded JWT components.
     *
     * @param string $data Data to decode
     * @return string Decoded string
     */
    private static function base64UrlDecode(string $data): string
    {
        $b64 = strtr($data, '-_', '+/');
        $b64 .= str_repeat('=', (4 - strlen($b64) % 4) % 4);
        $decoded = base64_decode($b64, true);
        return $decoded === false ? '' : $decoded;
    }

    private static function isNumericDate(mixed $value): bool
    {
        return is_int($value) || (is_string($value) && ctype_digit($value));
    }

    /**
     * Extract payload without signature validation
     *
     * Extracts and decodes the payload portion of a JWT token without
     * validating the signature. This is useful for getting the subject (sub)
     * or other non-secure information for logging purposes.
     *
     * NOTE: This method should NEVER be used for authentication or authorization
     * as it does not verify the token's authenticity.
     *
     * @param string $token JWT token
     * @return array<string, mixed>|null Decoded payload or null if malformed
     */
    public static function getPayloadWithoutValidation(string $token): ?array
    {
        try {
            // Split the token into parts
            $parts = explode('.', $token);
            if (count($parts) !== 3) {
                return null;
            }
            // Decode the payload (middle part)
            $payload = json_decode(self::base64UrlDecode($parts[1]), true);
            return is_array($payload) ? $payload : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Extract claims from token
     *
     * Gets payload claims excluding JWT metadata.
     *
     * @param string $token JWT token
     * @return array<string, mixed>|null Claims or null if invalid
     */
    public static function extractClaims(string $token): ?array
    {
        $payload = self::decode($token);
        return is_array($payload) ? array_diff_key($payload, array_flip(['iat', 'exp', 'jti'])) : null;
    }

    /**
     * Check if token is expired
     *
     * Verifies token expiration timestamp.
     *
     * @param string $token JWT token
     * @return bool True if token is expired
     */
    public static function isExpired(string $token): bool
    {
        $payload = self::decode($token);
        return $payload === null || (isset($payload['exp']) && $payload['exp'] < time());
    }

    /**
     * Sign claims with RS256 (private key) and return a JWT.
     * Does not verify key validity beyond OpenSSL parsing.
     *
     * @param array<string, mixed> $claims
     * @throws \RuntimeException on signing failure
     */
    public static function signRS256(array $claims, string $privateKey): string
    {
        if (!extension_loaded('openssl')) {
            throw new \RuntimeException('OpenSSL extension required for RS256 signing');
        }

        $header = ['typ' => 'JWT', 'alg' => 'RS256'];

        $headerEncoded = self::base64UrlEncode(json_encode($header, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $payloadEncoded = self::base64UrlEncode(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $signingInput = $headerEncoded . '.' . $payloadEncoded;

        $key = openssl_pkey_get_private($privateKey);
        if ($key === false) {
            throw new \RuntimeException('Invalid private key for RS256 signing');
        }

        $signature = '';
        $ok = openssl_sign($signingInput, $signature, $key, OPENSSL_ALGO_SHA256);
        if (!$ok) {
            throw new \RuntimeException('Failed to sign JWT with RS256');
        }

        $signatureEncoded = self::base64UrlEncode($signature);
        return $headerEncoded . '.' . $payloadEncoded . '.' . $signatureEncoded;
    }

    private static function getHmacAlgorithm(string $jwtAlgorithm): string
    {
        return match ($jwtAlgorithm) {
            'HS384' => 'sha384',
            'HS512' => 'sha512',
            default => 'sha256',
        };
    }
}
