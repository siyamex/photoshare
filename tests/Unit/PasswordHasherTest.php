<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Auth\PasswordHasher;
use PHPUnit\Framework\TestCase;

final class PasswordHasherTest extends TestCase
{
    public function test_hash_verifies_against_the_original(): void
    {
        $hash = PasswordHasher::hash('a-reasonable-password-1');

        self::assertNotSame('a-reasonable-password-1', $hash);
        self::assertTrue(PasswordHasher::verify('a-reasonable-password-1', $hash));
    }

    public function test_wrong_password_fails(): void
    {
        $hash = PasswordHasher::verify('nope', PasswordHasher::hash('a-reasonable-password-1'));

        self::assertFalse($hash);
    }

    public function test_hashes_are_salted_so_two_hashes_differ(): void
    {
        self::assertNotSame(
            PasswordHasher::hash('same-password-1'),
            PasswordHasher::hash('same-password-1'),
        );
    }

    public function test_empty_stored_hash_never_verifies(): void
    {
        // Guards the Google-only account path, where password_hash is NULL.
        self::assertFalse(PasswordHasher::verify('anything', ''));
    }

    /**
     * bcrypt truncates at 72 bytes. Pre-hashing keeps the whole passphrase
     * significant, so two long passwords sharing a 72-byte prefix must not
     * be interchangeable.
     */
    public function test_long_passwords_past_72_bytes_remain_distinct(): void
    {
        $prefix = str_repeat('x', 72);

        $hash = PasswordHasher::hash($prefix . 'AAAA1');

        self::assertTrue(PasswordHasher::verify($prefix . 'AAAA1', $hash));
        self::assertFalse(
            PasswordHasher::verify($prefix . 'BBBB1', $hash),
            'a differing suffix beyond 72 bytes must not verify',
        );
    }

    public function test_algorithm_is_one_we_expect(): void
    {
        self::assertContains(
            PasswordHasher::algorithm(),
            [PASSWORD_BCRYPT, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT],
        );
    }

    public function test_freshly_created_hash_does_not_need_rehashing(): void
    {
        self::assertFalse(PasswordHasher::needsRehash(PasswordHasher::hash('another-password-1')));
    }
}
