<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Config;
use App\Core\HttpException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT as FirebaseJwt;
use Firebase\JWT\Key;
use Firebase\JWT\SignatureInvalidException;
use RuntimeException;
use Throwable;

/**
 * Short-lived HS256 access tokens. Refresh tokens are NOT JWTs — they are
 * opaque random strings tracked in the refresh_tokens table so they can be
 * revoked, which a stateless JWT cannot be.
 */
final class Jwt
{
    private static function secret(): string
    {
        $secret = (string) Config::get('app.jwt.secret', '');

        if (strlen($secret) < 32) {
            throw new RuntimeException(
                'JWT_SECRET is missing or shorter than 32 characters. Run: php bin/console key:generate'
            );
        }

        return $secret;
    }

    /** @param array<string,mixed> $claims */
    public static function issueAccessToken(int $userId, string $role, array $claims = []): string
    {
        $now = time();
        $ttl = (int) Config::get('app.jwt.access_ttl', 900);

        $payload = $claims + [
            'iss'  => (string) Config::get('app.jwt.issuer', 'photos.mv'),
            'sub'  => (string) $userId,
            'role' => $role,
            'iat'  => $now,
            'nbf'  => $now,
            'exp'  => $now + $ttl,
            'jti'  => bin2hex(random_bytes(12)),
            'typ'  => 'access',
        ];

        return FirebaseJwt::encode($payload, self::secret(), (string) Config::get('app.jwt.algo', 'HS256'));
    }

    /** @return array<string,mixed> */
    public static function verify(string $token): array
    {
        try {
            $decoded = (array) FirebaseJwt::decode(
                $token,
                new Key(self::secret(), (string) Config::get('app.jwt.algo', 'HS256')),
            );
        } catch (ExpiredException) {
            throw HttpException::unauthorized('Access token has expired.');
        } catch (SignatureInvalidException) {
            throw HttpException::unauthorized('Token signature is invalid.');
        } catch (Throwable) {
            throw HttpException::unauthorized('Token is malformed.');
        }

        if (($decoded['typ'] ?? null) !== 'access') {
            throw HttpException::unauthorized('Wrong token type.');
        }

        if (($decoded['iss'] ?? null) !== (string) Config::get('app.jwt.issuer', 'photos.mv')) {
            throw HttpException::unauthorized('Token issuer mismatch.');
        }

        return $decoded;
    }

    /**
     * Single-purpose signed token for email links (verification etc.).
     * Not an access token: verify() refuses it because typ differs.
     */
    public static function issueActionToken(string $purpose, int $userId, int $ttlSeconds): string
    {
        $now = time();

        return FirebaseJwt::encode([
            'iss' => (string) Config::get('app.jwt.issuer', 'photos.mv'),
            'sub' => (string) $userId,
            'iat' => $now,
            'exp' => $now + $ttlSeconds,
            'typ' => 'action:' . $purpose,
        ], self::secret(), (string) Config::get('app.jwt.algo', 'HS256'));
    }

    /** @return int the user id the token was issued for */
    public static function verifyActionToken(string $token, string $purpose): int
    {
        try {
            $decoded = (array) FirebaseJwt::decode(
                $token,
                new Key(self::secret(), (string) Config::get('app.jwt.algo', 'HS256')),
            );
        } catch (ExpiredException) {
            throw HttpException::unauthorized('This link has expired. Please request a new one.');
        } catch (Throwable) {
            throw HttpException::unauthorized('This link is invalid.');
        }

        if (($decoded['typ'] ?? null) !== 'action:' . $purpose) {
            throw HttpException::unauthorized('This link is invalid.');
        }

        $userId = (int) ($decoded['sub'] ?? 0);

        if ($userId <= 0) {
            throw HttpException::unauthorized('This link is invalid.');
        }

        return $userId;
    }

    /** Opaque refresh token; only its SHA-256 is ever persisted. */
    public static function generateRefreshToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    }

    public static function hashRefreshToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
