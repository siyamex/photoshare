<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\Jwt;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Models\User;

/**
 * Requires a valid access token, taken from the Authorization header or, for
 * browser page loads, the httpOnly access_token cookie.
 */
final class AuthMiddleware implements Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        $token = $request->bearerToken() ?? ($request->cookies['access_token'] ?? null);

        if (! is_string($token) || $token === '') {
            throw HttpException::unauthorized('Authentication required.');
        }

        $claims = Jwt::verify($token);
        $userId = (int) ($claims['sub'] ?? 0);

        if ($userId <= 0) {
            throw HttpException::unauthorized('Token is missing a subject.');
        }

        // The token is only a claim about identity; authorisation state such as
        // status and role is re-read from the database on every request so a
        // suspension takes effect immediately rather than at token expiry.
        $user = User::find($userId);

        if ($user === null) {
            throw HttpException::unauthorized('Account no longer exists.');
        }

        if (($user['status'] ?? '') !== 'active') {
            throw HttpException::forbidden('This account is not active.');
        }

        $request->setAttribute('user', $user);
        $request->setAttribute('claims', $claims);

        return $next($request);
    }
}
