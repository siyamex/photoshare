<?php
/**
 * @var bool $googleEnabled
 */

use App\Core\Config;
use App\Core\View;

View::layout('layouts.app');

$appUrl = rtrim((string) Config::get('app.url', ''), '/');
$title  = 'Create your account · ' . Config::get('app.name');
?>
<main class="auth-hero grid min-h-screen place-items-center px-4 py-10">
    <div class="w-full max-w-sm" x-data="auth({ mode: 'register', appUrl: '<?= e($appUrl) ?>' })">
        <div class="mb-8 text-center">
            <div class="brand-mark mx-auto mb-4"><?= icon('camera', 'h-7 w-7 text-white') ?></div>
            <h1 class="text-2xl font-semibold tracking-tight">Create your account</h1>
        </div>

        <div class="card glass p-6">
            <div
                x-show="error"
                x-cloak
                class="mb-4 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700"
                role="alert"
                x-text="error"
            ></div>
            <div
                x-show="notice"
                x-cloak
                class="mb-4 rounded-lg bg-lagoon-50 px-3 py-2 text-sm text-lagoon-800 dark:bg-lagoon-900/40 dark:text-lagoon-200"
                role="status"
                x-text="notice"
            ></div>

            <form x-show="!notice" @submit.prevent="submit" novalidate>
                <label class="mb-1 block text-sm font-medium" for="name">Name</label>
                <input id="name" type="text" class="field" autocomplete="name" required x-model="form.name">
                <p class="mt-1 text-xs text-red-600" x-show="fieldError('name')" x-text="fieldError('name')" x-cloak></p>

                <label class="mb-1 mt-4 block text-sm font-medium" for="email">Email</label>
                <input id="email" type="email" class="field" autocomplete="email" required x-model="form.email">
                <p class="mt-1 text-xs text-red-600" x-show="fieldError('email')" x-text="fieldError('email')" x-cloak></p>

                <label class="mb-1 mt-4 block text-sm font-medium" for="password">Password</label>
                <input
                    id="password"
                    type="password"
                    class="field"
                    autocomplete="new-password"
                    required
                    x-model="form.password"
                >
                <p class="mt-1 text-xs text-ink-500">At least 10 characters, with letters and numbers.</p>
                <p class="mt-1 text-xs text-red-600" x-show="fieldError('password')" x-text="fieldError('password')" x-cloak></p>

                <label class="mb-1 mt-4 block text-sm font-medium" for="password_confirmation">Confirm password</label>
                <input
                    id="password_confirmation"
                    type="password"
                    class="field"
                    autocomplete="new-password"
                    required
                    x-model="form.password_confirmation"
                >

                <button type="submit" class="btn-primary mt-6 w-full" :disabled="submitting">
                    <span x-show="!submitting">Create account</span>
                    <span x-show="submitting" x-cloak>Creating…</span>
                </button>
            </form>

            <?php if ($googleEnabled) : ?>
                <div class="my-5 flex items-center gap-3 text-xs text-ink-400">
                    <span class="h-px flex-1 bg-ink-200"></span>or<span class="h-px flex-1 bg-ink-200"></span>
                </div>

                <a href="<?= e($appUrl) ?>/auth/google" class="btn-ghost w-full border border-ink-200">
                    Continue with Google
                </a>
            <?php endif; ?>
        </div>

        <p class="mt-6 text-center text-sm text-ink-500">
            Already have an account?
            <a class="font-medium text-lagoon-700 hover:underline" href="<?= e($appUrl) ?>/login">Sign in</a>
        </p>
    </div>
</main>
