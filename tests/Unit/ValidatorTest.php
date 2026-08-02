<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\HttpException;
use App\Core\Validator;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    public function test_it_returns_only_validated_keys(): void
    {
        $result = Validator::make(['name' => ' Ali ', 'extra' => 'ignored'])
            ->validate(['name' => 'required|string|max:10']);

        self::assertSame(['name' => 'Ali'], $result, 'strings are trimmed and unlisted keys dropped');
    }

    public function test_it_casts_by_rule(): void
    {
        $result = Validator::make(['age' => '42', 'ratio' => '1.5', 'flag' => 'true'])
            ->validate(['age' => 'int', 'ratio' => 'numeric', 'flag' => 'bool']);

        self::assertSame(42, $result['age']);
        self::assertSame(1.5, $result['ratio']);
        self::assertTrue($result['flag']);
    }

    public function test_missing_required_field_throws_422_with_field_errors(): void
    {
        try {
            Validator::make([])->validate(['email' => 'required|email']);
            self::fail('expected an HttpException');
        } catch (HttpException $e) {
            self::assertSame(422, $e->status);
            self::assertArrayHasKey('email', $e->errors);
        }
    }

    public function test_absent_optional_field_is_not_reported(): void
    {
        $result = Validator::make(['title' => 'Hello'])
            ->validate(['title' => 'string|max:50', 'caption' => 'string|max:50']);

        self::assertSame(['title' => 'Hello'], $result);
        self::assertArrayNotHasKey('caption', $result);
    }

    /** @dataProvider invalidEmails */
    public function test_it_rejects_bad_emails(string $email): void
    {
        $this->expectException(HttpException::class);

        Validator::make(['email' => $email])->validate(['email' => 'required|email']);
    }

    public static function invalidEmails(): array
    {
        return [
            ['not-an-email'],
            ['@example.com'],
            ['a@'],
            ['a b@example.com'],
        ];
    }

    public function test_in_rule_restricts_to_the_listed_values(): void
    {
        $result = Validator::make(['visibility' => 'public'])
            ->validate(['visibility' => 'in:private,public']);

        self::assertSame('public', $result['visibility']);

        $this->expectException(HttpException::class);
        Validator::make(['visibility' => 'secret'])->validate(['visibility' => 'in:private,public']);
    }

    public function test_password_rule_requires_length_and_variety(): void
    {
        // Long enough, with letters and digits.
        $ok = Validator::make(['password' => 'correct-horse-7'])
            ->validate(['password' => 'required|password']);
        self::assertSame('correct-horse-7', $ok['password']);

        $this->expectException(HttpException::class);
        Validator::make(['password' => 'short1'])->validate(['password' => 'required|password']);
    }

    public function test_password_rule_rejects_letters_only(): void
    {
        $this->expectException(HttpException::class);

        Validator::make(['password' => 'allletternodigits'])
            ->validate(['password' => 'required|password']);
    }

    public function test_confirmed_rule_compares_against_the_confirmation_field(): void
    {
        $result = Validator::make(['password' => 'a-good-password-1', 'password_confirmation' => 'a-good-password-1'])
            ->validate(['password' => 'required|confirmed']);

        self::assertSame('a-good-password-1', $result['password']);

        $this->expectException(HttpException::class);
        Validator::make(['password' => 'a-good-password-1', 'password_confirmation' => 'different'])
            ->validate(['password' => 'required|confirmed']);
    }

    public function test_max_applies_to_length_for_strings_and_value_for_numbers(): void
    {
        // 5 characters is within max:5.
        self::assertSame(
            ['code' => 'abcde'],
            Validator::make(['code' => 'abcde'])->validate(['code' => 'string|max:5']),
        );

        // As a number, 10 exceeds max:5 by value.
        $this->expectException(HttpException::class);
        Validator::make(['count' => 10])->validate(['count' => 'int|max:5']);
    }

    /**
     * Regression: a field declared `string` must be measured by LENGTH even
     * when its content looks numeric. All-digit share/album passwords used to
     * fail `max:191` with "Must not be greater than 191", and "0000" failed
     * `min:4` because it was read as the number zero.
     *
     * @dataProvider numericLookingStrings
     */
    public function test_numeric_looking_strings_are_measured_by_length(string $password): void
    {
        $result = Validator::make(['password' => $password])
            ->validate(['password' => 'string|min:4|max:191']);

        self::assertSame($password, $result['password']);
    }

    public static function numericLookingStrings(): array
    {
        return [
            'four digits'      => ['1234'],
            'zeros'            => ['0000'],
            'six digits'       => ['123456'],
            'long digit run'   => ['99999999999999999999'],
            'decimal'          => ['12.50'],
            'negative looking' => ['-1234'],
            'leading zeros'    => ['007007'],
            'exponent form'    => ['1e10'],
        ];
    }

    public function test_short_numeric_string_still_fails_min_by_length(): void
    {
        // "12" is two characters, so min:4 must still reject it.
        $this->expectException(HttpException::class);

        Validator::make(['password' => '12'])->validate(['password' => 'string|min:4|max:191']);
    }

    public function test_numeric_id_string_is_not_capped_by_value(): void
    {
        // Regression: `'id' => 'string|max:64'` used to reject album id 200
        // because 200 > 64 by value, making high-id albums unshareable.
        $result = Validator::make(['id' => '200'])->validate(['id' => 'required|string|max:64']);

        self::assertSame('200', $result['id']);
    }

    public function test_untyped_numeric_field_still_compares_by_value(): void
    {
        // No string/int/numeric declared: fall back to inspecting the value.
        $this->expectException(HttpException::class);

        Validator::make(['count' => 500])->validate(['count' => 'max:100']);
    }
}
