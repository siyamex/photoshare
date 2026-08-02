<?php

declare(strict_types=1);

use App\Core\Database;

return [
    'up' => function (Database $db): void {
        $db->statement(
            "CREATE TABLE `audit_logs` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
                `action` VARCHAR(64) NOT NULL,
                `subject_type` VARCHAR(32) NULL DEFAULT NULL,
                `subject_id` BIGINT UNSIGNED NULL DEFAULT NULL,
                `meta` LONGTEXT NULL DEFAULT NULL,
                `ip` VARCHAR(45) NULL DEFAULT NULL,
                `user_agent` VARCHAR(512) NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `audit_logs_user_created_idx` (`user_id`, `created_at`),
                KEY `audit_logs_action_idx` (`action`),
                KEY `audit_logs_subject_idx` (`subject_type`, `subject_id`),
                CONSTRAINT `audit_logs_user_id_fk`
                    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        // Daily rollup so the admin dashboard never has to SUM the photos table.
        $db->statement(
            "CREATE TABLE `storage_usage` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` BIGINT UNSIGNED NOT NULL,
                `day` DATE NOT NULL,
                `bytes_added` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `bytes_removed` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `uploads_count` INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `storage_usage_user_day_unique` (`user_id`, `day`),
                CONSTRAINT `storage_usage_user_id_fk`
                    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->statement(
            "CREATE TABLE `notifications` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` BIGINT UNSIGNED NOT NULL,
                `type` VARCHAR(48) NOT NULL,
                `title` VARCHAR(191) NOT NULL,
                `body` VARCHAR(500) NULL DEFAULT NULL,
                `data` LONGTEXT NULL DEFAULT NULL,
                `read_at` DATETIME NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                -- Unread-first badge query.
                KEY `notifications_user_read_idx` (`user_id`, `read_at`, `created_at`),
                CONSTRAINT `notifications_user_id_fk`
                    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    },

    'down' => function (Database $db): void {
        foreach (['notifications', 'storage_usage', 'audit_logs'] as $table) {
            $db->statement("DROP TABLE IF EXISTS `{$table}`");
        }
    },
];
