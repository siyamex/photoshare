<?php

declare(strict_types=1);

namespace App\Core;

use App\Support\Logger;
use Throwable;

final class App
{
    private static bool $booted = false;

    /** Shared bootstrap for both the HTTP front controller and the CLI. */
    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }

        Config::load(base_path('config'), base_path());

        // Admin-panel settings (Google SSO, Spaces, SMTP) override .env.
        // Deliberately after Config::load and failure-tolerant: the app must
        // boot before the settings migration exists.
        \App\Services\Settings::overlay();

        date_default_timezone_set((string) Config::get('app.timezone', 'UTC'));
        mb_internal_encoding('UTF-8');

        // In production we never leak stack traces to the response body; the
        // handler below still records them to storage/logs.
        $debug = (bool) Config::get('app.debug', false);
        ini_set('display_errors', $debug ? '1' : '0');
        ini_set('log_errors', '1');
        error_reporting(E_ALL);

        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if ((error_reporting() & $severity) === 0) {
                return false;
            }

            throw new \ErrorException($message, 0, $severity, $file, $line);
        });

        self::$booted = true;
    }

    public static function handleHttp(): void
    {
        self::boot();

        $request = Request::capture();

        try {
            $router = new Router();
            (require base_path('routes/web.php'))($router);
            (require base_path('routes/api.php'))($router);

            $response = $router->dispatch($request);
        } catch (HttpException $e) {
            $response = self::renderHttpException($e, $request);
        } catch (Throwable $e) {
            Logger::exception($e, ['path' => $request->path, 'method' => $request->method]);
            $response = self::renderServerError($e, $request);
        }

        self::applySecurityHeaders($response)->send();
    }

    private static function renderHttpException(HttpException $e, Request $request): Response
    {
        $payload = ['message' => $e->getMessage()];

        if ($e->errors !== []) {
            $payload['errors'] = $e->errors;
        }

        $response = $request->wantsJson()
            ? Response::json($payload, $e->status)
            : self::errorPage($e->status, $e->getMessage());

        foreach ($e->headers as $name => $value) {
            $response->header($name, $value);
        }

        return $response;
    }

    private static function renderServerError(Throwable $e, Request $request): Response
    {
        $debug = (bool) Config::get('app.debug', false);

        if ($request->wantsJson()) {
            return Response::json($debug
                ? [
                    'message'   => $e->getMessage(),
                    'exception' => $e::class,
                    'file'      => $e->getFile() . ':' . $e->getLine(),
                    'trace'     => array_slice(explode("\n", $e->getTraceAsString()), 0, 20),
                ]
                : ['message' => 'Server error.'], 500);
        }

        return self::errorPage(500, $debug ? $e->getMessage() : 'Something went wrong on our side.');
    }

    private static function errorPage(int $status, string $message): Response
    {
        try {
            return Response::view('errors.generic', [
                'status'  => $status,
                'message' => $message,
            ], $status);
        } catch (Throwable) {
            // The error page itself failed — fall back to plain text.
            return Response::make($status . ' ' . $message, $status)
                ->header('Content-Type', 'text/plain; charset=utf-8');
        }
    }

    private static function applySecurityHeaders(Response $response): Response
    {
        $csp = implode('; ', [
            "default-src 'self'",
            // Alpine.js evaluates its x- attribute expressions, which needs
            // unsafe-eval. Tailwind and PhotoSwipe are served from /assets.
            "script-src 'self' 'unsafe-eval'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob: https:",
            "media-src 'self' blob: https:",
            "font-src 'self' data:",
            "connect-src 'self' https:",
            "frame-ancestors 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "object-src 'none'",
        ]);

        return $response
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('X-Frame-Options', 'DENY')
            ->header('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->header('Cross-Origin-Opener-Policy', 'same-origin')
            ->header('Permissions-Policy', 'geolocation=(), microphone=(), camera=()')
            ->header('Content-Security-Policy', $csp);
    }
}
