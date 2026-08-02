<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\HttpException;
use App\Models\User;

final class Gate
{
    /** @var array<int, list<string>> per-request memo so RBAC costs one query */
    private static array $cache = [];

    public static function allows(int $userId, string $permission): bool
    {
        $permissions = self::$cache[$userId] ??= User::permissions($userId);

        return in_array('*', $permissions, true) || in_array($permission, $permissions, true);
    }

    public static function authorize(int $userId, string $permission): void
    {
        if (! self::allows($userId, $permission)) {
            throw HttpException::forbidden('You do not have permission to perform this action.');
        }
    }

    /**
     * Ownership check used by every photo/album route. Admins may act on other
     * users' resources; everyone else is confined to their own.
     */
    public static function ownsOrManages(array $user, int $ownerId): bool
    {
        if ((int) $user['id'] === $ownerId) {
            return true;
        }

        return self::allows((int) $user['id'], 'user.manage');
    }

    public static function authorizeOwnership(array $user, int $ownerId): void
    {
        if (! self::ownsOrManages($user, $ownerId)) {
            // 404 rather than 403: a stranger should not learn that this id exists.
            throw HttpException::notFound('Resource not found.');
        }
    }

    public static function flush(): void
    {
        self::$cache = [];
    }
}
