<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Audit;
use App\Auth\PasswordHasher;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Http\Middleware\Gate;
use App\Models\Album;
use App\Models\Photo;
use App\Services\ZipStreamer;

final class AlbumController
{
    public function index(Request $request): Response
    {
        $user = $this->user($request);

        return Response::json([
            'albums' => array_map(
                static fn (array $album): array => Album::toPublicArray($album),
                Album::forUser((int) $user['id']),
            ),
        ]);
    }

    public function store(Request $request): Response
    {
        $user = $this->user($request);
        Gate::authorize((int) $user['id'], 'album.create');

        $data = Validator::make($request->all())->validate([
            'title'       => 'required|string|min:1|max:191',
            'description' => 'nullable|string|max:5000',
            'visibility'  => 'in:private,public,password,shared,collaborative,hidden',
            'password'    => 'string|min:4|max:191',
        ]);

        $visibility = (string) ($data['visibility'] ?? 'private');

        if ($visibility === 'password' && ! isset($data['password'])) {
            throw HttpException::unprocessable('A password-protected album needs a password.', [
                'password' => ['This field is required when visibility is "password".'],
            ]);
        }

        $now = gmdate('Y-m-d H:i:s');

        $albumId = Database::instance()->insert('albums', [
            'user_id'       => (int) $user['id'],
            'title'         => $data['title'],
            'slug'          => Album::uniqueSlug((int) $user['id'], (string) $data['title']),
            'description'   => $data['description'] ?? null,
            'visibility'    => $visibility,
            'password_hash' => isset($data['password']) ? PasswordHasher::hash((string) $data['password']) : null,
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);

        Audit::record((int) $user['id'], 'album.created', 'album', $albumId, ['title' => $data['title']], $request);

        $album = Album::find($albumId);

        return Response::json(['album' => Album::toPublicArray($album ?? [])], 201);
    }

    public function show(Request $request): Response
    {
        $album = $this->findOwned($request);

        return Response::json(['album' => Album::toPublicArray($album)]);
    }

    public function update(Request $request): Response
    {
        $album = $this->findOwned($request);

        $data = Validator::make($request->all())->validate([
            'title'           => 'string|min:1|max:191',
            'description'     => 'nullable|string|max:5000',
            'visibility'      => 'in:private,public,password,shared,collaborative,hidden',
            'password'        => 'nullable|string|min:4|max:191',
            'allow_downloads' => 'bool',
            'allow_comments'  => 'bool',
            'cover_photo_id'  => 'int|min:1',
        ]);

        $changes = ['updated_at' => gmdate('Y-m-d H:i:s')];

        if (isset($data['title'])) {
            $changes['title'] = $data['title'];
            $changes['slug']  = Album::uniqueSlug((int) $album['user_id'], (string) $data['title'], (int) $album['id']);
        }

        if (array_key_exists('description', $data)) {
            $changes['description'] = $data['description'] === '' ? null : $data['description'];
        }

        if (isset($data['visibility'])) {
            $changes['visibility'] = $data['visibility'];

            // Leaving password mode must clear the stored hash, or the album
            // would silently keep an unused credential.
            if ($data['visibility'] !== 'password' && ! isset($data['password'])) {
                $changes['password_hash'] = null;
            }
        }

        if (array_key_exists('password', $data)) {
            $changes['password_hash'] = ($data['password'] === null || $data['password'] === '')
                ? null
                : PasswordHasher::hash((string) $data['password']);
        }

        $target = $changes['visibility'] ?? $album['visibility'];

        if ($target === 'password' && ($changes['password_hash'] ?? $album['password_hash']) === null) {
            throw HttpException::unprocessable('A password-protected album needs a password.');
        }

        foreach (['allow_downloads', 'allow_comments'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $changes[$flag] = (bool) $data[$flag] ? 1 : 0;
            }
        }

        if (isset($data['cover_photo_id'])) {
            // The cover must be a photo that actually belongs to this album.
            $belongs = Database::instance()->scalar(
                'SELECT COUNT(*) FROM album_photos WHERE album_id = :album_id AND photo_id = :photo_id',
                ['album_id' => (int) $album['id'], 'photo_id' => (int) $data['cover_photo_id']],
            );

            if ((int) $belongs === 0) {
                throw HttpException::unprocessable('That photo is not in this album.');
            }

            $changes['cover_photo_id'] = (int) $data['cover_photo_id'];
        }

        Database::instance()->update('albums', $changes, ['id' => (int) $album['id']]);

        $fresh = Album::find((int) $album['id']);

        return Response::json(['album' => Album::toPublicArray($fresh ?? $album)]);
    }

    public function destroy(Request $request): Response
    {
        $user  = $this->user($request);
        $album = $this->findOwned($request);

        $db  = Database::instance();
        $now = gmdate('Y-m-d H:i:s');

        $db->update('albums', [
            'deleted_at' => $now,
            'updated_at' => $now,
        ], ['id' => (int) $album['id']]);

        /*
         * Revoke any live links to it. Without this the album would keep a
         * share row pointing at a deleted subject, and a visitor would get an
         * incidental 404 rather than a deliberate revocation — and the link
         * would spring back to life if the album were ever restored.
         */
        $revoked = $db->statement(
            'UPDATE shares SET revoked_at = :now, updated_at = :now2
             WHERE subject_type = :type AND subject_id = :id AND revoked_at IS NULL',
            ['now' => $now, 'now2' => $now, 'type' => 'album', 'id' => (int) $album['id']],
        );

        Audit::record((int) $user['id'], 'album.deleted', 'album', (int) $album['id'], [
            'revoked_shares' => $revoked,
        ], $request);

        // Photos are intentionally left alone; deleting an album is not
        // deleting its contents.
        return Response::json([
            'message'         => 'Album deleted. Its photos are still in your library.'
                . ($revoked > 0 ? " {$revoked} share link(s) revoked." : ''),
            'revoked_shares'  => $revoked,
        ]);
    }

    /** Add photos to an album by public id. */
    public function addPhotos(Request $request): Response
    {
        $user  = $this->user($request);
        $album = $this->findOwned($request);

        $data = Validator::make($request->all())->validate([
            'photo_ids' => 'required|array',
        ]);

        $publicIds = array_slice(array_filter(
            (array) $data['photo_ids'],
            static fn (mixed $id): bool => is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1,
        ), 0, 500);

        if ($publicIds === []) {
            throw HttpException::unprocessable('No valid photo ids were supplied.');
        }

        $db       = Database::instance();
        $added    = 0;
        $now      = gmdate('Y-m-d H:i:s');
        $position = (int) $db->scalar(
            'SELECT COALESCE(MAX(position), 0) FROM album_photos WHERE album_id = :album_id',
            ['album_id' => (int) $album['id']],
        );

        foreach ($publicIds as $publicId) {
            $photo = Photo::findByPublicId((string) $publicId);

            // Silently skip anything the caller does not own rather than
            // leaking which ids exist.
            if ($photo === null
                || $photo['deleted_at'] !== null
                || ! Gate::ownsOrManages($user, (int) $photo['user_id'])) {
                continue;
            }

            $position++;

            $db->statement(
                'INSERT IGNORE INTO album_photos (album_id, photo_id, position, added_by, added_at)
                 VALUES (:album_id, :photo_id, :position, :added_by, :added_at)',
                [
                    'album_id' => (int) $album['id'],
                    'photo_id' => (int) $photo['id'],
                    'position' => $position,
                    'added_by' => (int) $user['id'],
                    'added_at' => $now,
                ],
            );

            $added++;
        }

        Album::recountPhotos((int) $album['id']);

        $fresh = Album::find((int) $album['id']);

        return Response::json([
            'added' => $added,
            'album' => Album::toPublicArray($fresh ?? $album),
        ]);
    }

    public function removePhoto(Request $request): Response
    {
        $album   = $this->findOwned($request);
        $publicId = (string) $request->attribute('photoId', '');

        $photo = Photo::findByPublicId($publicId);

        if ($photo === null) {
            throw HttpException::notFound('Photo not found.');
        }

        Database::instance()->delete('album_photos', [
            'album_id' => (int) $album['id'],
            'photo_id' => (int) $photo['id'],
        ]);

        Album::recountPhotos((int) $album['id']);

        return Response::json(['message' => 'Removed from the album.']);
    }

    /** Stream every ready photo in the album as a ZIP. */
    public function download(Request $request): Response
    {
        $user  = $this->user($request);
        $album = $this->findOwned($request);

        Gate::authorize((int) $user['id'], 'photo.download');

        $photos = Database::instance()->select(
            "SELECT p.* FROM photos p
             INNER JOIN album_photos ap ON ap.photo_id = p.id
             WHERE ap.album_id = :album_id AND p.deleted_at IS NULL AND p.status = 'ready'
             ORDER BY ap.position ASC, p.id ASC",
            ['album_id' => (int) $album['id']],
        );

        if ($photos === []) {
            throw HttpException::unprocessable('This album has no processed photos to download yet.');
        }

        Audit::record((int) $user['id'], 'album.downloaded', 'album', (int) $album['id'], [
            'files' => count($photos),
        ], $request);

        try {
            ZipStreamer::streamPhotos($photos, ($album['slug'] ?: 'album') . '.zip');
        } catch (\RuntimeException $e) {
            throw HttpException::unprocessable($e->getMessage());
        }

        exit;
    }

    /** Stream an arbitrary selection of the caller's photos as a ZIP. */
    public function downloadSelection(Request $request): Response
    {
        $user = $this->user($request);
        Gate::authorize((int) $user['id'], 'photo.download');

        $data = Validator::make($request->all())->validate([
            'photo_ids' => 'required|array',
        ]);

        $publicIds = array_values(array_filter(
            (array) $data['photo_ids'],
            static fn (mixed $id): bool => is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1,
        ));

        if ($publicIds === []) {
            throw HttpException::unprocessable('No valid photo ids were supplied.');
        }

        $photos = [];

        foreach ($publicIds as $publicId) {
            $photo = Photo::findByPublicId((string) $publicId);

            // Silently skip anything not theirs rather than leaking its existence.
            if ($photo === null
                || $photo['deleted_at'] !== null
                || $photo['status'] !== 'ready'
                || ! Gate::ownsOrManages($user, (int) $photo['user_id'])) {
                continue;
            }

            $photos[] = $photo;
        }

        if ($photos === []) {
            throw HttpException::unprocessable('None of those photos are available to download.');
        }

        Audit::record((int) $user['id'], 'photos.downloaded_zip', 'photo', null, [
            'files' => count($photos),
        ], $request);

        try {
            ZipStreamer::streamPhotos($photos, 'photos-' . gmdate('Y-m-d') . '.zip');
        } catch (\RuntimeException $e) {
            throw HttpException::unprocessable($e->getMessage());
        }

        exit;
    }

    private function findOwned(Request $request): array
    {
        $id    = (int) $request->attribute('id', 0);
        $album = Album::find($id);

        if ($album === null || $album['deleted_at'] !== null) {
            throw HttpException::notFound('Album not found.');
        }

        Gate::authorizeOwnership($this->user($request), (int) $album['user_id']);

        return $album;
    }

    private function user(Request $request): array
    {
        $user = $request->user();

        if ($user === null) {
            throw HttpException::unauthorized();
        }

        return $user;
    }
}
