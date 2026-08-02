<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Models\User;
use App\Services\Mailer;
use App\Support\Logger;
use Throwable;

final class AuthService
{
    /**
     * Password login. Failure messages are deliberately identical for
     * "no such user" and "wrong password" so the endpoint cannot be used to
     * enumerate registered addresses.
     *
     * @return array{user:array,tokens:array}
     */
    public function loginWithPassword(string $email, string $password, Request $request): array
    {
        $email = strtolower(trim($email));
        $user  = User::findByEmail($email);

        // Always spend the cost of one hash so the response time does not
        // reveal whether the address exists.
        $hash = $user['password_hash'] ?? '$2y$12$' . str_repeat('.', 53);
        $ok   = PasswordHasher::verify($password, (string) $hash);

        if ($user === null || ! $ok || ($user['password_hash'] ?? null) === null) {
            $this->logLogin(null, $email, 'password', false, 'invalid_credentials', $request);

            throw HttpException::unauthorized('Those credentials do not match our records.');
        }

        $this->assertUsable($user, $email, 'password', $request);

        // Opportunistically upgrade the stored hash if the cost/algorithm moved.
        if (PasswordHasher::needsRehash((string) $user['password_hash'])) {
            User::updatePasswordHash((int) $user['id'], PasswordHasher::hash($password));
        }

        return $this->completeLogin($user, 'password', $request);
    }

    /**
     * Google sign-in. Links to an existing local account by verified email,
     * otherwise provisions a new one.
     *
     * @param array{sub:string,email:string,name:string,picture:?string} $profile
     * @return array{user:array,tokens:array}
     */
    public function loginWithGoogle(array $profile, Request $request): array
    {
        $db = Database::instance();

        $link = $db->selectOne(
            'SELECT user_id FROM oauth_accounts WHERE provider = :provider AND provider_user_id = :sub',
            ['provider' => 'google', 'sub' => $profile['sub']],
        );

        if ($link !== null) {
            $user = User::find((int) $link['user_id']);

            if ($user === null) {
                throw HttpException::unauthorized('The linked account no longer exists.');
            }
        } else {
            $existing = User::findByEmail($profile['email']);

            if ($existing !== null) {
                // Safe to link: GoogleOAuth rejects unverified emails upstream.
                $user = $existing;
            } else {
                $userId = User::create([
                    'name'              => $profile['name'],
                    'email'             => $profile['email'],
                    'password_hash'     => null,
                    'role'              => 'photographer',
                    'status'            => 'active',
                    'email_verified_at' => gmdate('Y-m-d H:i:s'),
                ]);

                $user = User::find($userId);

                if ($user === null) {
                    throw new \RuntimeException('Failed to provision the Google user.');
                }

                Audit::record($userId, 'user.registered', 'user', $userId, ['via' => 'google'], $request);
            }

            $now = gmdate('Y-m-d H:i:s');
            $db->insert('oauth_accounts', [
                'user_id'          => (int) $user['id'],
                'provider'         => 'google',
                'provider_user_id' => $profile['sub'],
                'email'            => $profile['email'],
                'avatar_url'       => $profile['picture'],
                'created_at'       => $now,
                'updated_at'       => $now,
            ]);
        }

        $this->assertUsable($user, $profile['email'], 'google', $request);

        return $this->completeLogin($user, 'google', $request);
    }

