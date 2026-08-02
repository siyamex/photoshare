<?php

declare(strict_types=1);

use App\Core\Database;

return [
    'up' => function (Database $db): void {
        $db->statement(
            "CREATE TABLE `oauth_accounts` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` BIGINT UNSIGNED NOT NULL,
                `provider` VARCHAR(32) NOT NULL,
                `provider_user_id` VARCHAR(191) NOT NULL,
                `email` VARCHAR(191) NULL DEFAULT NULL,
                `avatar_url` VARCHAR(500) NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL,
                `updated_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                -- One provider identity maps to exactly one local account.
                UNIQUE KEY `oauth_provider_user_unique` (`provider`, `provider_user_id`),
                KEY `oauth_accounts_user_id_idx` (`user_id`),
                CONSTRAINT `oauth_accounts_user_id_fk`
                    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        /*
         * Refresh tokens are stored as SHA-256 hashes, never in plaintext, so a
         * database leak cannot be replayed against the token endpoint.
         * `rotated_to` records the successor token, which lets us detect reuse
         * of an already-rotated token and revoke the whole family.
         */
        $db->statement(
            "CREATE TABLE `refresh_tokens` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` BIGINT UNSIGNED NOT NULL,
                `token_hash` CHAR(64) NOT NULL,
                `family_id` CHAR(36) NOT NULL,
                `rotated_to` CHAR(64) NULL DEFAULT NULL,
                `device_name` VARCHAR(120) NULL DEFAULT NULL,
                `ip` VARCHAR(45) NULL DEFAULT NULL,
                `user_agent` VARCHAR(512) NULL DEFAULT NULL,
                `expires_at` DATETIME NOT NULL,
                `revoked_at` DATETIME NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `refresh_tokens_hash_unique` (`token_hash`),
                KEY `refresh_tokens_user_id_idx` (`user_id`),
                KEY `refresh_tokens_family_idx` (`family_id`),
                KEY `refresh_tokens_expires_at_idx` (`expires_at`),
                CONSTRAINT `refresh_tokens_user_id_fk`
                    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->statement(
            "CREATE TABLE `password_resets` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `email` VARCHAR(191) NOT NULL,
                `token_hash` CHAR(64) NOT NULL,
                `expires_at` DATETIME NOT NULL,
                `used_at` DATETIME NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `password_resets_token_unique` (`token_hash`),
                KEY `password_resets_email_idx` (`email`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        // OAuth state/nonce, kept server-side so the callback can verify that
        // the round trip started here (CSRF defence for the OAuth flow).
        $db->statement(
            "CREATE TABLE `oauth_states` (
                `state` CHAR(64) NOT NULL,
                `nonce` CHAR(64) NOT NULL,
                `redirect_to` VARCHAR(255) NULL DEFAULT NULL,
                `ip` VARCHAR(45) NULL DEFAULT NULL,
                `expires_at` DATETIME NOT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`state`),
                KEY `oauth_states_expires_at_idx` (`expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->statement(
            "CREATE TABLE `login_logs` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
                `email` VARCHAR(191) NULL DEFAULT NULL,
                `method` ENUM('password','google','refresh','magic_link') NOT NULL DEFAULT 'password',
                `successful` TINYINT(1) NOT NULL DEFAULT 0,
                `reason` VARCHAR(120) NULL DEFAULT NULL,
                `ip` VARCHAR(45) NULL DEFAULT NULL,
                `user_agent` VARCHAR(512) NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `login_logs_user_id_idx` (`user_id`),
                -- Supports the 'recent failures for this address' rate-limit query.
                KEY `login_logs_ip_created_idx` (`ip`, `created_at`),
                KEY `login_logs_email_created_idx` (`email`, `created_at`),
                CONSTRAINT `login_logs_user_id_fk`
                    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        // Generic fixed-window counter, used by RateLimitMiddleware.
        $db->statement(
            "CREATE TABLE `rate_limits` (
                `bucket` VARCHAR(191) NOT NULL,
                `hits` INT UNSIGNED NOT NULL DEFAULT 0,
                `expires_at` DATETIME NOT NULL,
                PRIMARY KEY (`bucket`),
                KEY `rate_limits_expires_at_idx` (`expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    },

    'down' => function (Database $db): void {
        foreach (['rate_limits', 'login_logs', 'oauth_states', 'password_resets', 'refresh_tokens', 'oauth_accounts'] as $table) {
            $db->statement("DROP TABLE IF EXISTS `{$table}`");
        }
    },
];
