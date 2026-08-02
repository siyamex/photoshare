<?php

declare(strict_types=1);

use App\Core\Database;

/**
 * Make storage quotas behave as documented.
 *
 * `users.storage_quota = 0` has always meant "inherit the role default from
 * config/storage.php", but User::create() snapshotted the config value into
 * the row at signup, so no account ever actually inherited. Changing a role's
 * default therefore reached new accounts only.
 *
 * This converts rows that still hold an untouched snapshot back to 0, so they
 * follow the config again. A quota an admin actually chose is left alone —
 * only values exactly equal to the historical default for that role are reset.
 *
 * Caveat: an admin who deliberately set a quota to precisely the old default
 * will find it become "inherit". That is indistinguishable from never having
 * been set, and the outcome is identical until the default changes.
 */
return [
    'up' => function (Database $db): void {
        // The defaults as they stood before this migration.
        $historic = [
            'customer'     => 2 * 1024 ** 3,
            'business'     => 50 * 1024 ** 3,
            'photographer' => 100 * 1024 ** 3,
            'admin'        => 500 * 1024 ** 3,
        ];

        foreach ($historic as $role => $bytes) {
            $db->statement(
                'UPDATE users u
                 INNER JOIN roles r ON r.id = u.role_id
                 SET u.storage_quota = 0, u.updated_at = :now
                 WHERE r.slug = :role AND u.storage_quota = :bytes',
                ['now' => gmdate('Y-m-d H:i:s'), 'role' => $role, 'bytes' => $bytes],
            );
        }
    },

    /*
     * Irreversible by design: once a row is 0 there is no record of whether it
     * was a snapshot or a deliberate match, so writing values back would be
     * guessing. Rolling back simply leaves quotas inheriting, which is the
     * documented behaviour.
     */
    'down' => function (Database $db): void {
    },
];
