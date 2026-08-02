<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;

/**
 * Double-submit CSRF for the cookie-authed API.
 *
 * The XSRF-TOKEN cookie (set at login, JS-readable) must be echoed back in
 * the X-XSRF-TOKEN header on every state-changing request. A cross-site page
 * can make the browser SEND our cookies but can never READ them, so it can't
 * forge the header. Requests authenticated with an Authorization: Bearer
 * header are exempt — a header can't be attached cross-site at all.
 */
final class CsrfMiddleware implements Middleware
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function handle(Request $request, callable $next): Response
    {
        if (in_array($request->method, self::SAFE_METHODS, true)) {
            return $next($request);
        }

        // Explicit Bearer auth is not cookie-driven; CSRF does not apply.
        if ($request->bearerToken() !== null) {
            return $next($request);
        }

        $cookie = (string) ($request->cookies['XSRF-TOKEN'] ?? '');

        /*
         * The header is the normal channel. A plain <form> POST cannot set
         * headers, so a `_csrf` field is accepted too — equally safe, because
         * the defence rests on the attacker being unable to READ the cookie,
         * not on where the echoed value is carried.
         */
        $header = (string) ($request->header('x-xsrf-token') ?? '');

        if ($header === '') {
            $header = (string) ($request->input('_csrf') ?? '');
        }

        if ($cookie === '' || $header === '' || ! hash_equals($cookie, $header)) {
            // 403 rather than the Laravel-style 419: Apache/mod_php cannot
            // emit non-standard status codes and degrades them to 500.
            throw HttpException::forbidden('CSRF token mismatch. Refresh the page and try again.');
        }

        return $next($request);
    }
}
