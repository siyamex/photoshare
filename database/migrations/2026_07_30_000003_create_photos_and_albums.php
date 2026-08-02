<?php

declare(strict_types=1);

use App\Core\Database;

return [
    'up' => function (Database $db): void {
        $db->statement(
            "CREATE TABLE `albums` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` BIGINT UNSIGNED NOT NULL,
                `title` VARCHAR(191) NOT NULL,
                `slug` VARCHAR(191) NOT NULL,
                `description` TEXT NULL DEFAULT NULL,
                `visibility` ENUM('private','public','password','shared','collaborative','hidden')
                    NOT NULL DEFAULT 'private',
                `password_hash` VARCHAR(255) NULL DEFAULT NULL,
                `cover_photo_id` BIGINT UNSIGNED NULL DEFAULT NULL,
                `photos_count` INT UNSIGNED NOT NULL DEFAULT 0,
                `allow_downloads` TINYINT(1) NOT NULL DEFAULT 1,
                `allow_comments` TINYINT(1) NOT NULL DEFAULT 1,
                `position` INT UNSIGNED NOT NULL DEFAULT 0,
                `created_at` DATETIME NOT NULL,
                `updated_at` DATETIME NOT NULL,
                `deleted_at` DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                -- Slugs are unique per owner, so two photographers can both
                -- have a 'wedding' album.
                UNIQUE KEY `albums_user_slug_unique` (`user_id`, `slug`),
                KEY `albums_visibility_idx` (`visibility`),
                KEY `albums_deleted_at_idx` (`deleted_at`),
                CONSTRAINT `albums_user_id_fk`
                    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        /*
         * One row per uploaded item. EXIF fields that users filter on are
         * promoted to real columns because MariaDB 10.4 stores JSON as LONGTEXT
         * and cannot index into it; the untouched full EXIF blob is kept in
         * `exif_raw` for the detail panel.
         */
        $db->statement(
            "CREATE TABLE `photos` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` BIGINT UNSIGNED NOT NULL,
                `public_id` CHAR(36) NOT NULL,

                `original_filename` VARCHAR(255) NOT NULL,
                `storage_key` VARCHAR(500) NOT NULL,
                `kind` ENUM('image','raw','video') NOT NULL DEFAULT 'image',
                `format` VARCHAR(16) NOT NULL,
                `mime` VARCHAR(120) NOT NULL,
                `size_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `checksum_sha256` CHAR(64) NOT NULL,

                `width` INT UNSIGNED NULL DEFAULT NULL,
                `height` INT UNSIGNED NULL DEFAULT NULL,
                `orientation` TINYINT UNSIGNED NULL DEFAULT NULL,
                `duration_seconds` DECIMAL(10,3) NULL DEFAULT NULL,
                `dominant_color` CHAR(7) NULL DEFAULT NULL,

                `status` ENUM('pending','processing','ready','failed') NOT NULL DEFAULT 'pending',
                `processing_error` TEXT NULL DEFAULT NULL,
                `processed_at` DATETIME NULL DEFAULT NULL,

                `taken_at` DATETIME NULL DEFAULT NULL,
                `camera_make` VARCHAR(64) NULL DEFAULT NULL,
                `camera_model` VARCHAR(96) NULL DEFAULT NULL,
                `lens_model` VARCHAR(128) NULL DEFAULT NULL,
                `iso` INT UNSIGNED NULL DEFAULT NULL,
                `exposure_time` VARCHAR(24) NULL DEFAULT NULL,
                `f_number` DECIMAL(5,2) NULL DEFAULT NULL,
                `focal_length` DECIMAL(7,2) NULL DEFAULT NULL,
                `flash` VARCHAR(64) NULL DEFAULT NULL,
                `white_balance` VARCHAR(32) NULL DEFAULT NULL,
                `exif_raw` LONGTEXT NULL DEFAULT NULL,

                `gps_latitude` DECIMAL(10,7) NULL DEFAULT NULL,
                `gps_longitude` DECIMAL(10,7) NULL DEFAULT NULL,
                `gps_altitude` DECIMAL(8,2) NULL DEFAULT NULL,
                `location_name` VARCHAR(191) NULL DEFAULT NULL,

                `title` VARCHAR(191) NULL DEFAULT NULL,
                `caption` TEXT NULL DEFAULT NULL,
                `is_favorite` TINYINT(1) NOT NULL DEFAULT 0,
                `is_hidden` TINYINT(1) NOT NULL DEFAULT 0,
                `views_count` INT UNSIGNED NOT NULL DEFAULT 0,
                `downloads_count` INT UNSIGNED NOT NULL DEFAULT 0,

                `created_at` DATETIME NOT NULL,
                `updated_at` DATETIME NOT NULL,
                -- Soft delete drives the 30-day recycle bin.
                `deleted_at` DATETIME NULL DEFAULT NULL,

                PRIMARY KEY (`id`),
                UNIQUE KEY `photos_public_id_unique` (`public_id`),
                -- Duplicate detection: the same bytes may exist once per owner.
                UNIQUE KEY `photos_user_checksum_unique` (`user_id`, `checksum_sha256`),
                -- The main library query: owner's photos newest-first, excluding trash.
                KEY `photos_user_deleted_taken_idx` (`user_id`, `deleted_at`, `taken_at`),
                KEY `photos_user_created_idx` (`user_id`, `created_at`),
                KEY `photos_status_idx` (`status`),
                KEY `photos_kind_idx` (`kind`),
                KEY `photos_favorite_idx` (`user_id`, `is_favorite`),
                KEY `photos_camera_idx` (`camera_model`),
                KEY `photos_gps_idx` (`gps_latitude`, `gps_longitude`),
                KEY `photos_deleted_at_idx` (`deleted_at`),
                CONSTRAINT `photos_user_id_fk`
                    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        // Free-text search over the fields a user would actually type.
        $db->statement(
            'ALTER TABLE `photos`
             ADD FULLTEXT KEY `photos_search_ft` (`title`, `caption`, `original_filename`, `location_name`)'
        );

        $db->statement(
            "ALTER TABLE `albums`
             ADD CONSTRAINT `albums_cover_photo_id_fk`
                 FOREIGN KEY (`cover_photo_id`) REFERENCES `photos` (`id`) ON DELETE SET NULL"
        );

        /*
         * Generated renditions. One row per (photo, name, format) so the
         * frontend can build a <picture> element with AVIF/WebP/JPEG fallbacks.
         */
        $db->statement(
            "CREATE TABLE `photo_derivatives` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `photo_id` BIGINT UNSIGNED NOT NULL,
                `name` VARCHAR(24) NOT NULL,
                `format` VARCHAR(8) NOT NULL,
                `storage_key` VARCHAR(500) NOT NULL,
                `width` INT UNSIGNED NOT NULL,
                `height` INT UNSIGNED NOT NULL,
                `size_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `photo_derivatives_unique` (`photo_id`, `name`, `format`),
                CONSTRAINT `photo_derivatives_photo_id_fk`
                    FOREIGN KEY (`photo_id`) REFERENCES `photos` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->statement(
            "CREATE TABLE `album_photos` (
                `album_id` BIGINT UNSIGNED NOT NULL,
                `photo_id` BIGINT UNSIGNED NOT NULL,
                `position` INT UNSIGNED NOT NULL DEFAULT 0,
                `added_by` BIGINT UNSIGNED NULL DEFAULT NULL,
                `added_at` DATETIME NOT NULL,
                PRIMARY KEY (`album_id`, `photo_id`),
                KEY `album_photos_photo_id_idx` (`photo_id`),
                KEY `album_photos_position_idx` (`album_id`, `position`),
                CONSTRAINT `album_photos_album_id_fk`
                    FOREIGN KEY (`album_id`) REFERENCES `albums` (`id`) ON DELETE CASCADE,
                CONSTRAINT `album_photos_photo_id_fk`
                    FOREIGN KEY (`photo_id`) REFERENCES `photos` (`id`) ON DELETE CASCADE,
                CONSTRAINT `album_photos_added_by_fk`
                    FOREIGN KEY (`added_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    },

    'down' => function (Database $db): void {
        $db->statement('ALTER TABLE `albums` DROP FOREIGN KEY `albums_cover_photo_id_fk`');

        foreach (['album_photos', 'photo_derivatives', 'photos', 'albums'] as $table) {
            $db->statement("DROP TABLE IF EXISTS `{$table}`");
        }
    },
];
