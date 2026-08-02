<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Audit;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Http\Middleware\Gate;
use App\Models\Photo;
use App\Queue\Jobs\ProcessMedia;
use App\Queue\Queue;
use App\Services\StorageFactory;

final class PhotoController
{
    /**
     * The library feed. Keyset-paginated on (taken_at, id) rather than OFFSET,
     * so page 400 costs the same as page 1 and an insert mid-scroll cannot
     * duplicate or skip a row.
     */
    public function index(Request $request): Response
    {
        $user   = $this->user($request);
        $userId = (int) $user['id'];

        $filters = Validator::make($request->all())->validate([
            'cursor'    => 'string|max:120',
            'limit'     => 'int|min:1|max:200',
            'kind'      => 'in:image,raw,video',
            'favorite'  => 'bool',
            'trashed'   => 'bool',
            'album_id'  => 'int|min:1',
            'camera'    => 'string|max:96',
            'q'         => 'string|max:191',
            'from'      => 'date',
            'to'        => 'date',
        ]);

        $limit = (int) ($filters['limit'] ?? 60);

        $where    = ['p.user_id = :user_id'];
        $bindings = ['user_id' => $userId];

        $where[] = ($filters['trashed'] ?? false) ? 'p.deleted_at IS NOT NULL' : 'p.deleted_at IS NULL';

        if (isset($filters['kind'])) {
            $where[]          = 'p.kind = :kind';
            $bindings['kind'] = $filters['kind'];
        }

        if ($filters['favorite'] ?? false) {
            $where[] = 'p.is_favorite = 1';
        }

        if (isset($filters['camera'])) {
            $where[]            = 'p.camera_model = :camera';
            $bindings['camera'] = $filters['camera'];
        }

        if (isset($filters['from'])) {
            $where[]          = 'COALESCE(p.taken_at, p.created_at) >= :from';
            $bindings['from'] = gmdate('Y-m-d H:i:s', (int) strtotime((string) $filters['from']));
        }

        if (isset($filters['to'])) {
            $where[]        = 'COALESCE(p.taken_at, p.created_at) <= :to';
            $bindings['to'] = gmdate('Y-m-d H:i:s', (int) strtotime((string) $filters['to']));
        }

        $join = '';

        if (isset($filters['album_id'])) {
            $join                 = 'INNER JOIN album_photos ap ON ap.photo_id = p.id AND ap.album_id = :album_id';
            $bindings['album_id'] = (int) $filters['album_id'];
        }

        if (isset($filters['q']) && trim((string) $filters['q']) !== '') {
            // MATCH...AGAINST uses the FULLTEXT index; the LIKE fallback catches
            // partial words that fulltext tokenisation misses.
            $where[]       = '(MATCH(p.title, p.caption, p.original_filename, p.location_name) AGAINST (:q IN BOOLEAN MODE)
                              OR p.original_filename LIKE :like)';
            $bindings['q']    = $this->booleanQuery((string) $filters['q']);
            $bindings['like'] = '%' . str_replace(['%', '_'], ['\%', '\_'], (string) $filters['q']) . '%';
        }

