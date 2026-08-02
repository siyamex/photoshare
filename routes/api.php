<?php

declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AlbumController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\PhotoController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ShareController;
use App\Http\Controllers\UploadController;
use App\Http\Middleware\AuthMiddleware;
use App\Http\Middleware\CsrfMiddleware;
use App\Http\Middleware\RequireAuditView;
use App\Http\Middleware\RequireSystemManage;
use App\Http\Middleware\RequireUserManage;
use App\Http\Middleware\ThrottleApi;
use App\Http\Middleware\ThrottleAuth;
use App\Http\Middleware\ThrottleUpload;

return static function (Router $router): void {
    $router->group('/api', [], static function (Router $router): void {
        // ---- Public auth endpoints -----------------------------------------
        $router->group('/auth', [ThrottleAuth::class], static function (Router $router): void {
            $router->post('/register',      [AuthController::class, 'register']);
            $router->post('/login',         [AuthController::class, 'login']);
            $router->post('/refresh',       [AuthController::class, 'refresh']);
            $router->post('/logout',        [AuthController::class, 'logout']);
            $router->post('/forgot',        [AuthController::class, 'forgot']);
            $router->post('/reset',         [AuthController::class, 'reset']);
            $router->post('/verify/resend', [AuthController::class, 'resendVerification']);
        });

        // ---- Authenticated -------------------------------------------------
        // CSRF runs first (cheap) and only bites cookie-authed mutations.
        $authenticated = [CsrfMiddleware::class, AuthMiddleware::class, ThrottleApi::class];

        $router->get('/me',          [AuthController::class, 'me'],        $authenticated);
        $router->post('/logout-all', [AuthController::class, 'logoutAll'], $authenticated);

        // ---- Own profile ---------------------------------------------------
        $router->patch('/profile',         [ProfileController::class, 'update'],         $authenticated);
        $router->post('/profile/password', [ProfileController::class, 'changePassword'], $authenticated);
        $router->post('/profile/avatar',   [ProfileController::class, 'avatar'],         $authenticated);

        // Uploads get their own, much higher, rate limit: a 200-photo import is
        // hundreds of legitimate chunk requests per minute.
        $upload = [CsrfMiddleware::class, AuthMiddleware::class, ThrottleUpload::class];

        $router->get('/uploads/config',              [UploadController::class, 'config'],   $upload);
        $router->post('/uploads',                    [UploadController::class, 'init'],     $upload);
        $router->get('/uploads/{uploadId}',          [UploadController::class, 'status'],   $upload);
        $router->put('/uploads/{uploadId}/chunks/{index:int}', [UploadController::class, 'chunk'], $upload);
        $router->post('/uploads/{uploadId}/complete', [UploadController::class, 'complete'], $upload);
        $router->delete('/uploads/{uploadId}',       [UploadController::class, 'abort'],    $upload);

        // ---- Photos --------------------------------------------------------
        $router->get('/photos',                  [PhotoController::class, 'index'],    $authenticated);
        $router->get('/photos/stats',            [PhotoController::class, 'stats'],    $authenticated);
        $router->get('/photos/cameras',          [PhotoController::class, 'cameras'],  $authenticated);
        $router->get('/photos/{publicId}',       [PhotoController::class, 'show'],     $authenticated);
        $router->get('/photos/{publicId}/original', [PhotoController::class, 'original'], $authenticated);
        $router->patch('/photos/{publicId}',     [PhotoController::class, 'update'],   $authenticated);
        $router->delete('/photos/{publicId}',    [PhotoController::class, 'destroy'],  $authenticated);
        $router->post('/photos/{publicId}/restore',   [PhotoController::class, 'restore'],   $authenticated);
        $router->post('/photos/{publicId}/reprocess', [PhotoController::class, 'reprocess'], $authenticated);
        $router->delete('/photos/{publicId}/force',   [PhotoController::class, 'forceDestroy'], $authenticated);

        // ---- Albums --------------------------------------------------------
        $router->get('/albums',              [AlbumController::class, 'index'],   $authenticated);
        $router->post('/albums',             [AlbumController::class, 'store'],   $authenticated);
        $router->get('/albums/{id:int}',     [AlbumController::class, 'show'],    $authenticated);
        $router->patch('/albums/{id:int}',   [AlbumController::class, 'update'],  $authenticated);
        $router->delete('/albums/{id:int}',  [AlbumController::class, 'destroy'], $authenticated);
        $router->post('/albums/{id:int}/photos', [AlbumController::class, 'addPhotos'], $authenticated);
        $router->delete('/albums/{id:int}/photos/{photoId}', [AlbumController::class, 'removePhoto'], $authenticated);

        // ZIP downloads. GET so the browser can navigate straight to them.
        $router->get('/albums/{id:int}/download', [AlbumController::class, 'download'], $authenticated);
        $router->post('/photos/download',         [AlbumController::class, 'downloadSelection'], $authenticated);

        // ---- Share links ---------------------------------------------------
        $router->get('/shares',             [ShareController::class, 'index'],   $authenticated);
        $router->post('/shares',            [ShareController::class, 'store'],   $authenticated);
        $router->delete('/shares/{id:int}', [ShareController::class, 'destroy'], $authenticated);
        $router->get('/shares/{id:int}/favorites', [ShareController::class, 'favorites'], $authenticated);

        // ---- Admin ---------------------------------------------------------
        $admin = [CsrfMiddleware::class, AuthMiddleware::class, ThrottleApi::class, RequireUserManage::class];

        $router->get('/admin/overview',                    [AdminController::class, 'overview'],      $admin);
        $router->get('/admin/users',                       [AdminController::class, 'users'],         $admin);
        $router->post('/admin/users',                      [AdminController::class, 'createUser'],    $admin);
        $router->patch('/admin/users/{id:int}',            [AdminController::class, 'updateUser'],    $admin);
        $router->post('/admin/users/{id:int}/reset-password', [AdminController::class, 'resetPassword'], $admin);
        $router->delete('/admin/users/{id:int}',           [AdminController::class, 'deleteUser'],    $admin);

        // Content moderation: an admin may remove any lower-ranked user's work.
        $router->get('/admin/content',            [AdminController::class, 'content'],      $admin);
        $router->post('/admin/content/delete',    [AdminController::class, 'deletePhotos'], $admin);
        $router->get('/admin/albums',             [AdminController::class, 'albums'],       $admin);
        $router->delete('/admin/albums/{id:int}', [AdminController::class, 'deleteAlbum'],  $admin);
        $router->get('/admin/shares',             [AdminController::class, 'shares'],       $admin);
        $router->delete('/admin/shares/{id:int}', [AdminController::class, 'revokeShare'],  $admin);

        $router->get('/admin/audit', [AdminController::class, 'audit'],
            [AuthMiddleware::class, ThrottleApi::class, RequireAuditView::class]);

        // Settings need system.manage — super admin only under default grants.
        $system = [CsrfMiddleware::class, AuthMiddleware::class, ThrottleApi::class, RequireSystemManage::class];

        $router->get('/admin/settings',              [AdminController::class, 'settingsGet'],         $system);
        $router->put('/admin/settings',              [AdminController::class, 'settingsSave'],        $system);
        $router->post('/admin/settings/test-storage', [AdminController::class, 'settingsTestStorage'], $system);
        $router->post('/admin/settings/test-mail',    [AdminController::class, 'settingsTestMail'],    $system);
    });
};
