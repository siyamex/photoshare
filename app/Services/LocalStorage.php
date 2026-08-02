<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\Jwt;
use App\Core\Config;
use RuntimeException;

/**
 * Filesystem driver that mirrors the Spaces key layout under storage/public.
 * Lets the whole upload → process → view pipeline run with no cloud account.
 *
 * "Signed" URLs here are HMAC-stamped links served by a PHP route, which is
 * enough to keep private originals from being guessable in development.
 */
final class LocalStorage implements Storage
{
    private readonly string $root;

    public function __construct()
    {
        $this->root = rtrim((string) Config::get('storage.local.root', storage_path('public')), '/\\');

        if (! is_dir($this->root) && ! @mkdir($this->root, 0775, true) && ! is_dir($this->root)) {
            throw new RuntimeException("Cannot create storage root: {$this->root}");
        }
    }

    public function put(string $key, string $contents, string $mime, bool $public = false): void
    {
        $path = $this->absolute($key);
        $this->ensureDirectory(dirname($path));

        if (@file_put_contents($path, $contents, LOCK_EX) === false) {
            throw new RuntimeException("Failed writing {$key}");
        }
    }

    public function putFile(string $key, string $localPath, string $mime, bool $public = false): void
    {
        if (! is_file($localPath)) {
            throw new RuntimeException("Source file missing: {$localPath}");
        }

        $path = $this->absolute($key);
        $this->ensureDirectory(dirname($path));

        // copy() streams internally, so a 2 GB original never enters memory.
        if (! @copy($localPath, $path)) {
            throw new RuntimeException("Failed copying to {$key}");
        }
    }

    public function getToFile(string $key, string $localPath): bool
    {
        $path = $this->absolute($key);

        if (! is_file($path)) {
            return false;
        }

        $this->ensureDirectory(dirname($localPath));

        return @copy($path, $localPath);
    }

    public function get(string $key): ?string
    {
        $path = $this->absolute($key);

        if (! is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        return $contents === false ? null : $contents;
    }

    public function exists(string $key): bool
    {
        return is_file($this->absolute($key));
    }

    public function delete(string $key): void
    {
        $path = $this->absolute($key);

        if (is_file($path)) {
            @unlink($path);
        }
    }

    public function deletePrefix(string $prefix): int
    {
        $base = $this->absolute(rtrim($prefix, '/'));

        if (! is_dir($base)) {
            return 0;
        }

        $deleted  = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } elseif (@unlink($item->getPathname())) {
                $deleted++;
            }
        }

        @rmdir($base);

        return $deleted;
    }

    public function size(string $key): ?int
    {
        $path = $this->absolute($key);

        if (! is_file($path)) {
            return null;
        }

        $size = @filesize($path);

        return $size === false ? null : $size;
    }

    public function url(string $key): string
    {
        return rtrim((string) Config::get('storage.local.url', ''), '/') . '/' . ltrim($key, '/');
    }

    public function signedUrl(string $key, ?int $ttl = null): string
    {
        $ttl     = $ttl ?? (int) Config::get('storage.signed_url_ttl', 900);
        $expires = time() + $ttl;

        $signature = self::sign($key, $expires);

        return rtrim((string) Config::get('app.url', ''), '/')
            . '/media?' . http_build_query(['key' => $key, 'expires' => $expires, 'signature' => $signature]);
    }

    /** HMAC over key+expiry, using the app's JWT secret as the signing key. */
    public static function sign(string $key, int $expires): string
    {
        return hash_hmac('sha256', $key . '|' . $expires, (string) Config::get('app.jwt.secret', ''));
    }

    public static function verifySignature(string $key, int $expires, string $signature): bool
    {
        if ($expires < time()) {
            return false;
        }

        return hash_equals(self::sign($key, $expires), $signature);
    }

    public function absolutePath(string $key): string
    {
        return $this->absolute($key);
    }

    /**
     * Resolve a storage key to a path, refusing anything that would escape the
     * storage root via traversal segments.
     */
    private function absolute(string $key): string
    {
        $key = str_replace('\\', '/', trim($key, '/'));

        if ($key === '' || str_contains($key, '..') || preg_match('/^[a-zA-Z]:/', $key) === 1) {
            throw new RuntimeException("Unsafe storage key: {$key}");
        }

        foreach (explode('/', $key) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new RuntimeException("Unsafe storage key: {$key}");
            }
        }

        return $this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $key);
    }

    private function ensureDirectory(string $directory): void
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Cannot create directory: {$directory}");
        }
    }
}
