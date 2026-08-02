<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT as FirebaseJwt;
use RuntimeException;
use Throwable;

/**
 * Google OAuth2 / OpenID Connect without the google/apiclient dependency —
 * the flow is two HTTPS calls plus an id_token signature check against
 * Google's published JWKS.
 */
final class GoogleOAuth
{
    private const AUTH_ENDPOINT  = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
    private const JWKS_URI       = 'https://www.googleapis.com/oauth2/v3/certs';
    private const ISSUERS        = ['https://accounts.google.com', 'accounts.google.com'];

    public static function configured(): bool
    {
        return (string) Config::get('app.google.client_id', '') !== ''
            && (string) Config::get('app.google.client_secret', '') !== '';
    }

    /** Explicit redirect URI, or the conventional default under app.url. */
    public static function redirectUri(): string
    {
        $explicit = (string) Config::get('app.google.redirect_uri', '');

        return $explicit !== ''
            ? $explicit
            : rtrim((string) Config::get('app.url', ''), '/') . '/auth/google/callback';
    }

    /**
     * Build the consent-screen URL and persist state+nonce server-side so the
     * callback can prove the round trip originated here.
     */
    public static function authorizationUrl(string $ip, ?string $redirectTo = null): string
    {
        if (! self::configured()) {
            throw new RuntimeException('Google OAuth is not configured. Set GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET.');
        }

        $state = bin2hex(random_bytes(32));
        $nonce = bin2hex(random_bytes(32));

        Database::instance()->insert('oauth_states', [
            'state'       => $state,
            'nonce'       => $nonce,
            'redirect_to' => $redirectTo,
            'ip'          => $ip,
            'expires_at'  => gmdate('Y-m-d H:i:s', time() + 600),
            'created_at'  => gmdate('Y-m-d H:i:s'),
        ]);

        return self::AUTH_ENDPOINT . '?' . http_build_query([
            'client_id'     => (string) Config::get('app.google.client_id'),
            'redirect_uri'  => self::redirectUri(),
            'response_type' => 'code',
            'scope'         => 'openid email profile',
            'state'         => $state,
            'nonce'         => $nonce,
            'access_type'   => 'online',
            'prompt'        => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Consume a state token. Single-use: the row is deleted so a replayed
     * callback cannot succeed twice.
     *
     * @return array{nonce:string,redirect_to:?string}
     */
    public static function consumeState(string $state): array
    {
        $db = Database::instance();

        $row = $db->selectOne('SELECT * FROM oauth_states WHERE state = :state', ['state' => $state]);

        if ($row === null) {
            throw HttpException::badRequest('Invalid or already-used OAuth state.');
        }

        $db->delete('oauth_states', ['state' => $state]);

        // Opportunistic cleanup of anything else that has aged out.
        $db->statement('DELETE FROM oauth_states WHERE expires_at < :now', ['now' => gmdate('Y-m-d H:i:s')]);

        if (utc_time((string) $row['expires_at']) < time()) {
            throw HttpException::badRequest('OAuth state has expired. Please try signing in again.');
        }

        return ['nonce' => (string) $row['nonce'], 'redirect_to' => $row['redirect_to'] ?? null];
    }

    /**
     * Exchange the authorization code and validate the returned id_token.
     *
     * @return array{sub:string,email:string,email_verified:bool,name:string,picture:?string}
     */
    public static function exchangeCode(string $code, string $expectedNonce): array
    {
        $response = self::post(self::TOKEN_ENDPOINT, [
            'code'          => $code,
            'client_id'     => (string) Config::get('app.google.client_id'),
            'client_secret' => (string) Config::get('app.google.client_secret'),
            'redirect_uri'  => self::redirectUri(),
            'grant_type'    => 'authorization_code',
        ]);

        $idToken = $response['id_token'] ?? null;

        if (! is_string($idToken) || $idToken === '') {
            throw HttpException::badRequest('Google did not return an id_token.');
        }

        return self::verifyIdToken($idToken, $expectedNonce);
    }

    /**
     * @return array{sub:string,email:string,email_verified:bool,name:string,picture:?string}
     */
    public static function verifyIdToken(string $idToken, ?string $expectedNonce = null): array
    {
        try {
            $keys    = JWK::parseKeySet(self::fetchJwks());
            $decoded = (array) FirebaseJwt::decode($idToken, $keys);
        } catch (Throwable $e) {
            throw HttpException::unauthorized('Could not verify Google identity token: ' . $e->getMessage());
        }

        if (! in_array((string) ($decoded['iss'] ?? ''), self::ISSUERS, true)) {
            throw HttpException::unauthorized('Unexpected id_token issuer.');
        }

        if ((string) ($decoded['aud'] ?? '') !== (string) Config::get('app.google.client_id')) {
            throw HttpException::unauthorized('id_token was not issued for this application.');
        }

        // Binds the token to the authorization request we started.
        if ($expectedNonce !== null && ! hash_equals($expectedNonce, (string) ($decoded['nonce'] ?? ''))) {
            throw HttpException::unauthorized('id_token nonce mismatch.');
        }

        $email = (string) ($decoded['email'] ?? '');

        if ($email === '') {
            throw HttpException::badRequest('Google account did not expose an email address.');
        }

        // An unverified Google email must not be trusted to claim a local
        // account with the same address.
        $verified = (bool) ($decoded['email_verified'] ?? false);

        if (! $verified) {
            throw HttpException::forbidden('Your Google email address is not verified.');
        }

        return [
            'sub'            => (string) ($decoded['sub'] ?? ''),
            'email'          => strtolower($email),
            'email_verified' => $verified,
            'name'           => (string) ($decoded['name'] ?? explode('@', $email)[0]),
            'picture'        => isset($decoded['picture']) ? (string) $decoded['picture'] : null,
        ];
    }

    /** JWKS is cached on disk; Google rotates keys roughly daily. */
    private static function fetchJwks(): array
    {
        $cacheFile = storage_path('tmp/google-jwks.json');
        $ttl       = 3600;

        if (is_file($cacheFile) && (time() - (int) filemtime($cacheFile)) < $ttl) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);

            if (is_array($cached) && isset($cached['keys'])) {
                return $cached;
            }
        }

        $raw  = self::get(self::JWKS_URI);
        $keys = json_decode($raw, true);

        if (! is_array($keys) || ! isset($keys['keys'])) {
            // Serve a stale cache rather than locking everyone out if Google
            // is briefly unreachable.
            if (is_file($cacheFile)) {
                $stale = json_decode((string) file_get_contents($cacheFile), true);

                if (is_array($stale) && isset($stale['keys'])) {
                    return $stale;
                }
            }

            throw new RuntimeException('Could not fetch Google JWKS.');
        }

        if (! is_dir(dirname($cacheFile))) {
            @mkdir(dirname($cacheFile), 0775, true);
        }

        @file_put_contents($cacheFile, $raw, LOCK_EX);

        return $keys;
    }

    private static function get(string $url): string
    {
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ]);

        $body = curl_exec($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $err  = curl_error($handle);
        curl_close($handle);

        if ($body === false || $code >= 400) {
            throw new RuntimeException("GET {$url} failed ({$code}): {$err}");
        }

        return (string) $body;
    }

    private static function post(string $url, array $fields): array
    {
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($fields, '', '&', PHP_QUERY_RFC3986),
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        ]);

        $body = curl_exec($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $err  = curl_error($handle);
        curl_close($handle);

        if ($body === false) {
            throw new RuntimeException("POST {$url} failed: {$err}");
        }

        $decoded = json_decode((string) $body, true);

        if ($code >= 400) {
            $message = is_array($decoded)
                ? (string) ($decoded['error_description'] ?? $decoded['error'] ?? 'unknown error')
                : 'unknown error';

            throw HttpException::badRequest('Google token exchange failed: ' . $message);
        }

        return is_array($decoded) ? $decoded : [];
    }
}