        // Cursor is "sortValue|id", both taken from the previous page's last row.
        if (isset($filters['cursor']) && $filters['cursor'] !== '') {
            $decoded = $this->decodeCursor((string) $filters['cursor']);

            $where[]              = '(COALESCE(p.taken_at, p.created_at) < :cursor_at
                                      OR (COALESCE(p.taken_at, p.created_at) = :cursor_at2 AND p.id < :cursor_id))';
            $bindings['cursor_at']  = $decoded['at'];
            $bindings['cursor_at2'] = $decoded['at'];
            $bindings['cursor_id']  = $decoded['id'];
        }

        $sql = sprintf(
            'SELECT p.* FROM photos p %s WHERE %s
             ORDER BY COALESCE(p.taken_at, p.created_at) DESC, p.id DESC
             LIMIT %d',
            $join,
            implode(' AND ', $where),
            $limit + 1, // one extra row tells us whether another page exists
        );

        $rows = Database::instance()->select($sql, $bindings);

        $hasMore = count($rows) > $limit;
        $rows    = array_slice($rows, 0, $limit);

        $derivatives = Photo::derivativesFor(array_map(static fn (array $r): int => (int) $r['id'], $rows));

        $photos = array_map(
            static fn (array $row): array => Photo::toPublicArray($row, $derivatives[(int) $row['id']] ?? []),
            $rows,
        );

        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return Response::json([
            'photos'      => $photos,
            'next_cursor' => $hasMore && $last !== null
                ? $this->encodeCursor((string) ($last['taken_at'] ?? $last['created_at']), (int) $last['id'])
                : null,
            'has_more'    => $hasMore,
        ]);
    }

    public function show(Request $request): Response
    {
        $user  = $this->user($request);
        $photo = $this->findOwned($request, (string) $request->attribute('publicId', ''));

        return Response::json([
            'photo' => Photo::toPublicArray($photo, Photo::derivatives((int) $photo['id']), includeExif: true),
        ]);
    }

    /** Short-lived signed URL for the untouched original. */
    public function original(Request $request): Response
    {
        $user  = $this->user($request);
        $photo = $this->findOwned($request, (string) $request->attribute('publicId', ''));

        Gate::authorize((int) $user['id'], 'photo.download');

        Database::instance()->statement(
            'UPDATE photos SET downloads_count = downloads_count + 1 WHERE id = :id',
            ['id' => (int) $photo['id']],
        );

        Audit::record((int) $user['id'], 'photo.downloaded', 'photo', (int) $photo['id'], [], $request);

        return Response::json([
            'url'        => StorageFactory::make()->signedUrl((string) $photo['storage_key']),
            'filename'   => $photo['original_filename'],
            'expires_in' => (int) config('storage.signed_url_ttl', 900),
        ]);
    }

    public function update(Request $request): Response
    {
        $photo = $this->findOwned($request, (string) $request->attribute('publicId', ''));

        $data = Validator::make($request->all())->validate([
            'title'         => 'nullable|string|max:191',
            'caption'       => 'nullable|string|max:5000',
            'favorite'      => 'bool',
            'location_name' => 'nullable|string|max:191',
        ]);

        $changes = [];

        foreach (['title' => 'title', 'caption' => 'caption', 'location_name' => 'location_name'] as $input => $column) {
            if (array_key_exists($input, $data)) {
                $changes[$column] = $data[$input] === '' ? null : $data[$input];
            }
        }

        if (array_key_exists('favorite', $data)) {
            $changes['is_favorite'] = (bool) $data['favorite'] ? 1 : 0;
        }

        if ($changes === []) {
            throw HttpException::unprocessable('Nothing to update.');
        }

        Photo::update((int) $photo['id'], $changes);

        $fresh = Photo::find((int) $photo['id']);

        return Response::json([
            'photo' => Photo::toPublicArray($fresh ?? $photo, Photo::derivatives((int) $photo['id'])),
        ]);
    }

    /** Soft delete into the 30-day recycle bin. */
    public function destroy(Request $request): Response
    {
        $user  = $this->user($request);
        $photo = $this->findOwned($request, (string) $request->attribute('publicId', ''));

        Gate::authorize((int) $user['id'], 'photo.delete');

        if ($photo['deleted_at'] !== null) {
            throw HttpException::conflict('This photo is already in the recycle bin.');
        }

        Photo::update((int) $photo['id'], ['deleted_at' => gmdate('Y-m-d H:i:s')]);
        Audit::record((int) $user['id'], 'photo.trashed', 'photo', (int) $photo['id'], [], $request);

        return Response::json(['message' => 'Moved to the recycle bin.', 'restore_within_days' => 30]);
    }

    public function restore(Request $request): Response
    {
        $user  = $this->user($request);
        $photo = $this->findOwned($request, (string) $request->attribute('publicId', ''));

        if ($photo['deleted_at'] === null) {
            throw HttpException::conflict('This photo is not in the recycle bin.');
        }

        Photo::update((int) $photo['id'], ['deleted_at' => null]);
        Audit::record((int) $user['id'], 'photo.restored', 'photo', (int) $photo['id'], [], $request);

        return Response::json(['message' => 'Restored.']);
    }

    /** Irreversible: removes the row and every stored object. */
    public function forceDestroy(Request $request): Response
    {
        $user  = $this->user($request);
        $photo = $this->findOwned($request, (string) $request->attribute('publicId', ''));

        Gate::authorize((int) $user['id'], 'photo.delete');

        Photo::purge((int) $photo['id']);
        Audit::record((int) $user['id'], 'photo.purged', 'photo', (int) $photo['id'], [
            'filename' => $photo['original_filename'],
        ], $request);

        return Response::json(['message' => 'Permanently deleted.']);
    }

    /** Re-run the media pipeline, e.g. after a failure was fixed. */
    public function reprocess(Request $request): Response
    {
        $photo = $this->findOwned($request, (string) $request->attribute('publicId', ''));

        Photo::update((int) $photo['id'], ['status' => 'pending', 'processing_error' => null]);
        Queue::push(ProcessMedia::class, ['photo_id' => (int) $photo['id']]);

        return Response::json(['message' => 'Queued for reprocessing.']);
    }

    /** Counts for the sidebar. */
    public function stats(Request $request): Response
    {
        $user   = $this->user($request);
        $userId = (int) $user['id'];
        $db     = Database::instance();

        $row = $db->selectOne(
            "SELECT
                COUNT(*) AS total,
                SUM(kind = 'video') AS videos,
                SUM(kind = 'raw') AS raws,
                SUM(is_favorite = 1) AS favorites,
                SUM(status = 'pending' OR status = 'processing') AS processing,
                SUM(status = 'failed') AS failed,
                COALESCE(SUM(size_bytes), 0) AS bytes
             FROM photos WHERE user_id = :user_id AND deleted_at IS NULL",
            ['user_id' => $userId],
        ) ?? [];

        $trashed = (int) $db->scalar(
            'SELECT COUNT(*) FROM photos WHERE user_id = :user_id AND deleted_at IS NOT NULL',
            ['user_id' => $userId],
        );

        $albums = (int) $db->scalar(
            'SELECT COUNT(*) FROM albums WHERE user_id = :user_id AND deleted_at IS NULL',
            ['user_id' => $userId],
        );

        return Response::json([
            'total'      => (int) ($row['total'] ?? 0),
            'videos'     => (int) ($row['videos'] ?? 0),
            'raws'       => (int) ($row['raws'] ?? 0),
            'favorites'  => (int) ($row['favorites'] ?? 0),
            'processing' => (int) ($row['processing'] ?? 0),
            'failed'     => (int) ($row['failed'] ?? 0),
            'trashed'    => $trashed,
            'albums'     => $albums,
            'bytes'      => (int) ($row['bytes'] ?? 0),
        ]);
    }

    /** Cameras present in the library, for the filter dropdown. */
    public function cameras(Request $request): Response
    {
        $user = $this->user($request);

        return Response::json([
            'cameras' => Database::instance()->select(
                'SELECT camera_model AS model, COUNT(*) AS count
                 FROM photos
                 WHERE user_id = :user_id AND deleted_at IS NULL AND camera_model IS NOT NULL
                 GROUP BY camera_model
                 ORDER BY count DESC, model ASC
                 LIMIT 50',
                ['user_id' => (int) $user['id']],
            ),
        ]);
    }

    private function findOwned(Request $request, string $publicId): array
    {
        if (preg_match('/^[0-9a-f-]{36}$/i', $publicId) !== 1) {
            throw HttpException::notFound('Photo not found.');
        }

        $photo = Photo::findByPublicId($publicId);

        if ($photo === null) {
            throw HttpException::notFound('Photo not found.');
        }

        Gate::authorizeOwnership($this->user($request), (int) $photo['user_id']);

        return $photo;
    }

    private function user(Request $request): array
    {
        $user = $request->user();

        if ($user === null) {
            throw HttpException::unauthorized();
        }

        return $user;
    }

    private function encodeCursor(string $at, int $id): string
    {
        return rtrim(strtr(base64_encode($at . '|' . $id), '+/', '-_'), '=');
    }

    /** @return array{at:string,id:int} */
    private function decodeCursor(string $cursor): array
    {
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);

        if ($decoded === false || ! str_contains($decoded, '|')) {
            throw HttpException::unprocessable('Malformed pagination cursor.');
        }

        [$at, $id] = explode('|', $decoded, 2);

        if (strtotime($at) === false) {
            throw HttpException::unprocessable('Malformed pagination cursor.');
        }

        return ['at' => $at, 'id' => (int) $id];
    }

    /**
     * Turn a user phrase into a safe BOOLEAN MODE query. Operator characters
     * are stripped so a stray '+' or '~' cannot change the query's meaning or
     * trigger a syntax error.
     */
    private function booleanQuery(string $input): string
    {
        $cleaned = preg_replace('/[+\-><\(\)~*"@]+/', ' ', $input) ?? $input;
        $terms   = preg_split('/\s+/', trim($cleaned), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $terms = array_slice(array_filter($terms, static fn (string $t): bool => mb_strlen($t) >= 2), 0, 10);

        if ($terms === []) {
            return '';
        }

        return implode(' ', array_map(static fn (string $t): string => '+' . $t . '*', $terms));
    }
}
