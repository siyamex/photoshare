<?php

declare(strict_types=1);

use App\Core\Database;

return [
    'up' => function (Database $db): void {
        /*
         * Database-backed queue. The worker claims work with
         * SELECT ... FOR UPDATE SKIP LOCKED, so several workers can share this
         * table without ever handing the same job to two of them.
         *
         * SKIP LOCKED requires MariaDB 10.6+. Worker::claim() detects support at
         * runtime and falls back to an optimistic UPDATE...WHERE reserved_at IS
         * NULL on older servers (this box runs 10.4).
         */
        $db->statement(
            "CREATE TABLE `jobs` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `queue` VARCHAR(32) NOT NULL DEFAULT 'default',
                `job` VARCHAR(191) NOT NULL,
                `payload` LONGTEXT NOT NULL,
                `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                `reserved_at` DATETIME NULL DEFAULT NULL,
                `available_at` DATETIME NOT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                -- The claim query: ready jobs on this queue, oldest first.
                KEY `jobs_queue_reserved_available_idx` (`queue`, `reserved_at`, `available_at`),
                KEY `jobs_reserved_at_idx` (`reserved_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->statement(
            "CREATE TABLE `failed_jobs` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `queue` VARCHAR(32) NOT NULL,
                `job` VARCHAR(191) NOT NULL,
                `payload` LONGTEXT NOT NULL,
                `exception` LONGTEXT NULL DEFAULT NULL,
                `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                `failed_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `failed_jobs_failed_at_idx` (`failed_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    },

    'down' => function (Database $db): void {
        $db->statement('DROP TABLE IF EXISTS `failed_jobs`');
        $db->statement('DROP TABLE IF EXISTS `jobs`');
    },
];
