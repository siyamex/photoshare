<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Daily-rotated JSON-lines log. Deliberately dependency-free so the queue
 * worker can log before the container is warm.
 */
final class Logger
{
    private static ?string $channel = null;

    public static function useChannel(string $channel): void
    {
        self::$channel = $channel;
    }

    public static function debug(string $message, array $context = []): void
    {
        if (config('app.debug', false)) {
            self::write('debug', $message, $context);
        }
    }

    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::write('warning', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    public static function exception(\Throwable $e, array $context = []): void
    {
        self::write('error', $e->getMessage(), $context + [
            'exception' => $e::class,
            'file'      => $e->getFile() . ':' . $e->getLine(),
            'trace'     => array_slice(explode("\n", $e->getTraceAsString()), 0, 12),
        ]);
    }

    private static function write(string $level, string $message, array $context): void
    {
        $dir = storage_path('logs');

        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $record = json_encode([
            'ts'      => gmdate('c'),
            'level'   => $level,
            'channel' => self::$channel ?? 'app',
            'message' => $message,
            'context' => self::scrub($context),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        @file_put_contents(
            $dir . DIRECTORY_SEPARATOR . 'app-' . gmdate('Y-m-d') . '.log',
            $record . PHP_EOL,
            FILE_APPEND | LOCK_EX,
        );
    }

    /** Never let a secret reach the log file. */
    private static function scrub(array $context): array
    {
        $sensitive = ['password', 'password_confirmation', 'token', 'secret', 'authorization', 'access_token', 'id_token', 'refresh_token', 'client_secret'];

        foreach ($context as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), $sensitive, true)) {
                $context[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $context[$key] = self::scrub($value);
            }
        }

        return $context;
    }
}
