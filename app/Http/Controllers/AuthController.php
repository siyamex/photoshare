<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Audit;
use App\Auth\AuthService;
use App\Auth\GoogleOAuth;
use App\Core\Config;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Models\User;

final class AuthController
{
    private readonly AuthService $auth;

    public function __construct()
    {
        $this->auth = new AuthService();
    }

    public function register(Request $request): Response
    {
        $data = Validator::make($request->all())->validate([
            'name'     => 'required|string|min:2|max:120',
            'email'    => 'required|email|max:191',
            'password' => 'required|password|confirmed',
        ]);

        $result = $this->auth->register($data['name'], $data['email'], $data['password'], $request);

        // With SMTP configured the account starts pending: no tokens yet.
        if ($result['verification_required'] ?? false) {
            return Response::json([
                'verification_required' => true,
                'message' => 'Account created. Check your inbox for the verification link before signing in.',
            ], 201);
        }

        return $this->tokenResponse($request, $result, 201);
    }

    /** Anti-enumeration: always the same 200 whether or not the email exists. */
    public function forgot(Request $request): Response
    {
        $data = Validator::make($request->all())->validate([
            'email' => 'required|email|max:191',
        ]);

        $this->auth->forgotPassword($data['email'], $request);

        return Response::json([
            'message' => 'If that address has an account, a reset link is on its way.',
        ]);
    }

    public function reset(Request $request): Response
    {
        $data = Validator::make($request->all())->validate([
            'token'    => 'required|string|max:255',
            'password' => 'required|password|confirmed',
        ]);

        $this->auth->resetPassword($data['token'], $data['password'], $request);

        return Response::json([
            'message' => 'Password changed. Sign in with your new password.',
        ]);
    }

    public function resendVerification(Request $request): Response
    {
        $data = Validator::make($request->all())->validate([
            'email' => 'required|email|max:191',
        ]);

        $this->auth->resendVerification($data['email']);

        return Response::json([
            'message' => 'If that address has a pending account, a new link is on its way.',
        ]);
    }

    /** Landing page for the emailed verification link. */
    public function verifyEmail(Request $request): Response
    {
        $token = $request->string('token');

        if ($token === '') {
            throw HttpException::badRequest('Missing verification token.');
        }

        $this->auth->verifyEmail($token);

        return Response::redirect(rtrim((string) Config::get('app.url'), '/') . '/login?verified=1');
    }

    public function login(Request $request): Response
    {
        $data = Validator::make($request->all())->validate([
            'email'    => 'required|email|max:191',
            'password' => 'required|string|max:1024',
        ]);

        $result = $this->auth->loginWithPassword($data['email'], $data['password'], $request);

        return $this->tokenResponse($request, $result);
    }

    /** Kick off the Google consent flow. */
    public function googleRedirect(Request $request): Response
    {
        if (! GoogleOAuth::configured()) {
            throw new HttpException(
                503,
                'Google sign-in is not configured on this server. Set GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET.'
            );
        }

        // Only same-origin relative paths may be used as a post-login target,
        // otherwise this is an open redirect.
        $intended = $request->string('redirect_to');
        $safe     = $this->safeRedirect($intended);

        return Response::redirect(GoogleOAuth::authorizationUrl($request->ip, $safe));
    }

    public function googleCallback(Request $request): Response
    {
        $error = $request->string('error');

        if ($error !== '') {
            return Response::view('auth.login', [
                'error'          => 'Google sign-in was cancelled or refused.',
                'googleEnabled'  => GoogleOAuth::configured(),
            ], 400);
        }

        $data = Validator::make($request->all())->validate([
            'code'  => 'required|string|max:2048',
            'state' => 'required|string|max:128',
        ]);

        $state   = GoogleOAuth::consumeState($data['state']);
        $profile = GoogleOAuth::exchangeCode($data['code'], $state['nonce']);
        $result  = $this->auth->loginWithGoogle($profile, $request);

        $target = $this->safeRedirect($state['redirect_to'] ?? '') ?? '/photos';

        return $this->withAuthCookies(
            Response::redirect(rtrim((string) Config::get('app.url'), '/') . $target),
            $result['tokens'],
        );
    }

    public function refresh(Request $request): Response
    {
        $token = $request->string('refresh_token') ?: ($request->cookies['refresh_token'] ?? '');

        if ($token === '') {
            throw HttpException::unauthorized('No refresh token was supplied.');
        }

        $result = $this->auth->refresh($token, $request);

        return $this->tokenResponse($request, $result);
    }

    public function logout(Request $request): Response
    {
        $token = $request->string('refresh_token') ?: ($request->cookies['refresh_token'] ?? '');

        if ($token !== '') {
            $this->auth->logout($token);
        }

        Audit::record($request->userId(), 'user.logout', 'user', $request->userId(), [], $request);

        $response = $request->wantsJson()
            ? Response::json(['message' => 'Signed out.'])
            : Response::redirect(rtrim((string) Config::get('app.url'), '/') . '/login');

        return $response->forgetCookie('access_token')->forgetCookie('refresh_token');
    }

    public function logoutAll(Request $request): Response
    {
        $userId = $request->userId();

        if ($userId === null) {
            throw HttpException::unauthorized();
        }

        $this->auth->logoutAllDevices($userId);
        Audit::record($userId, 'user.logout_all', 'user', $userId, [], $request);

        return Response::json(['message' => 'Signed out on all devices.'])
            ->forgetCookie('access_token')
            ->forgetCookie('refresh_token');
    }

    public function me(Request $request): Response
    {
        $user = $request->user();

        if ($user === null) {
            throw HttpException::unauthorized();
        }

        return Response::json([
            'user'        => User::toPublicArray($user),
            'permissions' => User::permissions((int) $user['id']),
        ]);
    }

    /** @param array{user:array,tokens:array} $result */
    private function tokenResponse(Request $request, array $result, int $status = 200): Response
    {
        $payload = [
            'user'   => User::toPublicArray($result['user']),
            'tokens' => $result['tokens'],
        ];

        return $this->withAuthCookies(Response::json($payload, $status), $result['tokens']);
    }

    /**
     * Tokens are returned in the body for API clients and simultaneously set as
     * httpOnly cookies so server-rendered pages authenticate without putting a
     * token in JavaScript-reachable storage.
     */
    private function withAuthCookies(Response $response, array $tokens): Response
    {
        return $response
            ->cookie('access_token', (string) $tokens['access_token'], (int) $tokens['expires_in'])
            ->cookie(
                'refresh_token',
                (string) $tokens['refresh_token'],
                (int) Config::get('app.jwt.refresh_ttl', 2592000),
                true,
                'Strict',
            )
            // CSRF double-submit token: readable by JS on purpose (httpOnly
            // false) so api.js can echo it in the X-XSRF-TOKEN header.
            ->cookie(
                'XSRF-TOKEN',
                bin2hex(random_bytes(24)),
                (int) Config::get('app.jwt.refresh_ttl', 2592000),
                false,
            );
    }

    /** Only relative, same-site paths are allowed as redirect targets. */
    private function safeRedirect(?string $candidate): ?string
    {
        if ($candidate === null || $candidate === '') {
            return null;
        }

        // Reject absolute URLs, protocol-relative URLs and backslash tricks.
        if (! str_starts_with($candidate, '/')
            || str_starts_with($candidate, '//')
            || str_contains($candidate, '\\')
            || str_contains($candidate, ':')) {
            return null;
        }

        return $candidate;
    }
}
