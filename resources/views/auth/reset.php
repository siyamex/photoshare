<?php
/**
 * @var string $token
 */

use App\Core\Config;
use App\Core\View;

View::layout('layouts.app');

$appUrl = rtrim((string) Config::get('app.url', ''), '/');
$title  = 'Reset password · ' . Config::get('app.name');
?>
<main class="auth-hero grid min-h-screen place-items-center px-4 py-10">
    <div class="w-full max-w-sm" x-data="resetForm({ token: '<?= e($token) ?>', appUrl: '<?= e($appUrl) ?>' })">
        <div class="mb-8 text-center">
            <div class="brand-mark mx-auto mb-3"><?= icon('key', 'h-7 w-7 text-white') ?></div>
            <h1 class="text-2xl font-semibold tracking-tight">Choose a new password</h1>
        </div>

        <div class="card glass p-6">
            <template x-if="!done">
                <form @submit.prevent="submit" novalidate>
                    <div x-show="error" x-cloak class="mb-4 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert" x-text="error"></div>

                    <?php if ($token === '') : ?>
                        <p class="mb-4 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">
                            This page needs the link from your email — the token is missing.
                        </p>
                    <?php endif; ?>

                    <label class="mb-1 block text-sm font-medium" for="password">New password</label>
                    <input id="password" type="password" class="field" autocomplete="new-password" required x-model="password">
                    <p class="mt-1 text-xs text-ink-500">At least 10 characters, with letters and numbers.</p>

                    <label class="mb-1 mt-4 block text-sm font-medium" for="password_confirmation">Confirm password</label>
                    <input id="password_confirmation" type="password" class="field" autocomplete="new-password" required x-model="password_confirmation">

                    <button type="submit" class="btn-primary mt-6 w-full" :disabled="submitting || !token">
                        <span x-show="!submitting">Reset password</span>
                        <span x-show="submitting" x-cloak>Saving…</span>
                    </button>
                </form>
            </template>

            <template x-if="done">
                <div class="text-center">
                    <?= icon('circle-check', 'mx-auto h-10 w-10 text-lagoon-600') ?>
                    <p class="mt-2 font-medium">Password changed</p>
                    <p class="mt-1 text-sm text-ink-500">Every old session was signed out.</p>
                    <a href="<?= e($appUrl) ?>/login" class="btn-primary mt-5 w-full">Sign in</a>
                </div>
            </template>
        </div>
    </div>
</main>
