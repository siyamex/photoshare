<?php

declare(strict_types=1);

namespace App\Core;

use Dotenv\Dotenv;

/**
 * Flat dot-notation config store, hydrated once from config/*.php.
 */
final class Config
{
    private static array $items = [];

    private static bool $loaded = false;

    public static function load(string $configDir, string $envDir): void
    {
        if (self::$loaded) {
            return;
        }

        if (is_file($envDir . '/.env')) {
            Dotenv::createImmutable($envDir)->safeLoad();
        }

        foreach (glob($configDir . '/*.php') ?: [] as $file) {
            $key = basename($file, '.php');
            self::$items[$key] = require $file;
        }

        self::$loaded = true;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $segments = explode('.', $key);
        $value    = self::$items;

        foreach ($segments as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    /** Test seam — lets tests inject config without touching disk. */
    public static function set(string $key, mixed $value): void
    {
        $segments = explode('.', $key);
        $ref      = &self::$items;

        foreach ($segments as $segment) {
            if (! isset($ref[$segment]) || ! is_array($ref[$segment])) {
                $ref[$segment] = [];
            }
            $ref = &$ref[$segment];
        }

        $ref = $value;
    }
}
