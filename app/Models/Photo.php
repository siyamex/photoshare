<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use App\Services\StorageFactory;

final class Photo
{
    public static function find(int $id): ?array
    {
        return Database::instance()->selectOne('SELECT * FROM photos WHERE id = :id', ['id' => $id]);
    }

    public static function findByPublicId(string $publicId): ?array
    {
        return Database::instance()->selectOne(
            'SELECT * FROM photos WHERE public_id = :public_id',
            ['public_id' => $publicId],
        );
    }

    /** Duplicate detection: same bytes, same owner. */
    public static function findByChecksum(int $userId, string $checksum): ?array
    {
        return Database::instance()->selectOne(
            'SELECT * FROM photos WHERE user_id = :user_id AND checksum_sha256 = :checksum',
            ['user_id' => $userId, 'checksum' => $checksum],
        );
    }

    public static function create(array $attributes): int
    {
        $now = gmdate('Y-m-d H:i:s');

        return Database::instance()->insert('photos', $attributes + [
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public static function update(int $id, array $attributes): void
    {
        Database::instance()->update('photos', $attributes + ['updated_at' => gmdate('Y-m-d H:i:s')], ['id' => $id]);
    }

    public static function markFailed(int $id, string $reason): void
    {
        self::update($id, [
            'status'           => 'failed',
            'processing_error' => mb_substr($reason, 0, 2000),
        ]);
    }

    /** @return list<array<string,mixed>> */
    public static function derivatives(int $photoId): array
    {
        return Database::instance()->select(
            'SELECT * FROM photo_derivatives WHERE photo_id = :photo_id ORDER BY width ASC',
            ['photo_id' => $photoId],
        );
    }

    /** @param list<int> $photoIds @return array<int, list<array<string,mixed>>> */
    public static function derivativesFor(array $photoIds): array
    {
        if ($photoIds === []) {
            return [];
        }

        // Build a placeholder list; ids are already cast to int by the caller.
        $placeholders = [];
        $bindings     = [];

        foreach (array_values($photoIds) as $index => $id) {
            $placeholders[]        = ':id' . $index;
            $bindings['id' . $index] = (int) $id;
        }

        $rows = Database::instance()->select(
            'SELECT * FROM photo_derivatives WHERE photo_id IN (' . implode(', ', $placeholders) . ')',
            $bindings,
        );

        $grouped = [];

        foreach ($rows as $row) {
            $grouped[(int) $row['photo_id']][] = $row;
        }

        return $grouped;
    }

    public static function addDerivative(int $photoId, array $attributes): void
    {
        Database::instance()->statement(
            'INSERT INTO photo_derivatives (photo_id, name, format, storage_key, width, height, size_bytes, created_at)
             VALUES (:photo_id, :name, :format, :storage_key, :width, :height, :size_bytes, :created_at)
             ON DUPLICATE KEY UPDATE
                storage_key = VALUES(storage_key),
                width = VALUES(width),
                height = VALUES(height),
                size_bytes = VALUES(size_bytes)',
            [
                'photo_id'    => $photoId,
                'name'        => $attributes['name'],
                'format'      => $attributes['format'],
                'storage_key' => $attributes['storage_key'],
                'width'       => (int) $attributes['width'],
                'height'      => (int) $attributes['height'],
                'size_bytes'  => (int) $attributes['size_bytes'],
                'created_at'  => gmdate('Y-m-d H:i:s'),
            ],
        );
    }

    /**
     * Shape a row for the API. Derivative URLs are public and permanent;
     * the original is only ever handed out as a short-lived signed URL.
     *
     * @param list<array<string,mixed>> $derivatives
     */
    public static function toPublicArray(array $photo, array $derivatives = [], bool $includeExif = false): array
    {
        $storage = StorageFactory::make();
        $sources = [];

        foreach ($derivatives as $derivative) {
            $sources[(string) $derivative['name']][(string) $derivative['format']] = [
                'url'    => $storage->url((string) $derivative['storage_key']),
                'width'  => (int) $derivative['width'],
                'height' => (int) $derivative['height'],
                'bytes'  => (int) $derivative['size_bytes'],
            ];
        }

        $payload = [
            'id'          => (int) $photo['id'],
            'public_id'   => $photo['public_id'],
            'filename'    => $photo['original_filename'],
            'kind'        => $photo['kind'],
            'format'      => $photo['format'],
            'mime'        => $photo['mime'],
            'status'      => $photo['status'],
            'bytes'       => (int) $photo['size_bytes'],
            'width'       => $photo['width'] === null ? null : (int) $photo['width'],
            'height'      => $photo['height'] === null ? null : (int) $photo['height'],
            'aspect'      => self::aspect($photo),
            'duration'    => $photo['duration_seconds'] === null ? null : (float) $photo['duration_seconds'],
            'color'       => $photo['dominant_color'],
            'title'       => $photo['title'],
            'caption'     => $photo['caption'],
            'favorite'    => (bool) $photo['is_favorite'],
            'taken_at'    => $photo['taken_at'],
            'created_at'  => $photo['created_at'],
            'deleted_at'  => $photo['deleted_at'],
            'sources'     => $sources,
            'camera'      => [
                'make'  => $photo['camera_make'],
                'model' => $photo['camera_model'],
                'lens'  => $photo['lens_model'],
            ],
            'exposure'    => [
                'iso'           => $photo['iso'] === null ? null : (int) $photo['iso'],
                'shutter'       => $photo['exposure_time'],
                'aperture'      => $photo['f_number'] === null ? null : (float) $photo['f_number'],
                'focal_length'  => $photo['focal_length'] === null ? null : (float) $photo['focal_length'],
                'flash'         => $photo['flash'],
                'white_balance' => $photo['white_balance'],
            ],
            'location'    => $photo['gps_latitude'] === null ? null : [
                'lat'      => (float) $photo['gps_latitude'],
                'lng'      => (float) $photo['gps_longitude'],
                'altitude' => $photo['gps_altitude'] === null ? null : (float) $photo['gps_altitude'],
                'name'     => $photo['location_name'],
            ],
        ];

        if ($includeExif && $photo['exif_raw'] !== null) {
            $decoded            = json_decode((string) $photo['exif_raw'], true);
            $payload['exif']    = is_array($decoded) ? $decoded : [];
        }

        if ($photo['status'] === 'failed') {
            $payload['error'] = $photo['processing_error'];
        }

        return $payload;
    }

    private static function aspect(array $photo): ?float
    {
        $width  = (int) ($photo['width'] ?? 0);
        $height = (int) ($photo['height'] ?? 0);

        return $width > 0 && $height > 0 ? round($width / $height, 4) : null;
    }

    /** Hard-delete the row and every stored object belonging to it. */
    public static function purge(int $photoId): void
    {
        $db    = Database::instance();
        $photo = self::find($photoId);

        if ($photo === null) {
            return;
        }

        $storage = StorageFactory::make();

        foreach (self::derivatives($photoId) as $derivative) {
            $storage->delete((string) $derivative['storage_key']);
        }

        $storage->delete((string) $photo['storage_key']);

        // Derivatives cascade via the foreign key.
        $db->delete('photos', ['id' => $photoId]);

        User::addStorageUsed((int) $photo['user_id'], -(int) $photo['size_bytes']);
    }
}
