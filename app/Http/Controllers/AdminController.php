<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Audit;
use App\Auth\PasswordHasher;
use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Http\Middleware\Gate;
use App\Models\User;
use App\Queue\Queue;

/**
 * Admin API. Every route here sits behind RequireUserManage (audit behind
 * RequireAuditView), so the caller is at least an admin. What an admin may do
 * to WHOM is decided by role level: you can only act on strictly lower-ranked
 * accounts, and never destructively on yourself.
 */
final class AdminController
{
    // ------------------------------------------------------------ dashboard

    public function overview(Request $request): Response
    {
        $db = Database::instance();

        $userRows = $db->select(
            'SELECT status, COUNT(*) AS n FROM users WHERE deleted_at IS NULL GROUP BY status'
        );
        $usersByStatus = array_column($userRows, 'n', 'status');

        $active30 = (int) $db->scalar(
            'SELECT COUNT(DISTINCT user_id) FROM login_logs
             WHERE successful = 1 AND user_id IS NOT NULL AND created_at > :cutoff',
            ['cutoff' => gmdate('Y-m-d H:i:s', time() - 30 * 86400)],
        );

        $today = $db->selectOne(
            'SELECT COALESCE(SUM(uploads_count), 0) AS uploads, COALESCE(SUM(bytes_added), 0) AS bytes
             FROM storage_usage WHERE day = :day',
            ['day' => gmdate('Y-m-d')],
        ) ?? ['uploads' => 0, 'bytes' => 0];

        $media = $db->selectOne(
            "SELECT COUNT(*) AS total,
                    SUM(status IN ('pending','processing')) AS processing,
                    SUM(status = 'failed') AS failed,
                    SUM(kind = 'video') AS videos
             FROM photos WHERE deleted_at IS NULL"
        ) ?? [];

        $topUsers = $db->select(
            'SELECT u.id, u.name, u.email, u.storage_used, r.slug AS role
             FROM users u INNER JOIN roles r ON r.id = u.role_id
             WHERE u.deleted_at IS NULL
             ORDER BY u.storage_used DESC LIMIT 5'
        );

        $recentLogins = $db->select(
            'SELECT l.created_at, l.email, l.method, l.successful, l.reason, l.ip, u.name
             FROM login_logs l LEFT JOIN users u ON u.id = l.user_id
             ORDER BY l.id DESC LIMIT 12'
        );

        $storagePath = storage_path();
        $diskFree    = @disk_free_space($storagePath);
        $diskTotal   = @disk_total_space($storagePath);

        return Response::json([
            'users' => [
                'total'      => array_sum(array_map('intval', $usersByStatus)),
                'active'     => (int) ($usersByStatus['active'] ?? 0),
                'suspended'  => (int) ($usersByStatus['suspended'] ?? 0),
                'pending'    => (int) ($usersByStatus['pending'] ?? 0),
                'active_30d' => $active30,
            ],
            'storage' => [
                'total_bytes' => (int) $db->scalar('SELECT COALESCE(SUM(storage_used), 0) FROM users'),
                'top_users'   => $topUsers,
            ],
            'today' => [
                'uploads' => (int) $today['uploads'],
                'bytes'   => (int) $today['bytes'],
            ],
            'media' => [
                'total'      => (int) ($media['total'] ?? 0),
                'processing' => (int) ($media['processing'] ?? 0),
                'failed'     => (int) ($media['failed'] ?? 0),
                'videos'     => (int) ($media['videos'] ?? 0),
            ],
            'queue'         => Queue::stats(),
            'recent_logins' => $recentLogins,
            'server' => [
                'php'         => PHP_VERSION,
                'database'    => (string) $db->scalar('SELECT VERSION()'),
                'disk_free'   => $diskFree === false ? null : (int) $diskFree,
                'disk_total'  => $diskTotal === false ? null : (int) $diskTotal,
                'queue_driver' => (string) Config::get('queue.driver'),
                'storage_driver' => (string) Config::get('storage.driver'),
            ],
        ]);
    }

    // ------------------------------------------------------------ users

