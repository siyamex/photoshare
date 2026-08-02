<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Album;
use App\Services\UploadService;
use PHPUnit\Framework\TestCase;

final class UploadHelpersTest extends TestCase
{
    /** @dataProvider filenames */
    public function test_it_strips_path_components_and_control_characters(string $input, string $expected): void
    {
        self::assertSame($expected, UploadService::sanitiseFilename($input));
    }

    public static function filenames(): array
    {
        return [
            'plain'              => ['beach.jpg', 'beach.jpg'],
            'unix traversal'     => ['../../etc/passwd', '....etcpasswd'],
            'windows traversal'  => ['..\\..\\windows\\system32\\cmd.exe', '....windowssystem32cmd.exe'],
            'absolute path'      => ['/var/www/x.jpg', 'varwwwx.jpg'],
            'null byte'          => ["shell.php\0.jpg", 'shell.php.jpg'],
            'newline'            => ["a\nb.jpg", 'ab.jpg'],
            'surrounding space'  => ['  photo.jpg  ', 'photo.jpg'],
            'empty becomes name' => ['', 'upload'],
            'only slashes'       => ['///', 'upload'],
            'unicode kept'       => ['ދިވެހި.jpg', 'ދިވެހި.jpg'],
        ];
    }

    /** @dataProvider byteSizes */
    public function test_human_bytes(int $bytes, string $expected): void
    {
        self::assertSame($expected, UploadService::humanBytes($bytes));
    }

    public static function byteSizes(): array
    {
        return [
            [0, '0 B'],
            [512, '512 B'],
            [1024, '1.0 KB'],
            [1536, '1.5 KB'],
            [1024 ** 2, '1.0 MB'],
            [1024 ** 3, '1.0 GB'],
            [2 * 1024 ** 3, '2.0 GB'],
            [1024 ** 4, '1.0 TB'],
        ];
    }

    /** @dataProvider slugs */
    public function test_slugify(string $input, string $expected): void
    {
        self::assertSame($expected, Album::slugify($input));
    }

    public static function slugs(): array
    {
        return [
            'simple'          => ['Wedding Photos', 'wedding-photos'],
            'punctuation'     => ['Ali & Aisha: 2026!', 'ali-aisha-2026'],
            'collapse dashes' => ['a---b', 'a-b'],
            'trim dashes'     => ['  -hello-  ', 'hello'],
            'empty fallback'  => ['', 'album'],
            'symbols only'    => ['!!!', 'album'],
            'accents folded'  => ['Malé Trip', 'male-trip'],
        ];
    }

    public function test_slug_is_length_capped(): void
    {
        self::assertLessThanOrEqual(100, mb_strlen(Album::slugify(str_repeat('long title ', 40))));
    }
}
