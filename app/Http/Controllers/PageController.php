<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\GoogleOAuth;
use App\Core\Config;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Http\Middleware\Gate;
use App\Models\User;
use App\Services\MediaTypes;

final class PageController
{
    public function landing(Request $request): Response
    {
        if ($request->user() !== null) {
            return Response::redirect(self::url('/photos'));
        }

        return Response::redirect(self::url('/login'));
    }

    public function login(Request $request): Response
    {
        if ($request->user() !== null) {
            return Response::redirect(self::url('/photos'));
        }

        return Response::view('auth.login', [
            'googleEnabled' => GoogleOAuth::configured(),
            'error'         => null,
            'verified'      => $request->bool('verified'),
        ]);
    }

    /** Form target of the emailed reset link. */
    public function resetPassword(Request $request): Response
    {
        return Response::view('auth.reset', [
            'token' => $request->string('token'),
        ]);
    }

    public function settings(Request $request): Response
    {
        $user = $request->user();

        if ($user === null) {
            return Response::redirect(self::url('/login'));
        }

        return Response::view('settings', [
            'user'     => User::toPublicArray($user),
            'appUrl'   => self::url(''),
            'apiBase'  => self::url('/api'),
            'canAdmin' => Gate::allows((int) $user['id'], 'user.manage'),
        ]);
    }

    public function register(Request $request): Response
    {
        if ($request->user() !== null) {
            return Response::redirect(self::url('/photos'));
        }

        return Response::view('auth.register', [
            'googleEnabled' => GoogleOAuth::configured(),
        ]);
    }

    /** The library shell; photo data is fetched by the client from /api. */
    public function library(Request $request): Response
    {
        $user = $request->user();

        if ($user === null) {
            return Response::redirect(self::url('/login'));
        }

        $view = (string) ($request->attribute('view') ?? 'photos');

        return Response::view('library', [
            'user'       => User::toPublicArray($user),
            'view'       => $view,
            'accept'     => MediaTypes::acceptAttribute(),
            'apiBase'    => self::url('/api'),
            'appUrl'     => self::url(''),
            'canAdmin'   => Gate::allows((int) $user['id'], 'user.manage'),
            'maxBytes'   => (int) (($user['max_upload_bytes'] ?? 0) > 0
                ? $user['max_upload_bytes']
                : Config::get('media.max_upload_bytes')),
            'chunkSize'  => (int) Config::get('storage.chunks.max_chunk_size'),
        ]);
    }

    /** The admin panel shell; data comes from /api/admin/*. */
    public function admin(Request $request): Response
    {
        $user = $request->user();

        if ($user === null) {
            return Response::redirect(self::url('/login'));
        }

        if (! Gate::allows((int) $user['id'], 'user.manage')) {
            throw HttpException::forbidden('The admin panel requires an administrator account.');
        }

        return Response::view('admin', [
            'user'           => User::toPublicArray($user),
            'canAssignRoles' => Gate::allows((int) $user['id'], 'role.assign'),
            'canSystem'      => Gate::allows((int) $user['id'], 'system.manage'),
            'appUrl'         => self::url(''),
            'apiBase'        => self::url('/api'),
        ]);
    }

    private static function url(string $path): string
    {
        return rtrim((string) Config::get('app.url', ''), '/') . $path;
    }
}
