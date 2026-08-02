<?php
/**
 * The signed-in user's settings: profile, avatar, password, theme.
 *
 * @var array  $user
 * @var string $appUrl
 * @var string $apiBase
 * @var bool   $canAdmin
 */

use App\Core\Config;
use App\Core\View;

View::layout('layouts.app');

$title = 'Settings · ' . Config::get('app.name');
?>
<div x-data="settings" class="mx-auto min-h-screen max-w-3xl px-4 pb-16">
    <header class="sticky top-0 z-20 -mx-4 mb-6 border-b border-ink-200 bg-ink-50/90 px-4 backdrop-blur dark:border-ink-800 dark:bg-ink-950/90">
        <div class="flex items-center gap-3 py-3">
            <a href="<?= e($appUrl) ?>/photos" class="btn-ghost" aria-label="Back to photos"><?= icon('arrow-left', 'h-4 w-4') ?></a>
            <h1 class="text-lg font-semibold">Settings</h1>
            <span class="flex-1"></span>
            <?php if ($canAdmin) : ?>
                <a href="<?= e($appUrl) ?>/admin" class="btn-ghost"><?= icon('shield', 'h-4 w-4') ?> Admin</a>
            <?php endif; ?>
        </div>
    </header>

    <div x-show="error" x-cloak class="mb-4 flex items-start gap-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">
        <span class="flex-1" x-text="error"></span>
        <button @click="error = null" aria-label="Dismiss"><?= icon('x', 'h-4 w-4') ?></button>
    </div>
    <div x-show="notice" x-cloak class="mb-4 rounded-lg bg-lagoon-50 px-3 py-2 text-sm text-lagoon-800 dark:bg-lagoon-900/40 dark:text-lagoon-200" role="status" x-text="notice"></div>

    <template x-if="user">
        <div class="space-y-6">
            <!-- avatar + profile -->
            <section class="card p-6">
                <h2 class="mb-4 text-base font-semibold">Profile</h2>

                <div class="mb-5 flex items-center gap-4">
                    <div class="relative h-20 w-20 shrink-0 overflow-hidden rounded-full bg-ink-200 dark:bg-ink-800">
                        <img x-show="user.avatar_url" :src="user.avatar_url" alt="" class="h-full w-full object-cover">
                        <span
                            x-show="!user.avatar_url"
                            class="grid h-full w-full place-items-center text-2xl font-semibold text-ink-500"
                            x-text="(user.name || '?').slice(0, 1).toUpperCase()"
                        ></span>
                    </div>
                    <div>
                        <label class="btn-ghost cursor-pointer border border-ink-200 dark:border-ink-700">
                            <span x-show="!uploadingAvatar">Change avatar</span>
                            <span x-show="uploadingAvatar" x-cloak>Uploading…</span>
                            <input type="file" accept=".jpg,.jpeg,.png,.webp,.gif" class="hidden" @change="uploadAvatar($event)">
                        </label>
                        <p class="mt-1 text-xs text-ink-400">JPEG, PNG, WebP or GIF · up to 5 MB</p>
                    </div>
                </div>

                <form @submit.prevent="saveProfile" class="space-y-4">
                    <div>
                        <label class="mb-1 block text-sm font-medium" for="pf-name">Name</label>
                        <input id="pf-name" class="field" required minlength="2" x-model="profile.name">
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium" for="pf-bio">Bio</label>
                        <textarea id="pf-bio" class="field" rows="3" maxlength="500" x-model="profile.bio"></textarea>
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium" for="pf-web">Website</label>
                        <input id="pf-web" type="url" class="field" placeholder="https://…" x-model="profile.website">
                        <p class="mt-1 text-xs text-red-600" x-show="fieldError('website')" x-text="fieldError('website')" x-cloak></p>
                    </div>
                    <div class="flex justify-end">
                        <button type="submit" class="btn-primary" :disabled="savingProfile">
                            <span x-show="!savingProfile">Save profile</span><span x-show="savingProfile" x-cloak>Saving…</span>
                        </button>
                    </div>
                </form>
            </section>

            <!-- appearance -->
            <section class="card p-6">
                <h2 class="mb-4 text-base font-semibold">Appearance</h2>
                <div class="flex gap-2">
                    <?php foreach (['system' => ['monitor', 'System'], 'light' => ['sun', 'Light'], 'dark' => ['moon', 'Dark']] as $option => [$iconName, $label]) : ?>
                        <button
                            class="btn-ghost border"
                            :class="theme === '<?= e($option) ?>'
                                ? 'border-lagoon-500 bg-lagoon-50 text-lagoon-800 dark:bg-lagoon-900/40 dark:text-lagoon-200'
                                : 'border-ink-200 dark:border-ink-700'"
                            :aria-pressed="theme === '<?= e($option) ?>'"
                            @click="setTheme('<?= e($option) ?>')"
                        >
                            <?= icon($iconName, 'h-4 w-4') ?> <?= e($label) ?>
                        </button>
                    <?php endforeach; ?>
                </div>
            </section>

            <!-- password -->
            <section class="card p-6">
                <h2 class="mb-1 text-base font-semibold">Change password</h2>
                <p class="mb-4 text-sm text-ink-500">Other devices are signed out when you change it.</p>

                <form @submit.prevent="changePassword" class="space-y-4">
                    <div>
                        <label class="mb-1 block text-sm font-medium" for="pw-current">Current password</label>
                        <input id="pw-current" type="password" class="field" autocomplete="current-password" required x-model="password.current_password">
                        <p class="mt-1 text-xs text-red-600" x-show="fieldError('current_password')" x-text="fieldError('current_password')" x-cloak></p>
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium" for="pw-new">New password</label>
                        <input id="pw-new" type="password" class="field" autocomplete="new-password" required x-model="password.password">
                        <p class="mt-1 text-xs text-ink-500">At least 10 characters, with letters and numbers.</p>
                        <p class="mt-1 text-xs text-red-600" x-show="fieldError('password')" x-text="fieldError('password')" x-cloak></p>
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium" for="pw-confirm">Confirm new password</label>
                        <input id="pw-confirm" type="password" class="field" autocomplete="new-password" required x-model="password.password_confirmation">
                    </div>
                    <div class="flex justify-end">
                        <button type="submit" class="btn-primary" :disabled="savingPassword">
                            <span x-show="!savingPassword">Change password</span><span x-show="savingPassword" x-cloak>Changing…</span>
                        </button>
                    </div>
                </form>
            </section>

            <!-- account facts -->
            <section class="card p-6 text-sm">
                <h2 class="mb-4 text-base font-semibold">Account</h2>
                <dl class="grid grid-cols-2 gap-y-2">
                    <dt class="text-ink-500">Email</dt><dd x-text="user.email"></dd>
                    <dt class="text-ink-500">Role</dt><dd x-text="user.role"></dd>
                    <dt class="text-ink-500">Storage</dt>
                    <dd x-text="user.storage.unlimited
                        ? 'Unlimited'
                        : `${(user.storage.used / 1073741824).toFixed(2)} GB of ${(user.storage.quota / 1073741824).toFixed(0)} GB`"></dd>
                    <dt class="text-ink-500">Member since</dt>
                    <dd x-text="new Date(user.created_at.replace(' ', 'T') + 'Z').toLocaleDateString()"></dd>
                </dl>
            </section>
        </div>
    </template>
</div>