    public function users(Request $request): Response
    {
        $db = Database::instance();

        $filters = Validator::make($request->all())->validate([
            'q'      => 'string|max:191',
            'role'   => 'in:super_admin,admin,photographer,business,customer,guest',
            'status' => 'in:pending,active,suspended,deleted',
            'page'   => 'int|min:1',
        ]);

        $where    = ['u.deleted_at IS NULL'];
        $bindings = [];

        if (($filters['status'] ?? '') === 'deleted') {
            $where = ['u.deleted_at IS NOT NULL'];
        } elseif (isset($filters['status'])) {
            $where[]            = 'u.status = :status';
            $bindings['status'] = $filters['status'];
        }

        if (isset($filters['role'])) {
            $where[]          = 'r.slug = :role';
            $bindings['role'] = $filters['role'];
        }

        if (isset($filters['q']) && trim((string) $filters['q']) !== '') {
            $where[]       = '(u.name LIKE :q OR u.email LIKE :q2)';
            $like          = '%' . str_replace(['%', '_'], ['\%', '\_'], trim((string) $filters['q'])) . '%';
            $bindings['q']  = $like;
            $bindings['q2'] = $like;
        }

        $perPage = 25;
        $page    = (int) ($filters['page'] ?? 1);
        $clause  = implode(' AND ', $where);

        $total = (int) $db->scalar(
            "SELECT COUNT(*) FROM users u INNER JOIN roles r ON r.id = u.role_id WHERE {$clause}",
            $bindings,
        );

        $rows = $db->select(
            "SELECT u.id, u.name, u.email, u.status, u.storage_used, u.storage_quota,
                    u.last_login_at, u.created_at, u.deleted_at, r.slug AS role, r.level AS role_level,
                    (SELECT COUNT(*) FROM photos p WHERE p.user_id = u.id AND p.deleted_at IS NULL) AS photos_count
             FROM users u INNER JOIN roles r ON r.id = u.role_id
             WHERE {$clause}
             ORDER BY u.id ASC
             LIMIT {$perPage} OFFSET " . (($page - 1) * $perPage),
            $bindings,
        );

        return Response::json([
            'users'    => $rows,
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ]);
    }

    public function createUser(Request $request): Response
    {
        $actor = $this->actor($request);

        $data = Validator::make($request->all())->validate([
            'name'     => 'required|string|min:2|max:120',
            'email'    => 'required|email|max:191',
            'password' => 'required|password',
            'role'     => 'required|in:admin,photographer,business,customer,guest',
            'quota_gb' => 'int|min:0|max:10000',
        ]);

        // Creating an admin, or any role at/above your own rank, needs role.assign.
        $targetLevel = $this->roleLevel((string) $data['role']);

        if ($targetLevel >= (int) $actor['role_level'] && ! Gate::allows((int) $actor['id'], 'role.assign')) {
            throw HttpException::forbidden('You cannot create accounts at or above your own role.');
        }

        if (User::findByEmail((string) $data['email']) !== null) {
            throw HttpException::conflict('An account with that email already exists.');
        }

        $userId = User::create([
            'name'              => $data['name'],
            'email'             => $data['email'],
            'password_hash'     => PasswordHasher::hash((string) $data['password']),
            'role'              => $data['role'],
            'status'            => 'active',
            'email_verified_at' => gmdate('Y-m-d H:i:s'),
            'storage_quota'     => isset($data['quota_gb']) ? (int) $data['quota_gb'] * 1024 ** 3 : null,
        ]);

        Audit::record((int) $actor['id'], 'admin.user_created', 'user', $userId, [
            'email' => $data['email'],
            'role'  => $data['role'],
        ], $request);

        $user = User::find($userId);

        return Response::json(['user' => User::toPublicArray($user ?? [])], 201);
    }