    /**
     * Rotate a refresh token. Reuse of an already-rotated token means the token
     * leaked, so the entire family is revoked rather than just refused.
     *
     * @return array{user:array,tokens:array}
     */
    public function refresh(string $refreshToken, Request $request): array
    {
        $db   = Database::instance();
        $hash = Jwt::hashRefreshToken($refreshToken);

        $row = $db->selectOne('SELECT * FROM refresh_tokens WHERE token_hash = :hash', ['hash' => $hash]);

        if ($row === null) {
            throw HttpException::unauthorized('Refresh token is not recognised.');
        }

        if ($row['rotated_to'] !== null) {
            $db->statement(
                'UPDATE refresh_tokens SET revoked_at = :now WHERE family_id = :family AND revoked_at IS NULL',
                ['now' => gmdate('Y-m-d H:i:s'), 'family' => $row['family_id']],
            );

            Logger::warning('Refresh token reuse detected; family revoked.', [
                'user_id' => (int) $row['user_id'],
                'family'  => $row['family_id'],
                'ip'      => $request->ip,
            ]);

            throw HttpException::unauthorized('This session has been revoked. Please sign in again.');
        }

        if ($row['revoked_at'] !== null) {
            throw HttpException::unauthorized('This session has been revoked. Please sign in again.');
        }

        if (utc_time((string) $row['expires_at']) < time()) {
            throw HttpException::unauthorized('Session has expired. Please sign in again.');
        }

        $user = User::find((int) $row['user_id']);

        if ($user === null) {
            throw HttpException::unauthorized('Account no longer exists.');
        }

        $this->assertUsable($user, (string) $user['email'], 'refresh', $request);

        $next     = Jwt::generateRefreshToken();
        $nextHash = Jwt::hashRefreshToken($next);

        $db->transaction(function (Database $db) use ($row, $nextHash, $user, $request): void {
            $db->update('refresh_tokens', [
                'rotated_to' => $nextHash,
                'revoked_at' => gmdate('Y-m-d H:i:s'),
            ], ['id' => (int) $row['id']]);

            $db->insert('refresh_tokens', [
                'user_id'     => (int) $user['id'],
                'token_hash'  => $nextHash,
                'family_id'   => $row['family_id'],
                'device_name' => $row['device_name'],
                'ip'          => $request->ip,
                'user_agent'  => $request->userAgent,
                'expires_at'  => gmdate('Y-m-d H:i:s', time() + (int) Config::get('app.jwt.refresh_ttl', 2592000)),
                'created_at'  => gmdate('Y-m-d H:i:s'),
            ]);
        });

        $this->logLogin((int) $user['id'], (string) $user['email'], 'refresh', true, null, $request);

        return [
            'user'   => $user,
            'tokens' => [
                'access_token'  => Jwt::issueAccessToken((int) $user['id'], (string) $user['role']),
                'refresh_token' => $next,
                'token_type'    => 'Bearer',
                'expires_in'    => (int) Config::get('app.jwt.access_ttl', 900),
            ],
        ];
    }

    public function logout(string $refreshToken): void
    {
        Database::instance()->statement(
            'UPDATE refresh_tokens SET revoked_at = :now WHERE token_hash = :hash AND revoked_at IS NULL',
            ['now' => gmdate('Y-m-d H:i:s'), 'hash' => Jwt::hashRefreshToken($refreshToken)],
        );
    }

    public function logoutAllDevices(int $userId): void
    {
        Database::instance()->statement(
            'UPDATE refresh_tokens SET revoked_at = :now WHERE user_id = :user_id AND revoked_at IS NULL',
            ['now' => gmdate('Y-m-d H:i:s'), 'user_id' => $userId],
        );
    }

    /**
     * When SMTP is configured, new accounts start 'pending' and must click a
     * verification link. Without a mailer we auto-activate — otherwise nobody
     * could ever sign in on a fresh install.
     *
     * @return array{user:array,tokens?:array,verification_required?:bool}
     */
    public function register(string $name, string $email, string $password, Request $request): array
    {
        $email = strtolower(trim($email));

        if (User::findByEmail($email) !== null) {
            // A 409 here is an enumeration trade-off we accept: without it,
            // legitimate signups get an unexplainable failure.
            throw HttpException::conflict('An account with that email already exists.');
        }

        $requireVerification = Mailer::configured();

        $userId = User::create([
            'name'              => $name,
            'email'             => $email,
            'password_hash'     => PasswordHasher::hash($password),
            'role'              => 'photographer',
            'status'            => $requireVerification ? 'pending' : 'active',
            'email_verified_at' => $requireVerification ? null : gmdate('Y-m-d H:i:s'),
        ]);

        $user = User::find($userId);

        if ($user === null) {
            throw new \RuntimeException('Failed to create the account.');
        }

        Audit::record($userId, 'user.registered', 'user', $userId, ['via' => 'password'], $request);

        if ($requireVerification) {
            // A failed send must not roll back the account: the user can ask
            // for a resend once SMTP recovers.
            try {
                $this->sendVerificationEmail($user);
            } catch (Throwable $e) {
                Logger::error('Verification email failed at registration.', [
                    'user_id' => $userId,
                    'error'   => $e->getMessage(),
                ]);
            }

            return ['user' => $user, 'verification_required' => true];
        }

        return $this->completeLogin($user, 'password', $request);
    }

