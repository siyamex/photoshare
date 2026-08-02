<?php

declare(strict_types=1);

namespace App\Support;

use App\Core\Config;
use RuntimeException;

/**
 * AES-256-GCM for settings secrets. The key is derived from JWT_SECRET, so
 * rotating that secret invalidates stored ciphertexts — re-enter the API keys
 * in the admin panel after a rotation.
 *
 * (libsodium would be preferred, but ext-sodium is disabled in this XAMPP
 * build; openssl AES-GCM is the solid fallback.)
 */
final class Crypto
{
    private const CIPHER = 'aes-256-gcm';

    private static function key(): string
    {
        $secret = (string) Config::get('app.jwt.secret', '');

        if (strlen($secret) < 32) {
            throw new RuntimeException('Cannot derive an encryption key: JWT_SECRET is not set.');
        }

        return hash('sha256', 'settings-encryption|' . $secret, true);
    }

    public static function encrypt(string $plaintext): string
    {
        $iv  = random_bytes(12);
        $tag = '';

        $cipher = openssl_encrypt($plaintext, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);

        if ($cipher === false) {
            throw new RuntimeException('Encryption failed.');
        }

        return base64_encode($iv . $tag . $cipher);
    }

    public static function decrypt(string $encoded): ?string
    {
        $raw = base64_decode($encoded, true);

        if ($raw === false || strlen($raw) < 29) {
            return null;
        }

        $iv     = substr($raw, 0, 12);
        $tag    = substr($raw, 12, 16);
        $cipher = substr($raw, 28);

        $plain = openssl_decrypt($cipher, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag);

        return $plain === false ? null : $plain;
    }
}
