<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Config;
use App\Core\Database;

final class User
{
    private const PUBLIC_COLUMNS = 'u.id, u.name, u.email, u.password_hash, u.role_id, u.status,
        u.email_verified_at, u.avatar_path, u.bio, u.website, u.storage_quota, u.storage_used,
        u.max_upload_bytes, u.locale, u.theme, u.two_factor_confirmed_at, u.last_login_at,
        u.created_at, u.updated_at, u.deleted_at';

    public static function find(int $id): ?array
    {
        return Database::instance()->selectOne(
            'SELECT ' . self::PUBLIC_COLUMNS . ', r.slug AS role, r.level AS role_level
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id
             WHERE u.id = :id AND u.deleted_at IS NULL',
            ['id' => $id],
        );
    }

    public static function findByEmail(string $email): ?array
    {
        return Database::instance()->selectOne(
            'SELECT ' . self::PUBLIC_COLUMNS . ', r.slug AS role, r.level AS role_level
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id
             WHERE u.email = :email AND u.deleted_at IS NULL',
            ['email' => strtolower($email)],
        );
    }

    public static function create(array $attributes): int
    {
        $now  = gmdate('Y-m-d H:i:s');
        $role = $attributes['role'] ?? 'photographer';

        $roleRow = Database::instance()->selectOne('SELECT id FROM roles WHERE slug = :slug', ['slug' => $role]);

        if ($roleRow === null) {
            throw new \RuntimeException("Unknown role '{$role}'.");
        }

        return Database::instance()->insert('users', [
            'name'              => $attributes['name'],
            'email'             => strtolower((string) $attributes['email']),
            'password_hash'     => $attributes['password_hash'] ?? null,
            'role_id'           => (int) $roleRow['id'],
            'status'            => $attributes['status'] ?? 'active',
            'email_verified_at' => $attributes['email_verified_at'] ?? null,
            'avatar_path'       => $attributes['avatar_path'] ?? null,
            /*
             * 0 means "inherit the role default" (see quotaBytes()). Storing
             * the config value here instead would snapshot it at signup, so
             * changing a role's default would never reach existing accounts —
             * which is not what a "default" means.
             */
            'storage_quota'     => (int) ($attributes['storage_quota'] ?? 0),
            'locale'            => $attributes['locale'] ?? 'en',
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);
    }

    public static function touchLogin(int $id, string $ip): void
    {
        Database::instance()->update('users', [
            'last_login_at' => gmdate('Y-m-d H:i:s'),
            'last_login_ip' => $ip,
            'updated_at'    => gmdate('Y-m-d H:i:s'),
        ], ['id' => $id]);
    }

    public static function updatePasswordHash(int $id, string $hash): void
    {
        Database::instance()->update('users', [
            'password_hash' => $hash,
            'updated_at'    => gmdate('Y-m-d H:i:s'),
        ], ['id' => $id]);
    }

    /** Effective quota in bytes; 0 means unlimited. */
    public static function quotaBytes(array $user): int
    {
        $explicit = (int) ($user['storage_quota'] ?? 0);

        if ($explicit > 0) {
            return $explicit;
        }

        return (int) Config::get('storage.quotas.' . ($user['role'] ?? 'customer'), 0);
    }

    /**
     * Adjust the running usage counter. Clamped at zero because an unsigned
     * column would otherwise wrap on a negative delta.
     */
    public static function addStorageUsed(int $id, int $delta): void
    {
        Database::instance()->statement(
            'UPDATE users
             SET storage_used = GREATEST(CAST(storage_used AS SIGNED) + :delta, 0),
                 updated_at = :now
             WHERE id = :id',
            ['delta' => $delta, 'now' => gmdate('Y-m-d H:i:s'), 'id' => $id],
        );
    }

    /** @return list<string> permission slugs; super_admin gets a wildcard. */
    public static function permissions(int $userId): array
    {
        $user = self::find($userId);

        if ($user === null) {
            return [];
        }

        if (($user['role'] ?? '') === 'super_admin') {
            return ['*'];
        }

        return array_column(
            Database::instance()->select(
                'SELECT p.slug FROM permissions p
                 INNER JOIN role_permissions rp ON rp.permission_id = p.id
                 WHERE rp.role_id = :role_id',
                ['role_id' => (int) $user['role_id']],
            ),
            'slug',
        );
    }

    /** Strip anything that must never reach a JSON response. */
    public static function toPublicArray(array $user): array
    {
        $quota = self::quotaBytes($user);
        $used  = (int) ($user['storage_used'] ?? 0);

        $avatarPath = (string) ($user['avatar_path'] ?? '');

        return [
            'id'            => (int) $user['id'],
            'name'          => $user['name'],
            'email'         => $user['email'],
            'role'          => $user['role'] ?? null,
            'status'        => $user['status'],
            'avatar_path'   => $user['avatar_path'],
            'avatar_url'    => $avatarPath === ''
                ? null
                : \App\Services\StorageFactory::make()->url($avatarPath),
            'bio'           => $user['bio'] ?? null,
            'website'       => $user['website'] ?? null,
            'locale'        => $user['locale'] ?? 'en',
            'theme'         => $user['theme'] ?? 'system',
            'two_factor'    => ($user['two_factor_confirmed_at'] ?? null) !== null,
            'email_verified' => ($user['email_verified_at'] ?? null) !== null,
            'storage'       => [
                'used'      => $used,
                'quota'     => $quota,
                'unlimited' => $quota === 0,
                'percent'   => $quota > 0 ? round($used / $quota * 100, 2) : 0.0,
            ],
            'created_at'    => $user['created_at'],
        ];
    }
}