    public function sendVerificationEmail(array $user): void
    {
        $ttlMinutes = (int) Config::get('mail.verify_ttl_minutes', 1440);

        $token = Jwt::issueActionToken('verify-email', (int) $user['id'], $ttlMinutes * 60);
        $link  = rtrim((string) Config::get('app.url', ''), '/') . '/verify-email?token=' . urlencode($token);

        Mailer::sendVerification((string) $user['email'], (string) $user['name'], $link, $ttlMinutes);
    }

    /** Always quiet: reveals nothing about whether the address exists. */
    public function resendVerification(string $email): void
    {
        $user = User::findByEmail(strtolower(trim($email)));

        if ($user === null || ($user['status'] ?? '') !== 'pending' || ! Mailer::configured()) {
            return;
        }

        try {
            $this->sendVerificationEmail($user);
        } catch (Throwable $e) {
            Logger::error('Verification resend failed.', ['error' => $e->getMessage()]);
        }
    }

    /** @return array the activated user */
    public function verifyEmail(string $token): array
    {
        $userId = Jwt::verifyActionToken($token, 'verify-email');
        $user   = User::find($userId);

        if ($user === null) {
            throw HttpException::unauthorized('This account no longer exists.');
        }

        if (($user['status'] ?? '') === 'pending') {
            Database::instance()->update('users', [
                'status'            => 'active',
                'email_verified_at' => gmdate('Y-m-d H:i:s'),
                'updated_at'        => gmdate('Y-m-d H:i:s'),
            ], ['id' => $userId]);

            Audit::record($userId, 'user.email_verified', 'user', $userId);
        }

        return User::find($userId) ?? $user;
    }

    /**
     * Start a password reset. Always behaves identically whether or not the
     * address exists (anti-enumeration). The raw token goes into the email;
     * only its SHA-256 is stored.
     */
    public function forgotPassword(string $email, Request $request): void
    {
        $email = strtolower(trim($email));
        $user  = User::findByEmail($email);

        if ($user === null) {
            return;
        }

        $db  = Database::instance();
        $now = gmdate('Y-m-d H:i:s');

        // One live token per address; a new request supersedes the old one.
        $db->statement('DELETE FROM password_resets WHERE email = :email', ['email' => $email]);

        $raw        = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $ttlMinutes = (int) Config::get('mail.reset_ttl_minutes', 60);

        $db->insert('password_resets', [
            'email'      => $email,
            'token_hash' => hash('sha256', $raw),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + $ttlMinutes * 60),
            'created_at' => $now,
        ]);

        Audit::record((int) $user['id'], 'user.password_reset_requested', 'user', (int) $user['id'], [], $request);

        if (! Mailer::configured()) {
            Logger::warning('Password reset requested but mail is not configured.', ['email' => $email]);

            return;
        }

