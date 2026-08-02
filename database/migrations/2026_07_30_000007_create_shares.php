<?php

declare(strict_types=1);

use App\Core\Database;

return [
    'up' => function (Database $db): void {
        /*
         * Public share links. A share deliberately bypasses the subject's
         * visibility — creating one is the owner's explicit act of publishing.
         * Access is the unguessable token, optionally hardened with a password
         * and an expiry. Revocation is a soft flag so the audit trail keeps
         * the row.
         */
        $db->statement(
            "CREATE TABLE `shares` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` BIGINT UNSIGNED NOT NULL,
                `token` VARCHAR(64) NOT NULL,
                `subject_type` ENUM('album','photo') NOT NULL,
                `subject_id` BIGINT UNSIGNED NOT NULL,
                `allow_download` TINYINT(1) NOT NULL DEFAULT 1,
                `password_hash` VARCHAR(255) NULL DEFAULT NULL,
                `expires_at` DATETIME NULL DEFAULT NULL,
                `views_count` INT UNSIGNED NOT NULL DEFAULT 0,
                `downloads_count` INT UNSIGNED NOT NULL DEFAULT 0,
                `last_viewed_at` DATETIME NULL DEFAULT NULL,
                `revoked_at` DATETIME NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL,
                `updated_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `shares_token_unique` (`token`),
                KEY `shares_user_idx` (`user_id`),
                KEY `shares_subject_idx` (`subject_type`, `subject_id`),
                CONSTRAINT `shares_user_id_fk`
                    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    },

    'down' => function (Database $db): void {
        $db->statement('DROP TABLE IF EXISTS `shares`');
    },
];
