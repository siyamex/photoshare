<?php

declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PublicShareController;
use App\Http\Middleware\OptionalAuthMiddleware;
use App\Http\Middleware\ThrottleAuth;
use App\Http\Middleware\ThrottleShare;

return static function (Router $router): void {
    $optional = [OptionalAuthMiddleware::class];

    // Container/load-balancer probes. No auth, no rate limit — a throttled
    // health check would take the whole service down under load.
    $router->get('/healthz', [HealthController::class, 'live']);
    $router->get('/readyz',  [HealthController::class, 'ready']);

    $router->get('/',         [PageController::class, 'landing'],  $optional);
    $router->get('/login',    [PageController::class, 'login'],    $optional);
    $router->get('/register', [PageController::class, 'register'],  $optional);

    // Emailed links.
    $router->get('/verify-email',   [AuthController::class, 'verifyEmail']);
    $router->get('/reset-password', [PageController::class, 'resetPassword']);

    // The signed-in user's own settings page.
    $router->get('/settings', [PageController::class, 'settings'], $optional);

    // The library shell. Each view renders the same SPA-ish page with a
    // different initial filter.
    foreach (['photos', 'albums', 'favorites', 'videos', 'places', 'shared', 'trash', 'search'] as $view) {
        $router->get('/' . $view, static function (App\Core\Request $request) use ($view) {
            $request->setAttribute('view', $view);

            return (new PageController())->library($request);
        }, $optional);
    }

    // Google OAuth round trip. Throttled because the callback does real work.
    $router->get('/auth/google',          [AuthController::class, 'googleRedirect'], [ThrottleAuth::class]);
    $router->get('/auth/google/callback', [AuthController::class, 'googleCallback'], [ThrottleAuth::class]);

    $router->post('/logout', [AuthController::class, 'logout'], $optional);

    // Super admin / admin panel (permission is checked in the controller so
    // unauthenticated visitors get a login redirect, not a bare 401).
    $router->get('/admin', [PageController::class, 'admin'], $optional);

    // Public share links — anonymous by design; the token is the capability.
    // Unlock uses its own throttle bucket, not the login one.
    $router->get('/s/{token:slug}',                [PublicShareController::class, 'show']);
    $router->post('/s/{token:slug}',               [PublicShareController::class, 'unlock'], [ThrottleShare::class]);
    $router->get('/s/{token:slug}/dl/{publicId}',  [PublicShareController::class, 'download']);
    $router->get('/s/{token:slug}/download-all',   [PublicShareController::class, 'downloadAll']);

    // Client proofing: pick favourites without an account. Throttled on the
    // share bucket so a rapid picker cannot be mistaken for an attack.
    $router->get('/s/{token:slug}/favorites',  [PublicShareController::class, 'favorites']);
    $router->post('/s/{token:slug}/favorites/{publicId}', [PublicShareController::class, 'toggleFavorite'], [ThrottleShare::class]);
    $router->post('/s/{token:slug}/who',       [PublicShareController::class, 'nameVisitor'], [ThrottleShare::class]);

    // Signed object delivery for the local storage driver only.
    $router->get('/media', [MediaController::class, 'show']);
};