        try {
            $link = rtrim((string) Config::get('app.url', ''), '/') . '/reset-password?token=' . urlencode($raw);
            Mailer::sendPasswordReset($email, (string) $user['name'], $link, $ttlMinutes);
        } catch (Throwable $e) {
            Logger::error('Password reset email failed.', ['error' => $e->getMessage()]);
        }
    }

    /** Complete a reset with the emailed token. */
    public function resetPassword(string $token, string $password, Request $request): void
    {
        $db  = Database::instance();
        $row = $db->selectOne(
            'SELECT * FROM password_resets WHERE token_hash = :hash',
            ['hash' => hash('sha256', $token)],
        );

        if ($row === null || $row['used_at'] !== null) {
            throw HttpException::unauthorized('This reset link is invalid or has already been used.');
        }

        if (utc_time((string) $row['expires_at']) < time()) {
            throw HttpException::unauthorized('This reset link has expired. Please request a new one.');
        }

        $user = User::findByEmail((string) $row['email']);

        if ($user === null) {
            throw HttpException::unauthorized('This account no longer exists.');
        }

        User::updatePasswordHash((int) $user['id'], PasswordHasher::hash($password));

        $db->update('password_resets', ['used_at' => gmdate('Y-m-d H:i:s')], ['id' => (int) $row['id']]);

        // A reset proves control of the email, not of existing sessions —
        // sign everything out.
        $this->logoutAllDevices((int) $user['id']);

        Audit::record((int) $user['id'], 'user.password_reset', 'user', (int) $user['id'], [], $request);
    }

    /**
     * Issue a fresh token pair for an already-authenticated user (e.g. right
     * after they changed their password and every session was revoked).
     *
     * @return array{user:array,tokens:array}
     */
    public function refreshlessLogin(array $user, Request $request): array
    {
        return $this->completeLogin($user, 'password', $request);
    }

    /** @return array{user:array,tokens:array} */
    private function completeLogin(array $user, string $method, Request $request): array
    {
        $refresh  = Jwt::generateRefreshToken();
        $familyId = self::uuid4();

        Database::instance()->insert('refresh_tokens', [
            'user_id'     => (int) $user['id'],
            'token_hash'  => Jwt::hashRefreshToken($refresh),
            'family_id'   => $familyId,
            'device_name' => self::deviceName($request->userAgent),
            'ip'          => $request->ip,
            'user_agent'  => $request->userAgent,
            'expires_at'  => gmdate('Y-m-d H:i:s', time() + (int) Config::get('app.jwt.refresh_ttl', 2592000)),
            'created_at'  => gmdate('Y-m-d H:i:s'),
        ]);

        User::touchLogin((int) $user['id'], $request->ip);
        $this->logLogin((int) $user['id'], (string) $user['email'], $method, true, null, $request);

        return [
            'user'   => $user,
            'tokens' => [
                'access_token'  => Jwt::issueAccessToken((int) $user['id'], (string) $user['role']),
                'refresh_token' => $refresh,
                'token_type'    => 'Bearer',
                'expires_in'    => (int) Config::get('app.jwt.access_ttl', 900),
            ],
        ];
    }

    private function assertUsable(array $user, string $email, string $method, Request $request): void
    {
        $status = (string) ($user['status'] ?? '');

        if ($status === 'suspended') {
            $this->logLogin((int) $user['id'], $email, $method, false, 'suspended', $request);

            throw HttpException::forbidden('This account has been suspended. Contact support.');
        }

        if ($status === 'deleted' || ($user['deleted_at'] ?? null) !== null) {
            $this->logLogin((int) $user['id'], $email, $method, false, 'deleted', $request);

            throw HttpException::forbidden('This account is no longer active.');
        }

        if ($status === 'pending') {
            $this->logLogin((int) $user['id'], $email, $method, false, 'unverified', $request);

            throw HttpException::forbidden('Please verify your email address before signing in.');
        }
    }

    private function logLogin(
        ?int $userId,
        ?string $email,
        string $method,
        bool $successful,
        ?string $reason,
        Request $request,
    ): void {
        Database::instance()->insert('login_logs', [
            'user_id'    => $userId,
            'email'      => $email,
            'method'     => $method,
            'successful' => $successful,
            'reason'     => $reason,
            'ip'         => $request->ip,
            'user_agent' => $request->userAgent,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    private static function deviceName(string $userAgent): string
    {
        foreach ([
            'Edg/'      => 'Edge',
            'OPR/'      => 'Opera',
            'Chrome/'   => 'Chrome',
            'Firefox/'  => 'Firefox',
            'Safari/'   => 'Safari',
        ] as $needle => $name) {
            if (str_contains($userAgent, $needle)) {
                $platform = match (true) {
                    str_contains($userAgent, 'Windows')        => 'Windows',
                    str_contains($userAgent, 'Android')        => 'Android',
                    str_contains($userAgent, 'iPhone'),
                    str_contains($userAgent, 'iPad')           => 'iOS',
                    str_contains($userAgent, 'Mac OS X')       => 'macOS',
                    str_contains($userAgent, 'Linux')          => 'Linux',
                    default                                    => 'Unknown',
                };

                return $name . ' on ' . $platform;
            }
        }

        return 'Unknown device';
    }

    public static function uuid4(): string
    {
        $bytes    = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