    public function updateUser(Request $request): Response
    {
        $actor  = $this->actor($request);
        $target = $this->target($request);

        $data = Validator::make($request->all())->validate([
            'status'   => 'in:active,suspended',
            'role'     => 'in:super_admin,admin,photographer,business,customer,guest',
            'quota_gb' => 'int|min:0|max:10000',
            'name'     => 'string|min:2|max:120',
        ]);

        $changes = ['updated_at' => gmdate('Y-m-d H:i:s')];

        if (isset($data['status'])) {
            $this->assertCanActOn($actor, $target, destructive: true);
            $changes['status'] = $data['status'];
        }

        if (isset($data['role'])) {
            $this->assertCanActOn($actor, $target, destructive: true);
            Gate::authorize((int) $actor['id'], 'role.assign');

            $roleRow = Database::instance()->selectOne(
                'SELECT id FROM roles WHERE slug = :slug',
                ['slug' => $data['role']],
            );

            if ($roleRow === null) {
                throw HttpException::unprocessable('Unknown role.');
            }

            $changes['role_id'] = (int) $roleRow['id'];
        }

        if (isset($data['quota_gb'])) {
            $this->assertCanActOn($actor, $target, destructive: false);
            Gate::authorize((int) $actor['id'], 'quota.manage');
            $changes['storage_quota'] = (int) $data['quota_gb'] * 1024 ** 3;
        }

        if (isset($data['name'])) {
            $this->assertCanActOn($actor, $target, destructive: false);
            $changes['name'] = $data['name'];
        }

        if (count($changes) === 1) {
            throw HttpException::unprocessable('Nothing to update.');
        }

        Database::instance()->update('users', $changes, ['id' => (int) $target['id']]);

        // Suspension takes effect immediately: kill every live session.
        if (($changes['status'] ?? '') === 'suspended') {
            $this->revokeSessions((int) $target['id']);
        }

        Audit::record((int) $actor['id'], 'admin.user_updated', 'user', (int) $target['id'], [
            'changes' => array_keys(array_diff_key($changes, ['updated_at' => 1])),
        ], $request);

        $fresh = User::find((int) $target['id']);

        return Response::json(['user' => $fresh === null ? null : User::toPublicArray($fresh)]);
    }

    public function resetPassword(Request $request): Response
    {
        $actor  = $this->actor($request);
        $target = $this->target($request);

        $this->assertCanActOn($actor, $target, destructive: true);

        $data = Validator::make($request->all())->validate([
            'password' => 'required|password',
        ]);

        User::updatePasswordHash((int) $target['id'], PasswordHasher::hash((string) $data['password']));
        $this->revokeSessions((int) $target['id']);

        Audit::record((int) $actor['id'], 'admin.password_reset', 'user', (int) $target['id'], [], $request);

        return Response::json(['message' => 'Password reset. All of their sessions have been signed out.']);
    }

