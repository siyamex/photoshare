<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Inline SVG icons (Lucide, ISC licensed).
 *
 * Rendered inline rather than as an icon font or sprite sheet: it costs no
 * extra request, inherits `currentColor` so Tailwind text utilities style it,
 * and needs no external host — the CSP here forbids one.
 */
final class Icon
{
    /** @var array<string,string>|null name => inner SVG markup */
    private static ?array $paths = null;

    /**
     * @param string $name  a key from resources/icons/lucide.php
     * @param string $class Tailwind classes for the <svg>
     * @param string|null $label accessible name; omit for decorative icons
     */
    public static function render(string $name, string $class = 'h-4 w-4', ?string $label = null): string
    {
        self::$paths ??= require base_path('resources/icons/lucide.php');

        $inner = self::$paths[$name] ?? null;

        if ($inner === null) {
            // A typo should be obvious in development, not silently invisible.
            if (config('app.debug', false)) {
                return '<span class="text-red-600" title="Unknown icon: ' . e($name) . '">?</span>';
            }

            return '';
        }

        $accessibility = $label === null
            ? 'aria-hidden="true" focusable="false"'
            : 'role="img" aria-label="' . e($label) . '"';

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" '
            . 'stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" '
            . 'class="%s" %s>%s</svg>',
            e($class),
            $accessibility,
            $inner,
        );
    }

    /**
     * Raw path markup without the <svg> wrapper — for embedding an icon in a
     * composed SVG (the favicon, for instance).
     */
    public static function paths(string $name): string
    {
        self::$paths ??= require base_path('resources/icons/lucide.php');

        return self::$paths[$name] ?? '';
    }

    /** @return list<string> every available icon name */
    public static function names(): array
    {
        self::$paths ??= require base_path('resources/icons/lucide.php');

        return array_keys(self::$paths);
    }
}
