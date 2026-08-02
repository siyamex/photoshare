<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\AuthService;
use App\Auth\PasswordHasher;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Models\Photo;
use App\Models\Share;
use App\Services\StorageFactory;
use App\Services\ZipStreamer;

/**
 * Anonymous share-link delivery: /s/{token}.
 *
 * No session, no account. The token is the capability; a password (checked
 * against a per-share HMAC cookie) and an expiry can narrow it further.
 */
final class PublicShareController
{
    public function show(Request $request): Response
    {
        $share = $this->usableShare($request);

        if ($this->locked($request, $share)) {
            return Response::view('shares.password', [
                'share' => $share,
                'error' => null,
            ]);
        }

        $title = Share::subjectTitle($share);

        // Only a vanished subject is a 404. An album that merely has no ready
        // photos yet still renders — otherwise sharing a new/empty album looks
        // like a broken link, which is exactly the wrong signal to send.
        if ($title === null) {
            throw HttpException::notFound('This link has nothing to show any more.');
        }

        $photos = Share::photos($share);

        Share::recordView((int) $share['id']);

        $items = array_map(
            static fn (array $photo): array => Photo::toPublicArray(
                $photo,
                Photo::derivatives((int) $photo['id']),
            ),
            $photos,
        );

        $owner = Database::instance()->selectOne(
            'SELECT name FROM users WHERE id = :id',
            ['id' => (int) $share['user_id']],
        );

        return Response::view('shares.show', [
            'share'  => $share,
            'title'  => $title,
            'owner'  => (string) ($owner['name'] ?? ''),
            'photos' => $items,
        ]);
    }

    /** POST with the password: sets the unlock cookie and reloads. */
    public function unlock(Request $request): Response
    {
        $share = $this->usableShare($request);

        if ($share['password_hash'] === null) {
            return Response::redirect(Share::url($share));
        }

        $password = $request->string('password');

        if ($password === '' || ! PasswordHasher::verify($password, (string) $share['password_hash'])) {
            // Small fixed delay blunts online guessing without a lockout table.
            usleep(400_000);

            return Response::view('shares.password', [
                'share' => $share,
                'error' => 'That password is incorrect.',
            ], 401);
        }

        // Session cookie (no Max-Age): closing the browser re-locks the share.
        return Response::redirect(Share::url($share))
            ->cookie(Share::unlockCookieName($share), Share::unlockCookieValue($share));
    }

    /** Redirect to a short-lived signed URL for the original. */
    public function download(Request $request): Response
    {
        $share = $this->usableShare($request);

        if ($this->locked($request, $share)) {
            throw HttpException::unauthorized('This share is password protected.');
        }

        if (! (bool) $share['allow_download']) {
            throw HttpException::forbidden('Downloads are disabled for this share.');
        }

        $photo = $this->coveredPhoto($share, (string) $request->attribute('publicId', ''));

        Share::recordDownload((int) $share['id']);
        Database::instance()->statement(
            'UPDATE photos SET downloads_count = downloads_count + 1 WHERE id = :id',
            ['id' => (int) $photo['id']],
        );

        return Response::redirect(StorageFactory::make()->signedUrl((string) $photo['storage_key']));
    }

    /**
     * Toggle a client's favourite. Anonymous: the visitor is identified by a
     * cookie this endpoint issues on first use.
     */
    public function toggleFavorite(Request $request): Response
    {
        $share = $this->usableShare($request);

        if ($this->locked($request, $share)) {
            throw HttpException::unauthorized('This share is password protected.');
        }

        if (! (bool) ($share['allow_favorites'] ?? true)) {
            throw HttpException::forbidden('Picking favourites is turned off for this gallery.');
        }

        $photo = $this->coveredPhoto($share, (string) $request->attribute('publicId', ''));

        [$visitorId, $isNew] = $this->visitorId($request);

        $name = $request->string('name');
        $name = $name === '' ? null : mb_substr($name, 0, 80);

        $result = Share::toggleFavorite($share, (int) $photo['id'], $visitorId, $name);

        if ($name !== null) {
            Share::nameVisitor($share, $visitorId, $name);
        }

        $response = Response::json($result);

        // Persist the identity for a year so a client can come back to their
        // picks. httpOnly: the page never needs to read it.
        if ($isNew) {
            $response->cookie(Share::visitorCookieName(), $visitorId, 31536000);
        }

        return $response;
    }

