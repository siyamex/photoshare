<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Audit;
use App\Auth\AuthService;
use App\Auth\PasswordHasher;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Models\User;
use App\Services\ImageProcessor;
use App\Services\MediaTypes;
use App\Services\StorageFactory;

/** The signed-in user's own account: profile, password, avatar. */
final class ProfileController
{
    public function update(Request $request): Response
    {
        $user = $this->user($request);

        $data = Validator::make($request->all())->validate([
            'name'    => 'string|min:2|max:120',
            'bio'     => 'nullable|string|max:500',
            'website' => 'nullable|url|max:255',
            'locale'  => 'in:en,dv',
            'theme'   => 'in:system,light,dark',
        ]);

        $changes = ['updated_at' => gmdate('Y-m-d H:i:s')];

        foreach (['name', 'locale', 'theme'] as $field) {
            if (isset($data[$field])) {
                $changes[$field] = $data[$field];
            }
        }

        foreach (['bio', 'website'] as $field) {
            if (array_key_exists($field, $data)) {
                $changes[$field] = $data[$field] === '' ? null : $data[$field];
            }
        }

        if (count($changes) === 1) {
            throw HttpException::unprocessable('Nothing to update.');
        }

        Database::instance()->update('users', $changes, ['id' => (int) $user['id']]);

        $fresh = User::find((int) $user['id']);

        return Response::json(['user' => User::toPublicArray($fresh ?? $user)]);
    }

    /** Requires the current password; rotates every session afterwards. */
    public function changePassword(Request $request): Response
    {
        $user = $this->user($request);

        $data = Validator::make($request->all())->validate([
            'current_password' => 'required|string|max:1024',
            'password'         => 'required|password|confirmed',
        ]);

        $hash = (string) ($user['password_hash'] ?? '');

        if ($hash === '' || ! PasswordHasher::verify((string) $data['current_password'], $hash)) {
            throw HttpException::unprocessable('Your current password is incorrect.', [
                'current_password' => ['Your current password is incorrect.'],
            ]);
        }

        User::updatePasswordHash((int) $user['id'], PasswordHasher::hash((string) $data['password']));

        // Old refresh tokens die; fresh ones are issued so THIS device stays in.
        $auth = new AuthService();
        $auth->logoutAllDevices((int) $user['id']);

        Audit::record((int) $user['id'], 'user.password_changed', 'user', (int) $user['id'], [], $request);

        $result = $auth->refreshlessLogin(User::find((int) $user['id']) ?? $user, $request);

        return Response::json([
            'message' => 'Password changed. Other devices have been signed out.',
            'tokens'  => $result['tokens'],
        ])
            ->cookie('access_token', (string) $result['tokens']['access_token'], (int) $result['tokens']['expires_in'])
            ->cookie('refresh_token', (string) $result['tokens']['refresh_token'], 2592000, true, 'Strict');
    }

    /**
     * Avatar upload: small multipart POST, processed synchronously (no queue)
     * because a 256px square is sub-second work.
     */
    public function avatar(Request $request): Response
    {
        $user = $this->user($request);
        $file = $request->files['avatar'] ?? null;

        if (! is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw HttpException::badRequest('No avatar file was uploaded.');
        }

        if ((int) $file['size'] > 5 * 1024 * 1024) {
            throw HttpException::payloadTooLarge('Avatars are limited to 5 MB.');
        }

        if (! is_uploaded_file((string) $file['tmp_name'])) {
            throw HttpException::badRequest('Malformed upload.');
        }

        $work = storage_path('tmp/avatar-' . bin2hex(random_bytes(6)));

        if (! @mkdir($work, 0775, true) && ! is_dir($work)) {
            throw new \RuntimeException('Cannot create a work directory.');
        }

        try {
            $local = $work . DIRECTORY_SEPARATOR . 'in';

            if (! move_uploaded_file((string) $file['tmp_name'], $local)) {
                throw new \RuntimeException('Failed to accept the upload.');
            }

            $type = MediaTypes::sniff($local, (string) $file['name']);

            // Fast web formats only — a RAW avatar is nobody's use case.
            if (! in_array($type['key'], ['jpeg', 'png', 'webp', 'gif'], true)) {
                throw HttpException::unprocessable('Avatars must be JPEG, PNG, WebP or GIF.');
            }

            $dimensions = ImageProcessor::assertWithinLimits($local, $type['key']);

            $result = ImageProcessor::derive(
                $local,
                $type['key'],
                ['name' => 'avatar', 'width' => 256, 'square' => true, 'quality' => 82],
                'webp',
                $work,
                $dimensions,
            );

            if ($result === null) {
                throw new \RuntimeException('Could not process the avatar.');
            }

            $key = sprintf('users/%d/avatar_%s.webp', (int) $user['id'], bin2hex(random_bytes(6)));
            StorageFactory::make()->putFile($key, $result['path'], 'image/webp', true);

            // Replace, then delete the previous object.
            $old = (string) ($user['avatar_path'] ?? '');

            Database::instance()->update('users', [
                'avatar_path' => $key,
                'updated_at'  => gmdate('Y-m-d H:i:s'),
            ], ['id' => (int) $user['id']]);

            if ($old !== '') {
                StorageFactory::make()->delete($old);
            }

            $fresh = User::find((int) $user['id']);

            return Response::json(['user' => User::toPublicArray($fresh ?? $user)]);
        } finally {
            foreach (glob($work . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($work);
        }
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
