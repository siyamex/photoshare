<?php

declare(strict_types=1);

namespace App\Services;

interface Storage
{
    /** Write raw bytes. `$public` selects a world-readable ACL where supported. */
    public function put(string $key, string $contents, string $mime, bool $public = false): void;

    /** Stream a local file up, so large originals never sit in PHP memory. */
    public function putFile(string $key, string $localPath, string $mime, bool $public = false): void;

    /** Download to a local path. Returns false when the object is missing. */
    public function getToFile(string $key, string $localPath): bool;

    public function get(string $key): ?string;

    public function exists(string $key): bool;

    public function delete(string $key): void;

    /** Delete every object under a prefix; used when a user is purged. */
    public function deletePrefix(string $prefix): int;

    public function size(string $key): ?int;

    /** Permanent URL for public objects. */
    public function url(string $key): string;

    /** Time-limited URL for private objects such as originals. */
    public function signedUrl(string $key, ?int $ttl = null): string;
}