    public function deleteUser(Request $request): Response
    {
        $actor  = $this->actor($request);
        $target = $this->target($request);

        $this->assertCanActOn($actor, $target, destructive: true);

        Database::instance()->update('users', [
            'status'     => 'deleted',
            'deleted_at' => gmdate('Y-m-d H:i:s'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['id' => (int) $target['id']]);

        $this->revokeSessions((int) $target['id']);

        Audit::record((int) $actor['id'], 'admin.user_deleted', 'user', (int) $target['id'], [
            'email' => $target['email'],
        ], $request);

        // Their stored objects are left in place for a grace period; a purge
        // job can reclaim them later. Deleting bytes is not undoable.
        return Response::json(['message' => 'Account deactivated and sessions revoked.']);
    }

    // ------------------------------------------------------------ audit

    public function audit(Request $request): Response
    {
        $filters = Validator::make($request->all())->validate([
            'action'  => 'string|max:64',
            'user_id' => 'int|min:1',
            'page'    => 'int|min:1',
        ]);

        $where    = ['1=1'];
        $bindings = [];

        if (isset($filters['action']) && trim((string) $filters['action']) !== '') {
            $where[]            = 'a.action LIKE :action';
            $bindings['action'] = str_replace(['%', '_'], ['\%', '\_'], trim((string) $filters['action'])) . '%';
        }

        if (isset($filters['user_id'])) {
            $where[]             = 'a.user_id = :user_id';
            $bindings['user_id'] = (int) $filters['user_id'];
        }

        $perPage = 40;
        $page    = (int) ($filters['page'] ?? 1);

        $rows = Database::instance()->select(
            'SELECT a.id, a.action, a.subject_type, a.subject_id, a.meta, a.ip, a.created_at,
                    a.user_id, u.name AS user_name, u.email AS user_email
             FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY a.id DESC
             LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage),
            $bindings,
        );

        return Response::json(['events' => $rows, 'page' => $page, 'per_page' => $perPage]);
    }

    // ------------------------------------------------------------ content

    /** Every user's photos, for moderation. */
    public function content(Request $request): Response
    {
        $db = Database::instance();

        $filters = Validator::make($request->all())->validate([
            'q'       => 'string|max:191',
            'user_id' => 'int|min:1',
            'kind'    => 'in:image,raw,video',
            'status'  => 'in:pending,processing,ready,failed',
            'trashed' => 'bool',
            'page'    => 'int|min:1',
        ]);

        $where    = [($filters['trashed'] ?? false) ? 'p.deleted_at IS NOT NULL' : 'p.deleted_at IS NULL'];
        $bindings = [];

        if (isset($filters['user_id'])) {
            $where[]             = 'p.user_id = :user_id';
            $bindings['user_id'] = (int) $filters['user_id'];
        }

        if (isset($filters['kind'])) {
            $where[]          = 'p.kind = :kind';
            $bindings['kind'] = $filters['kind'];
        }

        if (isset($filters['status'])) {
            $where[]            = 'p.status = :status';
            $bindings['status'] = $filters['status'];
        }

        if (isset($filters['q']) && trim((string) $filters['q']) !== '') {
            $where[]       = '(p.original_filename LIKE :q OR u.email LIKE :q2)';
            $like          = '%' . str_replace(['%', '_'], ['\%', '\_'], trim((string) $filters['q'])) . '%';
            $bindings['q']  = $like;
            $bindings['q2'] = $like;
        }

        $perPage = 30;
        $page    = (int) ($filters['page'] ?? 1);
        $clause  = implode(' AND ', $where);

        $total = (int) $db->scalar(
            "SELECT COUNT(*) FROM photos p INNER JOIN users u ON u.id = p.user_id WHERE {$clause}",
            $bindings,
        );

        $rows = $db->select(
            "SELECT p.id, p.public_id, p.original_filename, p.kind, p.status, p.size_bytes,
                    p.created_at, p.deleted_at, u.id AS owner_id, u.email AS owner_email,
                    (SELECT d.storage_key FROM photo_derivatives d
                     WHERE d.photo_id = p.id AND d.name = 'thumb' AND d.format = 'webp' LIMIT 1) AS thumb_key
             FROM photos p INNER JOIN users u ON u.id = p.user_id
             WHERE {$clause}
             ORDER BY p.id DESC
             LIMIT {$perPage} OFFSET " . (($page - 1) * $perPage),
            $bindings,
        );

        $storage = \App\Services\StorageFactory::make();

        foreach ($rows as $index => $row) {
            $rows[$index]['thumb_url'] = $row['thumb_key'] === null
                ? null
                : $storage->url((string) $row['thumb_key']);
            unset($rows[$index]['thumb_key']);
        }

        return Response::json([
            'photos'   => $rows,
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ]);
    }

    /**
     * Delete photos belonging to anyone. `permanent` purges the rows and the
     * stored objects; otherwise they land in the owner's recycle bin.
     */
    public function deletePhotos(Request $request): Response
    {
        $actor = $this->actor($request);

        $data = Validator::make($request->all())->validate([
            'photo_ids' => 'required|array',
            'permanent' => 'bool',
        ]);

        $permanent = (bool) ($data['permanent'] ?? false);

        $publicIds = array_values(array_filter(
            (array) $data['photo_ids'],
            static fn (mixed $id): bool => is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1,
        ));

        if ($publicIds === []) {
            throw HttpException::unprocessable('No valid photo ids were supplied.');
        }

        $affected = 0;

        foreach (array_slice($publicIds, 0, 500) as $publicId) {
            $photo = \App\Models\Photo::findByPublicId((string) $publicId);

            if ($photo === null) {
                continue;
            }

            // An admin may not delete a peer's or a superior's content.
            $owner = Database::instance()->selectOne(
                'SELECT u.id, u.email, r.slug AS role, r.level AS role_level
                 FROM users u INNER JOIN roles r ON r.id = u.role_id WHERE u.id = :id',
                ['id' => (int) $photo['user_id']],
            );

            if ($owner !== null && (int) $owner['id'] !== (int) $actor['id']) {
                $this->assertCanActOn($actor, $owner, destructive: true);
            }

            if ($permanent) {
                \App\Models\Photo::purge((int) $photo['id']);
            } else {
                \App\Models\Photo::update((int) $photo['id'], ['deleted_at' => gmdate('Y-m-d H:i:s')]);
            }

            $affected++;
        }

        Audit::record((int) $actor['id'], $permanent ? 'admin.photos_purged' : 'admin.photos_trashed', 'photo', null, [
            'count' => $affected,
        ], $request);

        return Response::json([
            'deleted' => $affected,
            'message' => $permanent
                ? "Permanently deleted {$affected} photo(s)."
                : "Moved {$affected} photo(s) to the owner's recycle bin.",
        ]);
    }

    /** Every album across all users, for moderation. */
    public function albums(Request $request): Response
    {
        $rows = Database::instance()->select(
            'SELECT a.id, a.title, a.slug, a.visibility, a.photos_count, a.created_at,
                    u.id AS owner_id, u.email AS owner_email,
                    (SELECT COUNT(*) FROM shares s
                     WHERE s.subject_type = :t AND s.subject_id = a.id AND s.revoked_at IS NULL) AS live_shares
             FROM albums a INNER JOIN users u ON u.id = a.user_id
             WHERE a.deleted_at IS NULL
             ORDER BY a.id DESC
             LIMIT 200',
            ['t' => 'album'],
        );

        return Response::json(['albums' => $rows]);
    }

    public function deleteAlbum(Request $request): Response
    {
        $actor   = $this->actor($request);
        $albumId = (int) $request->attribute('id', 0);
        $db      = Database::instance();

        $album = $db->selectOne('SELECT * FROM albums WHERE id = :id', ['id' => $albumId]);

        if ($album === null || $album['deleted_at'] !== null) {
            throw HttpException::notFound('Album not found.');
        }

        $owner = $db->selectOne(
            'SELECT u.id, u.email, r.slug AS role, r.level AS role_level
             FROM users u INNER JOIN roles r ON r.id = u.role_id WHERE u.id = :id',
            ['id' => (int) $album['user_id']],
        );

        if ($owner !== null && (int) $owner['id'] !== (int) $actor['id']) {
            $this->assertCanActOn($actor, $owner, destructive: true);
        }

        $db->update('albums', [
            'deleted_at' => gmdate('Y-m-d H:i:s'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['id' => $albumId]);

        // Kill any live share links pointing at it, or the album would stay
        // publicly reachable after being removed.
        $db->statement(
            'UPDATE shares SET revoked_at = :now
             WHERE subject_type = :t AND subject_id = :id AND revoked_at IS NULL',
            ['now' => gmdate('Y-m-d H:i:s'), 't' => 'album', 'id' => $albumId],
        );

        Audit::record((int) $actor['id'], 'admin.album_deleted', 'album', $albumId, [
            'title' => $album['title'],
            'owner' => $owner['email'] ?? null,
        ], $request);

        return Response::json(['message' => 'Album deleted and its share links revoked.']);
    }

    /** Revoke any share link in the system. */
    public function revokeShare(Request $request): Response
    {
        $actor   = $this->actor($request);
        $shareId = (int) $request->attribute('id', 0);
        $db      = Database::instance();

        $share = $db->selectOne('SELECT * FROM shares WHERE id = :id', ['id' => $shareId]);

        if ($share === null) {
            throw HttpException::notFound('Share not found.');
        }

        $db->update('shares', [
            'revoked_at' => gmdate('Y-m-d H:i:s'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['id' => $shareId]);

        Audit::record((int) $actor['id'], 'admin.share_revoked', 'share', $shareId, [], $request);

        return Response::json(['message' => 'Share link revoked.']);
    }

    /** Every live share link, for moderation. */
    public function shares(Request $request): Response
    {
        $rows = Database::instance()->select(
            'SELECT s.*, u.email AS owner_email
             FROM shares s INNER JOIN users u ON u.id = s.user_id
             ORDER BY s.id DESC LIMIT 200'
        );

        return Response::json([
            'shares' => array_map(
                static fn (array $s): array => \App\Models\Share::toPublicArray($s, \App\Models\Share::subjectTitle($s))
                    + ['owner_email' => $s['owner_email']],
                $rows,
            ),
        ]);
    }

    // ------------------------------------------------------------ settings

    public function settingsGet(Request $request): Response
    {
        return Response::json(['settings' => \App\Services\Settings::forDisplay()]);
    }

    public function settingsSave(Request $request): Response
    {
        $actor = $this->actor($request);

        $data = Validator::make($request->all())->validate([
            'group'  => 'required|in:google,spaces,mail',
            'values' => 'required|array',
        ]);

        \App\Services\Settings::save((string) $data['group'], (array) $data['values'], (int) $actor['id']);

        Audit::record((int) $actor['id'], 'admin.settings_updated', 'settings', null, [
            'group' => $data['group'],
            'keys'  => array_keys((array) $data['values']),
        ], $request);

        return Response::json(['settings' => \App\Services\Settings::forDisplay()]);
    }

    /** Round-trip a probe object through Spaces with the SAVED settings. */
    public function settingsTestStorage(Request $request): Response
    {
        try {
            $spaces = new \App\Services\SpacesStorage();
            $key    = 'health/admin-probe-' . bin2hex(random_bytes(6)) . '.txt';

            $spaces->put($key, 'ok', 'text/plain', false);
            $exists = $spaces->exists($key);
            $spaces->delete($key);

            if (! $exists) {
                return Response::json(['ok' => false, 'error' => 'Probe object was written but could not be read back.']);
            }

            return Response::json(['ok' => true, 'message' => 'Spaces connection works: wrote, read and deleted a probe object.']);
        } catch (\Throwable $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    /** Send a test email with the SAVED settings. */
    public function settingsTestMail(Request $request): Response
    {
        $actor = $this->actor($request);

        $data = Validator::make($request->all())->validate([
            'to' => 'email|max:191',
        ]);

        $to = (string) ($data['to'] ?? $actor['email']);

        try {
            \App\Services\Mailer::sendTest($to);

            return Response::json(['ok' => true, 'message' => "Test email sent to {$to}."]);
        } catch (\Throwable $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    // ------------------------------------------------------------ guards

    private function actor(Request $request): array
    {
        $user = $request->user();

        if ($user === null) {
            throw HttpException::unauthorized();
        }

        return $user;
    }

    private function target(Request $request): array
    {
        $id = (int) $request->attribute('id', 0);

        $target = Database::instance()->selectOne(
            'SELECT u.*, r.slug AS role, r.level AS role_level
             FROM users u INNER JOIN roles r ON r.id = u.role_id
             WHERE u.id = :id',
            ['id' => $id],
        );

        if ($target === null) {
            throw HttpException::notFound('User not found.');
        }

        return $target;
    }

    /**
     * Rank check. Destructive actions (suspend, delete, role change, password
     * reset) never apply to yourself, and only ever downward: an admin cannot
     * touch another admin or a super admin; a super admin can touch anyone
     * else.
     */
    private function assertCanActOn(array $actor, array $target, bool $destructive): void
    {
        if ((int) $actor['id'] === (int) $target['id']) {
            if ($destructive) {
                throw HttpException::forbidden('You cannot perform this action on your own account.');
            }

            return;
        }

        $actorLevel  = (int) $actor['role_level'];
        $targetLevel = (int) $target['role_level'];

        if (($actor['role'] ?? '') === 'super_admin') {
            return;
        }

        if ($targetLevel >= $actorLevel) {
            throw HttpException::forbidden('You cannot act on an account at or above your own role.');
        }
    }

    private function roleLevel(string $slug): int
    {
        return (int) (Database::instance()->scalar(
            'SELECT level FROM roles WHERE slug = :slug',
            ['slug' => $slug],
        ) ?? 0);
    }

    private function revokeSessions(int $userId): void
    {
        Database::instance()->statement(
            'UPDATE refresh_tokens SET revoked_at = :now WHERE user_id = :user_id AND revoked_at IS NULL',
            ['now' => gmdate('Y-m-d H:i:s'), 'user_id' => $userId],
        );
    }
}
