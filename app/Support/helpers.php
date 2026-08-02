<?php

declare(strict_types=1);

use App\Core\Config;

if (! function_exists('base_path')) {
    /** Absolute path from the project root. */
    function base_path(string $path = ''): string
    {
        $root = dirname(__DIR__, 2);

        return $path === '' ? $root : $root . DIRECTORY_SEPARATOR . ltrim($path, '/\\');
    }
}

if (! function_exists('storage_path')) {
    function storage_path(string $path = ''): string
    {
        return base_path('storage' . ($path === '' ? '' : DIRECTORY_SEPARATOR . ltrim($path, '/\\')));
    }
}

if (! function_exists('config')) {
    /** Read a dot-notation config value: config('storage.bucket'). */
    function config(string $key, mixed $default = null): mixed
    {
        return Config::get($key, $default);
    }
}

if (! function_exists('env')) {
    function env(string $key, mixed $default = null): mixed
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        if ($value === false || $value === null || $value === '') {
            return $default;
        }

        return match (strtolower((string) $value)) {
            'true', '(true)'   => true,
            'false', '(false)' => false,
            'null', '(null)'   => null,
            default            => $value,
        };
    }
}

if (! function_exists('asset')) {
    /**
     * URL for a built asset, stamped with its last-modified time.
     *
     * Without this the browser keeps serving app.css/app.js from cache after a
     * rebuild, so fixes appear not to have landed — the single most confusing
     * failure mode during development. The stamp changes whenever the file
     * does, which busts the cache exactly when it should.
     */
    function asset(string $path): string
    {
        $path = '/' . ltrim($path, '/');
        $file = base_path('public' . $path);
        $url  = rtrim((string) config('app.url', ''), '/') . $path;

        $stamp = is_file($file) ? filemtime($file) : false;

        return $stamp === false ? $url : $url . '?v=' . $stamp;
    }
}

if (! function_exists('icon')) {
    /**
     * Inline an SVG icon: icon('camera', 'h-5 w-5 text-lagoon-600').
     * Pass $label only when the icon is the sole content of a control.
     */
    function icon(string $name, string $class = 'h-4 w-4', ?string $label = null): string
    {
        return App\Support\Icon::render($name, $class, $label);
    }
}

if (! function_exists('utc_time')) {
    /**
     * Parse a DB datetime as UTC. Every timestamp this app writes uses
     * gmdate(), but bare strtotime() assumes the local timezone (UTC+5 here),
     * which would shift every expiry comparison by five hours.
     */
    function utc_time(string $value): int
    {
        $parsed = strtotime($value . ' UTC');

        return $parsed === false ? 0 : $parsed;
    }
}

if (! function_exists('e')) {
    /** HTML-escape for output in views. */
    function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
