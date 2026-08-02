<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;
use Throwable;

/**
 * Plain-PHP templates with a single layout slot. Views receive data as
 * extracted locals; escaping is the template's job via e().
 */
final class View
{
    private static array $shared = [];

    public static function share(string $key, mixed $value): void
    {
        self::$shared[$key] = $value;
    }

    public static function render(string $template, array $data = []): string
    {
        $path = base_path('resources/views/' . str_replace('.', '/', $template) . '.php');

        if (! is_file($path)) {
            throw new RuntimeException("View not found: {$template}");
        }

        $data = array_merge(self::$shared, $data);

        $content = self::capture($path, $data);

        // A template sets $__layout to opt into a wrapper.
        $layout = $data['__layout'] ?? self::$layoutFromCapture;
        self::$layoutFromCapture = null;

        if (is_string($layout) && $layout !== '') {
            $layoutPath = base_path('resources/views/' . str_replace('.', '/', $layout) . '.php');

            if (! is_file($layoutPath)) {
                throw new RuntimeException("Layout not found: {$layout}");
            }

            return self::capture($layoutPath, array_merge($data, ['slot' => $content]));
        }

        return $content;
    }

    private static ?string $layoutFromCapture = null;

    /** Templates call View::layout('layouts.app') at the top of the file. */
    public static function layout(string $name): void
    {
        self::$layoutFromCapture = $name;
    }

    public static function partial(string $template, array $data = []): string
    {
        $path = base_path('resources/views/' . str_replace('.', '/', $template) . '.php');

        if (! is_file($path)) {
            throw new RuntimeException("Partial not found: {$template}");
        }

        return self::capture($path, array_merge(self::$shared, $data));
    }

    private static function capture(string $path, array $data): string
    {
        $level = ob_get_level();
        ob_start();

        try {
            (static function () use ($path, $data): void {
                extract($data, EXTR_SKIP);
                require $path;
            })();
        } catch (Throwable $e) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }

            throw $e;
        }

        return (string) ob_get_clean();
    }
}
