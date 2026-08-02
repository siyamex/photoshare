<?php

declare(strict_types=1);

namespace App\Auth;

/**
 * Prefers Argon2id, falls back to bcrypt. XAMPP's PHP is frequently built
 * without libargon2, so the algorithm is chosen at runtime rather than assumed.
 */
final class PasswordHasher
{
    public static function algorithm(): string
    {
        return defined('PASSWORD_ARGON2ID') && in_array('argon2id', password_algos(), true)
            ? PASSWORD_ARGON2ID
            : PASSWORD_BCRYPT;
    }

    private static function options(string $algorithm): array
    {
        return $algorithm === PASSWORD_BCRYPT
            ? ['cost' => 12]
            : ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 2];
    }

    public static function hash(string $plain): string
    {
        // bcrypt silently truncates at 72 bytes; pre-hashing keeps the whole
        // passphrase significant. base64 keeps the result NUL-free.
        $algorithm = self::algorithm();
        $input     = $algorithm === PASSWORD_BCRYPT ? self::prehash($plain) : $plain;

        $hash = password_hash($input, $algorithm, self::options($algorithm));

        if (! is_string($hash) || $hash === '') {
            throw new \RuntimeException('Password hashing failed.');
        }

        return $hash;
    }

    public static function verify(string $plain, string $hash): bool
    {
        if ($hash === '') {
            return false;
        }

        $info = password_get_info($hash);

        $input = ($info['algo'] ?? null) === PASSWORD_BCRYPT ? self::prehash($plain) : $plain;

        return password_verify($input, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        $algorithm = self::algorithm();

        return password_needs_rehash($hash, $algorithm, self::options($algorithm));
    }

    private static function prehash(string $plain): string
    {
        return base64_encode(hash('sha256', $plain, true));
    }
}
