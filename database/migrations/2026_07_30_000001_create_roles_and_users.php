<?php

declare(strict_types=1);

use App\Core\Database;

return [
    'up' => function (Database $db): void {
        $db->statement(
            "CREATE TABLE `roles` (
                `id` TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `slug` VARCHAR(32) NOT NULL,
                `name` VARCHAR(64) NOT NULL,
                -- Higher level outranks lower; used for 'can this user act on that one'.
                `level` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `roles_slug_unique` (`slug`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $now   = gmdate('Y-m-d H:i:s');
        $roles = [
            ['super_admin',  'Super Admin',  100],
            ['admin',        'Admin',         80],
            ['photographer', 'Photographer',  60],
            ['business',     'Business',      50],
            ['customer',     'Customer',      30],
            ['guest',        'Guest',         10],
        ];

        foreach ($roles as [$slug, $name, $level]) {
            $db->insert('roles', [
                'slug'       => $slug,
                'name'       => $name,
                'level'      => $level,
                'created_at' => $now,
            ]);
        }

        $db->statement(
            "CREATE TABLE `permissions` (
                `id` SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `slug` VARCHAR(64) NOT NULL,
                `name` VARCHAR(128) NOT NULL,
                `group_name` VARCHAR(32) NOT NULL DEFAULT 'general',
                PRIMARY KEY (`id`),
                UNIQUE KEY `permissions_slug_unique` (`slug`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $permissions = [
            ['photo.upload',    'Upload photos',          'photos'],
            ['photo.delete',    'Delete photos',          'photos'],
            ['photo.download',  'Download originals',     'photos'],
            ['album.create',    'Create albums',          'albums'],
            ['album.share',     'Share albums',           'albums'],
            ['user.manage',     'Manage users',           'admin'],
            ['role.assign',     'Assign roles',           'admin'],
            ['quota.manage',    'Manage storage quotas',  'admin'],
            ['audit.view',      'View audit logs',        'admin'],
            ['system.manage',   'Manage system settings', 'admin'],
        ];

        foreach ($permissions as [$slug, $name, $group]) {
            $db->insert('permissions', ['slug' => $slug, 'name' => $name, 'group_name' => $group]);
        }

        $db->statement(
            "CREATE TABLE `role_permissions` (
                `role_id` TINYINT UNSIGNED NOT NULL,
                `permission_id` SMALLINT UNSIGNED NOT NULL,
                PRIMARY KEY (`role_id`, `permission_id`),
                KEY `role_permissions_permission_id_idx` (`permission_id`),
                CONSTRAINT `role_permissions_role_id_fk`
                    FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE,
                CONSTRAINT `role_permissions_permission_id_fk`
                    FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        // Grants per role. super_admin is handled in code as an implicit
        // wildcard so new permissions never need a backfill migration.
        $grants = [
            'admin'        => ['photo.upload', 'photo.delete', 'photo.download', 'album.create', 'album.share', 'user.manage', 'quota.manage', 'audit.view'],
            'photographer' => ['photo.upload', 'photo.delete', 'photo.download', 'album.create', 'album.share'],
            'business'     => ['photo.upload', 'photo.delete', 'photo.download', 'album.create', 'album.share'],
            'customer'     => ['photo.download'],
            'guest'        => [],
        ];

        foreach ($grants as $roleSlug => $slugs) {
            foreach ($slugs as $permissionSlug) {
                $db->statement(
                    'INSERT INTO role_permissions (role_id, permission_id)
                     SELECT r.id, p.id FROM roles r, permissions p
                     WHERE r.slug = :role AND p.slug = :permission',
                    ['role' => $roleSlug, 'permission' => $permissionSlug],
                );
            }
        }

        $db->statement(
            "CREATE TABLE `users` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `name` VARCHAR(120) NOT NULL,
                `email` VARCHAR(191) NOT NULL,
                -- NULL for accounts that only ever sign in through Google.
                `password_hash` VARCHAR(255) NULL DEFAULT NULL,
                `role_id` TINYINT UNSIGNED NOT NULL,
                `status` ENUM('pending','active','suspended','deleted') NOT NULL DEFAULT 'pending',
                `email_verified_at` DATETIME NULL DEFAULT NULL,
                `avatar_path` VARCHAR(255) NULL DEFAULT NULL,
                `bio` VARCHAR(500) NULL DEFAULT NULL,
                `website` VARCHAR(255) NULL DEFAULT NULL,
                `social_links` LONGTEXT NULL DEFAULT NULL,
                -- 0 means 'inherit the role default from config/storage.php'.
                `storage_quota` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `storage_used` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `max_upload_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `locale` VARCHAR(8) NOT NULL DEFAULT 'en',
                `theme` ENUM('system','light','dark') NOT NULL DEFAULT 'system',
                `two_factor_secret` VARCHAR(255) NULL DEFAULT NULL,
                `two_factor_confirmed_at` DATETIME NULL DEFAULT NULL,
                `last_login_at` DATETIME NULL DEFAULT NULL,
                `last_login_ip` VARCHAR(45) NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL,
                `updated_at` DATETIME NOT NULL,
                `deleted_at` DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `users_email_unique` (`email`),
                KEY `users_role_id_idx` (`role_id`),
                KEY `users_status_idx` (`status`),
                KEY `users_deleted_at_idx` (`deleted_at`),
                CONSTRAINT `users_role_id_fk`
                    FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    },

    'down' => function (Database $db): void {
        $db->statement('DROP TABLE IF EXISTS `users`');
        $db->statement('DROP TABLE IF EXISTS `role_permissions`');
        $db->statement('DROP TABLE IF EXISTS `permissions`');
        $db->statement('DROP TABLE IF EXISTS `roles`');
    },
];
