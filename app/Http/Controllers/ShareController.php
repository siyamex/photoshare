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
use App\Models\Share;

/** Authenticated management of share links. Public delivery lives in PublicShareController. */
final class ShareController
{
    public function index(Request $request): Response
    {
        $user = $this->user($request);

        $rows = Database::instance()->select(
            'SELECT * FROM shares WHERE user_id = :user_id ORDER BY id DESC LIMIT 200',
            ['user_id' => (int) $user['id']],
        );

        return Response::json([
            'shares' => array_map(
                static fn (array $share): array => Share::toPublicArray($share, Share::subjectTitle($share)),
                $rows,
            ),
        ]);
    }

    public function store(Request $request): Response
    {
        $user = $this->user($request);
        Gate::authorize((int) $user['id'], 'album.share');

        $data = Validator::make($request->all())->validate([
            'type'            => 'required|in:album,photo',
            'id'              => 'required|string|max:64',
            'allow_download'  => 'bool',
            'allow_favorites' => 'bool',
            'password'        => 'string|min:4|max:191',
            'expires_days'    => 'int|min:1|max:365',
        ]);

        // Resolve and own-check the subject. Photos come in by public_id,
        // albums by numeric id — matching what each API exposes elsewhere.
        if ($data['type'] === 'photo') {
            $photo = Photo::findByPublicId((string) $data['id']);

            if ($photo === null || $photo['deleted_at'] !== null) {
                throw HttpException::notFound('Photo not found.');
            }

            Gate::authorizeOwnership($user, (int) $photo['user_id']);
            $subjectId = (int) $photo['id'];
        } else {
            $album = Album::find((int) $data['id']);

            if ($album === null || $album['deleted_at'] !== null) {
                throw HttpException::notFound('Album not found.');
            }

            Gate::authorizeOwnership($user, (int) $album['user_id']);
            $subjectId = (int) $album['id'];
        }

        $shareId = Share::create([
            'user_id'         => (int) $user['id'],
            'subject_type'    => $data['type'],
            'subject_id'      => $subjectId,
            'allow_download'  => ($data['allow_download'] ?? true) ? 1 : 0,
            'allow_favorites' => ($data['allow_favorites'] ?? true) ? 1 : 0,
            'password_hash'  => isset($data['password']) ? PasswordHasher::hash((string) $data['password']) : null,
            'expires_at'     => isset($data['expires_days'])
                ? gmdate('Y-m-d H:i:s', time() + (int) $data['expires_days'] * 86400)
                : null,
        ]);

        Audit::record((int) $user['id'], 'share.created', $data['type'], $subjectId, [
            'share_id' => $shareId,
        ], $request);

        $share = Share::find($shareId);

        return Response::json(['share' => Share::toPublicArray($share ?? [], Share::subjectTitle($share ?? []))], 201);
    }

    /**
     * What the clients picked, for the photographer.
     *
     * Grouped two ways because both questions get asked: which photos are
     * wanted (ranked by how many people picked them), and what each individual
     * client chose.
     */
    public function favorites(Request $request): Response
    {
        $user  = $this->user($request);
        $share = Share::find((int) $request->attribute('id', 0));

        if ($share === null) {
            throw HttpException::notFound('Share not found.');
        }

        Gate::authorizeOwnership($user, (int) $share['user_id']);

        $db = Database::instance();

        $rows = $db->select(
            'SELECT f.visitor_id, f.visitor_name, f.created_at, p.id AS photo_id, p.public_id
             FROM share_favorites f
             INNER JOIN photos p ON p.id = f.photo_id
             WHERE f.share_id = :share_id AND p.deleted_at IS NULL
             ORDER BY f.created_at ASC',
            ['share_id' => (int) $share['id']],
        );

        if ($rows === []) {
            return Response::json([
                'share'   => Share::toPublicArray($share, Share::subjectTitle($share)),
                'photos'  => [],
                'clients' => [],
                'total'   => 0,
            ]);
        }

        // Hydrate each distinct photo once, with its derivatives, so the UI can
        // render thumbnails without a second round trip.
        $photoIds    = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['photo_id'], $rows)));
        $derivatives = Photo::derivativesFor($photoIds);

        $photos  = [];
        $clients = [];

        foreach ($rows as $row) {
            $publicId = (string) $row['public_id'];

            if (! isset($photos[$publicId])) {
                $photo = Photo::find((int) $row['photo_id']);

                $photos[$publicId] = [
                    'photo'   => $photo === null ? null : Photo::toPublicArray($photo, $derivatives[(int) $row['photo_id']] ?? []),
                    'count'   => 0,
                    'pickers' => [],
                ];
            }

            $photos[$publicId]['count']++;

            // Unnamed clients are shown by a short handle rather than a raw id.
            $who = $row['visitor_name'] !== null && $row['visitor_name'] !== ''
                ? (string) $row['visitor_name']
                : 'Guest ' . strtoupper(substr((string) $row['visitor_id'], 0, 4));

            $photos[$publicId]['pickers'][] = $who;

            $clients[(string) $row['visitor_id']] ??= [
                'name'     => $who,
                'named'    => $row['visitor_name'] !== null && $row['visitor_name'] !== '',
                'count'    => 0,
                'photos'   => [],
                'first_at' => $row['created_at'],
            ];

            $clients[(string) $row['visitor_id']]['count']++;
            $clients[(string) $row['visitor_id']]['photos'][] = $publicId;
        }

        // Most-wanted first — that is the question a photographer actually has.
        uasort($photos, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return Response::json([
            'share'   => Share::toPublicArray($share, Share::subjectTitle($share)),
            'photos'  => array_values($photos),
            'clients' => array_values($clients),
            'total'   => count($rows),
        ]);
    }

    public function destroy(Request $request): Response
    {
        $user  = $this->user($request);
        $share = Share::find((int) $request->attribute('id', 0));

        if ($share === null) {
            throw HttpException::notFound('Share not found.');
        }

        Gate::authorizeOwnership($user, (int) $share['user_id']);

        Database::instance()->update('shares', [
            'revoked_at' => gmdate('Y-m-d H:i:s'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['id' => (int) $share['id']]);

        Audit::record((int) $user['id'], 'share.revoked', (string) $share['subject_type'], (int) $share['subject_id'], [
            'share_id' => (int) $share['id'],
        ], $request);

        return Response::json(['message' => 'Share link revoked.']);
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