    /** This visitor's picks, so the gallery can restore state on reload. */
    public function favorites(Request $request): Response
    {
        $share = $this->usableShare($request);

        if ($this->locked($request, $share)) {
            throw HttpException::unauthorized('This share is password protected.');
        }

        [$visitorId, $isNew] = $this->visitorId($request);

        $response = Response::json([
            'favorites' => Share::visitorFavorites($share, $visitorId),
            'counts'    => Share::favoriteCounts($share),
        ]);

        if ($isNew) {
            $response->cookie(Share::visitorCookieName(), $visitorId, 31536000);
        }

        return $response;
    }

    /** Record who this visitor is, applied to everything they have picked. */
    public function nameVisitor(Request $request): Response
    {
        $share = $this->usableShare($request);

        if ($this->locked($request, $share)) {
            throw HttpException::unauthorized('This share is password protected.');
        }

        $name = trim($request->string('name'));

        if ($name === '') {
            throw HttpException::unprocessable('Please give a name.');
        }

        [$visitorId, $isNew] = $this->visitorId($request);

        Share::nameVisitor($share, $visitorId, mb_substr($name, 0, 80));

        $response = Response::json(['name' => mb_substr($name, 0, 80)]);

        if ($isNew) {
            $response->cookie(Share::visitorCookieName(), $visitorId, 31536000);
        }

        return $response;
    }

    /**
     * The visitor's id from their cookie, or a fresh one.
     *
     * @return array{0:string,1:bool} the id, and whether it must be set
     */
    private function visitorId(Request $request): array
    {
        $existing = $request->cookies[Share::visitorCookieName()] ?? null;

        if (Share::isValidVisitorId(is_string($existing) ? $existing : null)) {
            return [(string) $existing, false];
        }

        return [AuthService::uuid4(), true];
    }

    /** Resolve a photo and confirm this share actually covers it. */
    private function coveredPhoto(array $share, string $publicId): array
    {
        $photo = Photo::findByPublicId($publicId);

        if ($photo === null || $photo['deleted_at'] !== null) {
            throw HttpException::notFound('Photo not found.');
        }

        $covered = $share['subject_type'] === 'photo'
            ? (int) $share['subject_id'] === (int) $photo['id']
            : (int) Database::instance()->scalar(
                'SELECT COUNT(*) FROM album_photos WHERE album_id = :album_id AND photo_id = :photo_id',
                ['album_id' => (int) $share['subject_id'], 'photo_id' => (int) $photo['id']],
            ) === 1;

        if (! $covered) {
            throw HttpException::notFound('Photo not found.');
        }

        return $photo;
    }

    /** Download everything in the share as a single ZIP. */
    public function downloadAll(Request $request): Response
    {
        $share = $this->usableShare($request);

        if ($this->locked($request, $share)) {
            throw HttpException::unauthorized('This share is password protected.');
        }

        if (! (bool) $share['allow_download']) {
            throw HttpException::forbidden('Downloads are disabled for this share.');
        }

        $photos = Share::photos($share);

        if ($photos === []) {
            throw HttpException::unprocessable('There is nothing to download yet.');
        }

        Share::recordDownload((int) $share['id']);

        $name = Share::subjectTitle($share) ?? 'photos';

        try {
            ZipStreamer::streamPhotos($photos, $name . '.zip');
        } catch (\RuntimeException $e) {
            throw HttpException::unprocessable($e->getMessage());
        }

        exit;
    }

    private function usableShare(Request $request): array
    {
        $share = Share::findByToken((string) $request->attribute('token', ''));

        if ($share === null || $share['revoked_at'] !== null) {
            throw HttpException::notFound('This link does not exist or has been revoked.');
        }

        if (! Share::isUsable($share)) {
            throw new HttpException(410, 'This link has expired.');
        }

        return $share;
    }

    private function locked(Request $request, array $share): bool
    {
        if ($share['password_hash'] === null) {
            return false;
        }

        $cookie = (string) ($request->cookies[Share::unlockCookieName($share)] ?? '');

        return $cookie === '' || ! hash_equals(Share::unlockCookieValue($share), $cookie);
    }
}
