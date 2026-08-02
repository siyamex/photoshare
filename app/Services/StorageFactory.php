<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use RuntimeException;

final class StorageFactory
{
    private static ?Storage $instance = null;

    public static function make(): Storage
    {
        if (self::$instance instanceof Storage) {
            return self::$instance;
        }

        $driver = (string) Config::get('storage.driver', 'local');

        return self::$instance = match ($driver) {
            'spaces' => new SpacesStorage(),
            'local'  => new LocalStorage(),
            default  => throw new RuntimeException("Unknown storage driver '{$driver}'. Use 'local' or 'spaces'."),
        };
    }

    /** Test seam. */
    public static function swap(?Storage $storage): void
    {
        self::$instance = $storage;
    }

    /**
     * Key layout, mirroring the structure in the spec:
     *   users/{id}/originals|thumbnails|previews|videos|raw/...
     */
    public static function originalKey(int $userId, string $publicId, string $extension): string
    {
        $bucketDir = in_array(strtolower($extension), ['mp4', 'mov', 'm4v'], true) ? 'videos' : 'originals';

        return sprintf('users/%d/%s/%s.%s', $userId, $bucketDir, $publicId, strtolower($extension));
    }

    public static function derivativeKey(int $userId, string $publicId, string $name, string $format): string
    {
        $directory = $name === 'thumb' ? 'thumbnails' : 'previews';

        return sprintf('users/%d/%s/%s_%s.%s', $userId, $directory, $publicId, $name, $format);
    }

    public static function userPrefix(int $userId): string
    {
        return sprintf('users/%d/', $userId);
    }
}
