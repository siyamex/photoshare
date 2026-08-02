<?php

declare(strict_types=1);

use App\Core\Database;

return [
    'up' => function (Database $db): void {
        /*
         * Runtime configuration editable from the admin panel: Google SSO,
         * DigitalOcean Spaces, SMTP. Values are JSON-encoded; secrets are
         * AES-256-GCM encrypted (see App\Support\Crypto) so a database dump
         * alone does not leak API keys. .env remains the fallback for
         * anything unset here.
         */
        $db->statement(
            "CREATE TABLE `settings` (
                `name` VARCHAR(96) NOT NULL,
                `value` LONGTEXT NULL DEFAULT NULL,
                `is_secret` TINYINT(1) NOT NULL DEFAULT 0,
                `updated_by` BIGINT UNSIGNED NULL DEFAULT NULL,
                `updated_at` DATETIME NOT NULL,
                PRIMARY KEY (`name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    },

    'down' => function (Database $db): void {
        $db->statement('DROP TABLE IF EXISTS `settings`');
    },
];
