<?php
/**
 * @var bool        $googleEnabled
 * @var string|null $error
 * @var bool        $verified
 */

use App\Core\Config;
use App\Core\View;

View::layout('layouts.app');

$appUrl   = rtrim((string) Config::get('app.url', ''), '/');
$title    = 'Sign in · ' . Config::get('app.name');
$verified = $verified ?? false;
?>
<main class="auth-hero grid min-h-screen place-items-center px-4 py-10">
    <div class="w-full max-w-sm" x-data="auth({ mode: 'login', appUrl: '<?= e($appUrl) ?>' })">
        <div class="mb-8 text-center">
            <div class="brand-mark mx-auto mb-4"><?= icon('camera', 'h-7 w-7 text-white') ?></div>
            <h1 class="text-2xl font-semibold tracking-tight"><?= e((string) Config::get('app.name')) ?></h1>
            <p class="mt-1 text-sm text-ink-500">Your photos, kept properly.</p>
        </div>

        <div class="card glass p-6">
            <?php if ($verified) : ?>
                <div class="mb-4 flex items-center gap-2 rounded-lg bg-lagoon-50 px-3 py-2 text-sm text-lagoon-800 dark:bg-lagoon-900/40 dark:text-lagoon-200" role="status">
                    <?= icon('circle-check', 'h-4 w-4 shrink-0') ?>
                    Email verified — you can sign in now.
                </div>
            <?php endif; ?>

            <?php if (! empty($error)) : ?>
                <div class="mb-4 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert"><?= e($error) ?></div>
            <?php endif; ?>

            <div x-show="error" x-cloak class="mb-4 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert" x-text="error"></div>
            <div x-show="notice" x-cloak class="mb-4 rounded-lg bg-lagoon-50 px-3 py-2 text-sm text-lagoon-800 dark:bg-lagoon-900/40 dark:text-lagoon-200" role="status" x-text="notice"></div>

            <!-- sign in -->
            <form x-show="!forgotMode" @submit.prevent="submit" novalidate>
                <label class="mb-1 block text-sm font-medium" for="email">Email</label>
                <input id="email" type="email" class="field" autocomplete="email" required x-model="form.email"
                       :aria-invalid="fieldError('email') ? 'true' : 'false'">
                <p class="mt-1 text-xs text-red-600" x-show="fieldError('email')" x-text="fieldError('email')" x-cloak></p>

                <div class="mt-4 flex items-baseline justify-between">
                    <label class="mb-1 block text-sm font-medium" for="password">Password</label>
                    <button type="button" class="text-xs text-lagoon-700 hover:underline" @click="forgotMode = true">
                        Forgot password?
                    </button>
                </div>
                <input id="password" type="password" class="field" autocomplete="current-password" required x-model="form.password"
                       :aria-invalid="fieldError('password') ? 'true' : 'false'">
                <p class="mt-1 text-xs text-red-600" x-show="fieldError('password')" x-text="fieldError('password')" x-cloak></p>

                <button type="submit" class="btn-primary mt-6 w-full" :disabled="submitting">
                    <span x-show="!submitting">Sign in</span>
                    <span x-show="submitting" x-cloak>Signing in…</span>
                </button>
            </form>

            <!-- forgot password -->
            <form x-show="forgotMode" x-cloak @submit.prevent="submitForgot" novalidate>
                <p class="mb-4 text-sm text-ink-500">
                    Enter your email and we'll send a link to reset your password.
                </p>

                <label class="mb-1 block text-sm font-medium" for="forgot-email">Email</label>
                <input id="forgot-email" type="email" class="field" autocomplete="email" required x-model="form.email">

                <button type="submit" class="btn-primary mt-5 w-full" :disabled="submitting">
                    <span x-show="!submitting">Send reset link</span>
                    <span x-show="submitting" x-cloak>Sending…</span>
                </button>
                <button type="button" class="btn-ghost mt-2 w-full" @click="forgotMode = false">Back to sign in</button>
            </form>

            <?php if ($googleEnabled) : ?>
                <div class="my-5 flex items-center gap-3 text-xs text-ink-400">
                    <span class="h-px flex-1 bg-ink-200"></span>or<span class="h-px flex-1 bg-ink-200"></span>
                </div>

                <a href="<?= e($appUrl) ?>/auth/google" class="btn-ghost w-full border border-ink-200 dark:border-ink-700">
                    <svg width="18" height="18" viewBox="0 0 18 18" aria-hidden="true">
                        <path fill="#4285F4" d="M17.6 9.2c0-.6-.1-1.2-.2-1.7H9v3.4h4.8a4.1 4.1 0 0 1-1.8 2.7v2.2h2.9c1.7-1.6 2.7-3.9 2.7-6.6Z"/>
                        <path fill="#34A853" d="M9 18c2.4 0 4.5-.8 6-2.2l-2.9-2.2c-.8.5-1.8.9-3.1.9-2.4 0-4.4-1.6-5.1-3.8H.9v2.3A9 9 0 0 0 9 18Z"/>
                        <path fill="#FBBC05" d="M3.9 10.7a5.4 5.4 0 0 1 0-3.4V5H.9a9 9 0 0 0 0 8l3-2.3Z"/>
                        <path fill="#EA4335" d="M9 3.6c1.3 0 2.5.5 3.4 1.3l2.6-2.6A9 9 0 0 0 .9 5l3 2.3C4.6 5.2 6.6 3.6 9 3.6Z"/>
                    </svg>
                    Continue with Google
                </a>
            <?php endif; ?>
        </div>

        <p class="mt-6 text-center text-sm text-ink-500">
            No account yet?
            <a class="font-medium text-lagoon-700 hover:underline" href="<?= e($appUrl) ?>/register">Create one</a>
        </p>
    </div>
</main>
