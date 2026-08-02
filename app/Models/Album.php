<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use App\Services\StorageFactory;

final class Album
{
    public static function find(int $id): ?array
    {
        return Database::instance()->selectOne('SELECT * FROM albums WHERE id = :id', ['id' => $id]);
    }

    public static function findBySlug(int $userId, string $slug): ?array
    {
        return Database::instance()->selectOne(
            'SELECT * FROM albums WHERE user_id = :user_id AND slug = :slug AND deleted_at IS NULL',
            ['user_id' => $userId, 'slug' => $slug],
        );
    }

    /** @return list<array<string,mixed>> */
    public static function forUser(int $userId): array
    {
        return Database::instance()->select(
            'SELECT a.*, p.public_id AS cover_public_id
             FROM albums a
             LEFT JOIN photos p ON p.id = a.cover_photo_id AND p.deleted_at IS NULL
             WHERE a.user_id = :user_id AND a.deleted_at IS NULL
             ORDER BY a.position ASC, a.created_at DESC',
            ['user_id' => $userId],
        );
    }

    /**
     * Unique per-owner slug. Appends -2, -3, ... on collision rather than
     * failing, which is what a user expects from "New album" twice.
     */
    public static function uniqueSlug(int $userId, string $title, ?int $ignoreId = null): string
    {
        $base = self::slugify($title);
        $slug = $base;
        $suffix = 2;

        while (true) {
            $row = Database::instance()->selectOne(
                'SELECT id FROM albums WHERE user_id = :user_id AND slug = :slug',
                ['user_id' => $userId, 'slug' => $slug],
            );

            if ($row === null || ($ignoreId !== null && (int) $row['id'] === $ignoreId)) {
                return $slug;
            }

            $slug = $base . '-' . $suffix;
            $suffix++;
        }
    }

    public static function slugify(string $value): string
    {
        // Transliterate where intl is available so "Malé" becomes "male".
        if (function_exists('transliterator_transliterate')) {
            $transliterated = @transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $value);

            if (is_string($transliterated)) {
                $value = $transliterated;
            }
        }

        $slug = strtolower(trim($value));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? $slug;
        $slug = trim($slug, '-');

        return $slug === '' ? 'album' : mb_substr($slug, 0, 100);
    }

    public static function recountPhotos(int $albumId): void
    {
        Database::instance()->statement(
            'UPDATE albums SET photos_count = (
                SELECT COUNT(*) FROM album_photos ap
                INNER JOIN photos p ON p.id = ap.photo_id
                WHERE ap.album_id = :album_id AND p.deleted_at IS NULL
             ) WHERE id = :id',
            ['album_id' => $albumId, 'id' => $albumId],
        );
    }

    /** Cover thumbnail URL, falling back to the album's newest photo. */
    public static function coverUrl(array $album): ?string
    {
        $db = Database::instance();

        $key = $db->scalar(
            'SELECT d.storage_key
             FROM photo_derivatives d
             WHERE d.photo_id = :photo_id AND d.name = :name AND d.format = :format',
            ['photo_id' => (int) ($album['cover_photo_id'] ?? 0), 'name' => 'thumb', 'format' => 'webp'],
        );

        if ($key === null) {
            $key = $db->scalar(
                "SELECT d.storage_key
                 FROM album_photos ap
                 INNER JOIN photos p ON p.id = ap.photo_id AND p.deleted_at IS NULL AND p.status = 'ready'
                 INNER JOIN photo_derivatives d ON d.photo_id = p.id AND d.name = 'thumb' AND d.format = 'webp'
                 WHERE ap.album_id = :album_id
                 ORDER BY ap.position ASC, p.id DESC
                 LIMIT 1",
                ['album_id' => (int) $album['id']],
            );
        }

        return $key === null ? null : StorageFactory::make()->url((string) $key);
    }

    public static function toPublicArray(array $album): array
    {
        return [
            'id'              => (int) $album['id'],
            'title'           => $album['title'],
            'slug'            => $album['slug'],
            'description'     => $album['description'],
            'visibility'      => $album['visibility'],
            'password_set'    => ($album['password_hash'] ?? null) !== null,
            'photos_count'    => (int) $album['photos_count'],
            'allow_downloads' => (bool) $album['allow_downloads'],
            'allow_comments'  => (bool) $album['allow_comments'],
            'cover_url'       => self::coverUrl($album),
            'created_at'      => $album['created_at'],
            'updated_at'      => $album['updated_at'],
        ];
    }
}
