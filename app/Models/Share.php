<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Config;
use App\Core\Database;

final class Share
{
    public static function find(int $id): ?array
    {
        return Database::instance()->selectOne('SELECT * FROM shares WHERE id = :id', ['id' => $id]);
    }

    public static function findByToken(string $token): ?array
    {
        if (preg_match('/^[A-Za-z0-9_-]{16,64}$/', $token) !== 1) {
            return null;
        }

        return Database::instance()->selectOne('SELECT * FROM shares WHERE token = :token', ['token' => $token]);
    }

    public static function generateToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    }

    public static function create(array $attributes): int
    {
        $now = gmdate('Y-m-d H:i:s');

        return Database::instance()->insert('shares', $attributes + [
            'token'      => self::generateToken(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** Revoked or expired shares are dead; both look like 'gone' to visitors. */
    public static function isUsable(array $share): bool
    {
        if ($share['revoked_at'] !== null) {
            return false;
        }

        if ($share['expires_at'] !== null && utc_time((string) $share['expires_at']) < time()) {
            return false;
        }

        return true;
    }

    /**
     * Ready, non-trashed photos this share exposes, oldest-position first for
     * albums. A photo share yields zero or one row.
     *
     * @return list<array<string,mixed>>
     */
    public static function photos(array $share, int $limit = 500): array
    {
        $db = Database::instance();

        if ($share['subject_type'] === 'photo') {
            $row = $db->selectOne(
                "SELECT * FROM photos
                 WHERE id = :id AND deleted_at IS NULL AND status = 'ready'",
                ['id' => (int) $share['subject_id']],
            );

            return $row === null ? [] : [$row];
        }

        return $db->select(
            "SELECT p.* FROM photos p
             INNER JOIN album_photos ap ON ap.photo_id = p.id
             WHERE ap.album_id = :album_id AND p.deleted_at IS NULL AND p.status = 'ready'
             ORDER BY ap.position ASC, p.id ASC
             LIMIT " . max(1, $limit),
            ['album_id' => (int) $share['subject_id']],
        );
    }

    /** Human title for the shared thing: album title or photo filename. */
    public static function subjectTitle(array $share): ?string
    {
        $db = Database::instance();

        if ($share['subject_type'] === 'album') {
            $album = $db->selectOne(
                'SELECT title FROM albums WHERE id = :id AND deleted_at IS NULL',
                ['id' => (int) $share['subject_id']],
            );

            return $album === null ? null : (string) $album['title'];
        }

        $photo = $db->selectOne(
            'SELECT COALESCE(title, original_filename) AS t FROM photos WHERE id = :id',
            ['id' => (int) $share['subject_id']],
        );

        return $photo === null ? null : (string) $photo['t'];
    }

    // ------------------------------------------------------------ favourites

    /**
     * Identify the browser behind an anonymous visit.
     *
     * Not a security boundary — it only keeps one client's picks separate from
     * another's on the same link. Clearing cookies starts a fresh set, which
     * is the honest behaviour for something with no account behind it.
     */
    public static function visitorCookieName(): string
    {
        return 'shr_visitor';
    }

    public static function isValidVisitorId(?string $id): bool
    {
        return is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1;
    }

    /** Toggle a pick. @return array{favorited:bool,count:int} */
    public static function toggleFavorite(
        array $share,
        int $photoId,
        string $visitorId,
        ?string $visitorName = null,
    ): array {
        $db = Database::instance();

        $existing = $db->selectOne(
            'SELECT id FROM share_favorites
             WHERE share_id = :share_id AND photo_id = :photo_id AND visitor_id = :visitor_id',
            ['share_id' => (int) $share['id'], 'photo_id' => $photoId, 'visitor_id' => $visitorId],
        );

        if ($existing !== null) {
            $db->delete('share_favorites', ['id' => (int) $existing['id']]);
            $favorited = false;
        } else {
            $db->insert('share_favorites', [
                'share_id'     => (int) $share['id'],
                'photo_id'     => $photoId,
                'visitor_id'   => $visitorId,
                'visitor_name' => $visitorName,
                'created_at'   => gmdate('Y-m-d H:i:s'),
            ]);
            $favorited = true;
        }

        return [
            'favorited' => $favorited,
            'count'     => (int) $db->scalar(
                'SELECT COUNT(*) FROM share_favorites WHERE share_id = :share_id AND photo_id = :photo_id',
                ['share_id' => (int) $share['id'], 'photo_id' => $photoId],
            ),
        ];
    }

    /** Apply a name to everything this visitor has already picked. */
    public static function nameVisitor(array $share, string $visitorId, string $name): void
    {
        Database::instance()->statement(
            'UPDATE share_favorites SET visitor_name = :name
             WHERE share_id = :share_id AND visitor_id = :visitor_id',
            ['name' => $name, 'share_id' => (int) $share['id'], 'visitor_id' => $visitorId],
        );
    }

    /** @return list<string> public_ids this visitor has picked */
    public static function visitorFavorites(array $share, string $visitorId): array
    {
        return array_column(
            Database::instance()->select(
                'SELECT p.public_id FROM share_favorites f
                 INNER JOIN photos p ON p.id = f.photo_id
                 WHERE f.share_id = :share_id AND f.visitor_id = :visitor_id',
                ['share_id' => (int) $share['id'], 'visitor_id' => $visitorId],
            ),
            'public_id',
        );
    }

    /** Per-photo tallies for the whole share, for the owner's view. */
    public static function favoriteCounts(array $share): array
    {
        $rows = Database::instance()->select(
            'SELECT p.public_id, COUNT(*) AS n
             FROM share_favorites f
             INNER JOIN photos p ON p.id = f.photo_id
             WHERE f.share_id = :share_id
             GROUP BY p.public_id',
            ['share_id' => (int) $share['id']],
        );

        return array_map('intval', array_column($rows, 'n', 'public_id'));
    }

    public static function recordView(int $id): void
    {
        Database::instance()->statement(
            'UPDATE shares SET views_count = views_count + 1, last_viewed_at = :now WHERE id = :id',
            ['now' => gmdate('Y-m-d H:i:s'), 'id' => $id],
        );
    }

    public static function recordDownload(int $id): void
    {
        Database::instance()->statement(
            'UPDATE shares SET downloads_count = downloads_count + 1 WHERE id = :id',
            ['id' => $id],
        );
    }

    public static function url(array $share): string
    {
        return rtrim((string) Config::get('app.url', ''), '/') . '/s/' . $share['token'];
    }

    /**
     * Value of the password-unlock cookie for this share. Binding the HMAC to
     * the password hash means changing the password invalidates old cookies.
     */
    public static function unlockCookieValue(array $share): string
    {
        return hash_hmac(
            'sha256',
            'share-unlock|' . $share['id'] . '|' . ($share['password_hash'] ?? ''),
            (string) Config::get('app.jwt.secret', ''),
        );
    }

    public static function unlockCookieName(array $share): string
    {
        return 'shr_' . $share['id'];
    }

    public static function toPublicArray(array $share, ?string $subjectTitle = null): array
    {
        // Photo shares are recreated by public_id, so the UI needs it to be
        // able to mint a replacement link for a dead share.
        $subjectPublicId = null;

        if ($share['subject_type'] === 'photo') {
            $subjectPublicId = Database::instance()->scalar(
                'SELECT public_id FROM photos WHERE id = :id',
                ['id' => (int) $share['subject_id']],
            );
        }

        return [
            'id'                => (int) $share['id'],
            'url'               => self::url($share),
            'type'              => $share['subject_type'],
            'subject_id'        => (int) $share['subject_id'],
            'subject_public_id' => $subjectPublicId,
            'subject_title'     => $subjectTitle,
            'allow_download' => (bool) $share['allow_download'],
            'allow_favorites' => (bool) ($share['allow_favorites'] ?? true),
            'favorites_count' => (int) (Database::instance()->scalar(
                'SELECT COUNT(*) FROM share_favorites WHERE share_id = :id',
                ['id' => (int) $share['id']],
            ) ?? 0),
            'password_set'   => $share['password_hash'] !== null,
            'expires_at'     => $share['expires_at'],
            'views'          => (int) $share['views_count'],
            'downloads'      => (int) $share['downloads_count'],
            'revoked'        => $share['revoked_at'] !== null,
            'created_at'     => $share['created_at'],
        ];
    }
}
