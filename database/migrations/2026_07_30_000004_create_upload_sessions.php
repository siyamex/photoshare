<?php

declare(strict_types=1);

use App\Core\Database;

return [
    'up' => function (Database $db): void {
        /*
         * A resumable upload. The client asks to /uploads/init, PUTs chunks in
         * any order, then calls /uploads/complete. `client_checksum` lets us
         * short-circuit an upload whose bytes we already hold for this user.
         */
        $db->statement(
            "CREATE TABLE `upload_sessions` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `upload_id` CHAR(36) NOT NULL,
                `user_id` BIGINT UNSIGNED NOT NULL,
                `filename` VARCHAR(255) NOT NULL,
                `client_mime` VARCHAR(120) NULL DEFAULT NULL,
                `size_bytes` BIGINT UNSIGNED NOT NULL,
                `chunk_size` INT UNSIGNED NOT NULL,
                `total_chunks` INT UNSIGNED NOT NULL,
                `received_chunks` INT UNSIGNED NOT NULL DEFAULT 0,
                `received_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `client_checksum` CHAR(64) NULL DEFAULT NULL,
                `album_id` BIGINT UNSIGNED NULL DEFAULT NULL,
                `status` ENUM('pending','uploading','assembling','completed','failed','expired')
                    NOT NULL DEFAULT 'pending',
                `error` VARCHAR(500) NULL DEFAULT NULL,
                `photo_id` BIGINT UNSIGNED NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL,
                `updated_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `upload_sessions_upload_id_unique` (`upload_id`),
                KEY `upload_sessions_user_status_idx` (`user_id`, `status`),
                -- Drives the stale-session garbage collector.
                KEY `upload_sessions_status_updated_idx` (`status`, `updated_at`),
                CONSTRAINT `upload_sessions_user_id_fk`
                    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
                CONSTRAINT `upload_sessions_album_id_fk`
                    FOREIGN KEY (`album_id`) REFERENCES `albums` (`id`) ON DELETE SET NULL,
                CONSTRAINT `upload_sessions_photo_id_fk`
                    FOREIGN KEY (`photo_id`) REFERENCES `photos` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        // One row per received chunk. The composite PK makes a re-PUT of the
        // same index idempotent, which is what makes retries safe.
        $db->statement(
            "CREATE TABLE `upload_chunks` (
                `upload_session_id` BIGINT UNSIGNED NOT NULL,
                `chunk_index` INT UNSIGNED NOT NULL,
                `size_bytes` INT UNSIGNED NOT NULL,
                `checksum_sha256` CHAR(64) NULL DEFAULT NULL,
                `received_at` DATETIME NOT NULL,
                PRIMARY KEY (`upload_session_id`, `chunk_index`),
                CONSTRAINT `upload_chunks_session_id_fk`
                    FOREIGN KEY (`upload_session_id`) REFERENCES `upload_sessions` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    },

    'down' => function (Database $db): void {
        $db->statement('DROP TABLE IF EXISTS `upload_chunks`');
        $db->statement('DROP TABLE IF EXISTS `upload_sessions`');
    },
];
