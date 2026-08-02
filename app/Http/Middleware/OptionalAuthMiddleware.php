<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\Jwt;
use App\Core\Request;
use App\Core\Response;
use App\Models\User;
use Throwable;

/**
 * Populates the user when a valid token is present but never rejects the
 * request. Used on pages that render differently for guests (public albums,
 * the landing page) without forcing a login.
 */
final class OptionalAuthMiddleware implements Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        $token = $request->bearerToken() ?? ($request->cookies['access_token'] ?? null);

        if (is_string($token) && $token !== '') {
            try {
                $claims = Jwt::verify($token);
                $user   = User::find((int) ($claims['sub'] ?? 0));

                if ($user !== null && ($user['status'] ?? '') === 'active') {
                    $request->setAttribute('user', $user);
                    $request->setAttribute('claims', $claims);
                }
            } catch (Throwable) {
                // An expired or malformed token simply means "treat as guest".
            }
        }

        return $next($request);
    }
}
