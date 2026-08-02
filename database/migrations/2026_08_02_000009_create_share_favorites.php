<?php

declare(strict_types=1);

use App\Core\Database;

return [
    'up' => function (Database $db): void {
        // Whether a share invites the client to pick favourites at all.
        $db->statement(
            "ALTER TABLE `shares`
             ADD COLUMN `allow_favorites` TINYINT(1) NOT NULL DEFAULT 1 AFTER `allow_download`"
        );

        /*
         * A client's picks on a share link.
         *
         * Visitors are anonymous — there is no account to hang this on — so
         * each browser gets a random `visitor_id` in a cookie. `visitor_name`
         * is optional and self-declared: it exists so a photographer can tell
         * two people apart on the same link, not as any kind of identity.
         */
        $db->statement(
            "CREATE TABLE `share_favorites` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `share_id` BIGINT UNSIGNED NOT NULL,
                `photo_id` BIGINT UNSIGNED NOT NULL,
                `visitor_id` CHAR(36) NOT NULL,
                `visitor_name` VARCHAR(80) NULL DEFAULT NULL,
                `note` VARCHAR(500) NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                -- One vote per photo per visitor; re-picking is a no-op.
                UNIQUE KEY `share_favorites_unique` (`share_id`, `photo_id`, `visitor_id`),
                KEY `share_favorites_share_idx` (`share_id`),
                KEY `share_favorites_photo_idx` (`photo_id`),
                KEY `share_favorites_visitor_idx` (`share_id`, `visitor_id`),
                CONSTRAINT `share_favorites_share_id_fk`
                    FOREIGN KEY (`share_id`) REFERENCES `shares` (`id`) ON DELETE CASCADE,
                CONSTRAINT `share_favorites_photo_id_fk`
                    FOREIGN KEY (`photo_id`) REFERENCES `photos` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    },

    'down' => function (Database $db): void {
        $db->statement('DROP TABLE IF EXISTS `share_favorites`');
        $db->statement('ALTER TABLE `shares` DROP COLUMN `allow_favorites`');
    },
];
