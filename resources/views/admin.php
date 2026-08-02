<?php
/**
 * Admin panel shell. All data is fetched client-side from /api/admin/*.
 *
 * @var array  $user
 * @var bool   $canAssignRoles
 * @var string $appUrl
 * @var string $apiBase
 */

use App\Core\Config;
use App\Core\View;

View::layout('layouts.app');

$title = 'Admin · ' . Config::get('app.name');
?>
<div
    x-data="admin({ canAssignRoles: <?= $canAssignRoles ? 'true' : 'false' ?>, canSystem: <?= ! empty($canSystem) ? 'true' : 'false' ?>, selfId: <?= (int) $user['id'] ?> })"
    class="mx-auto min-h-screen max-w-6xl px-4 pb-16"
>
    <header class="sticky top-0 z-20 -mx-4 mb-4 border-b border-ink-200 bg-ink-50/90 px-4 backdrop-blur dark:border-ink-800 dark:bg-ink-950/90">
        <div class="flex flex-wrap items-center gap-3 py-3">
            <a href="<?= e($appUrl) ?>/photos" class="btn-ghost" aria-label="Back to photos"><?= icon('arrow-left', 'h-4 w-4') ?></a>
            <span class="grid h-9 w-9 place-items-center rounded-xl bg-gradient-to-br from-lagoon-500 to-lagoon-700 shadow-md shadow-lagoon-600/25"><?= icon('shield', 'h-5 w-5 text-white') ?></span>
            <h1 class="text-lg font-semibold">Admin</h1>
            <span class="text-xs text-ink-500"><?= e((string) $user['email']) ?> (<?= e((string) $user['role']) ?>)</span>

            <nav class="ml-auto flex flex-wrap gap-1" aria-label="Admin sections">
                <button class="btn-ghost" :class="tab === 'overview' && 'nav-link-active'" @click="setTab('overview')">Dashboard</button>
                <button class="btn-ghost" :class="tab === 'users' && 'nav-link-active'" @click="setTab('users')">Users</button>
                <button class="btn-ghost" :class="tab === 'content' && 'nav-link-active'" @click="setTab('content')">Content</button>
                <button class="btn-ghost" :class="tab === 'audit' && 'nav-link-active'" @click="setTab('audit')">Audit log</button>
                <button class="btn-ghost" x-show="canSystem" :class="tab === 'settings' && 'nav-link-active'" @click="setTab('settings')"><?= icon('settings', 'h-4 w-4') ?> Settings</button>
            </nav>
        </div>
    </header>

    <div x-show="error" x-cloak class="mb-4 flex items-start gap-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">
        <span class="flex-1" x-text="error"></span>
        <button @click="error = null" aria-label="Dismiss"><?= icon('x', 'h-4 w-4') ?></button>
    </div>
    <div x-show="notice" x-cloak class="mb-4 rounded-lg bg-lagoon-50 px-3 py-2 text-sm text-lagoon-800 dark:bg-lagoon-900/40 dark:text-lagoon-200" role="status" x-text="notice"></div>

    <!-- ═══════════════ Dashboard ═══════════════ -->
    <section x-show="tab === 'overview'" x-cloak>
        <div x-show="loading" class="grid grid-cols-2 gap-3 md:grid-cols-4">
            <template x-for="i in 8" :key="i"><div class="h-24 animate-pulse rounded-xl bg-ink-200 dark:bg-ink-800"></div></template>
        </div>

        <template x-if="overview">
            <div>
                <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
                    <div class="card p-4">
                        <p class="text-xs text-ink-500">Total users</p>
                        <p class="mt-1 text-2xl font-semibold" x-text="overview.users.total"></p>
                        <p class="text-xs text-ink-400" x-text="`${overview.users.active_30d} active in 30 days`"></p>
                    </div>
                    <div class="card p-4">
                        <p class="text-xs text-ink-500">Storage used</p>
                        <p class="mt-1 text-2xl font-semibold" x-text="formatBytes(overview.storage.total_bytes)"></p>
                        <p class="text-xs text-ink-400" x-text="overview.server.disk_free !== null ? `${formatBytes(overview.server.disk_free)} disk free` : ''"></p>
                    </div>
                    <div class="card p-4">
                        <p class="text-xs text-ink-500">Uploads today</p>
                        <p class="mt-1 text-2xl font-semibold" x-text="overview.today.uploads"></p>
                        <p class="text-xs text-ink-400" x-text="formatBytes(overview.today.bytes)"></p>
                    </div>
                    <div class="card p-4">
                        <p class="text-xs text-ink-500">Media library</p>
                        <p class="mt-1 text-2xl font-semibold" x-text="overview.media.total"></p>
                        <p class="text-xs" :class="overview.media.failed > 0 ? 'text-red-600' : 'text-ink-400'"
                           x-text="`${overview.media.processing} processing · ${overview.media.failed} failed`"></p>
                    </div>
                    <div class="card p-4">
                        <p class="text-xs text-ink-500">Queue</p>
                        <p class="mt-1 text-2xl font-semibold" x-text="overview.queue.pending + overview.queue.reserved"></p>
                        <p class="text-xs" :class="overview.queue.failed > 0 ? 'text-red-600' : 'text-ink-400'"
                           x-text="`${overview.queue.failed} failed jobs`"></p>
                    </div>
                    <div class="card p-4">
                        <p class="text-xs text-ink-500">Suspended</p>
                        <p class="mt-1 text-2xl font-semibold" x-text="overview.users.suspended"></p>
                        <p class="text-xs text-ink-400" x-text="`${overview.users.pending} pending verification`"></p>
                    </div>
                    <div class="card col-span-2 p-4">
                        <p class="text-xs text-ink-500">Server</p>
                        <p class="mt-1 truncate text-sm font-medium" x-text="`PHP ${overview.server.php} · ${overview.server.database}`"></p>
                        <p class="text-xs text-ink-400" x-text="`queue: ${overview.server.queue_driver} · storage: ${overview.server.storage_driver}`"></p>
                    </div>
                </div>

                <div class="mt-6 grid gap-4 lg:grid-cols-2">
                    <div class="card overflow-hidden">
                        <h2 class="border-b border-ink-200 px-4 py-2.5 text-sm font-semibold dark:border-ink-800">Top storage users</h2>
                        <ul class="divide-y divide-ink-100 text-sm dark:divide-ink-800">
                            <template x-for="entry in overview.storage.top_users" :key="entry.id">
                                <li class="flex items-center gap-3 px-4 py-2">
                                    <span class="min-w-0 flex-1 truncate" x-text="`${entry.name} · ${entry.email}`"></span>
                                    <span class="text-xs text-ink-500" x-text="entry.role"></span>
                                    <span class="text-xs font-medium" x-text="formatBytes(entry.storage_used)"></span>
                                </li>
                            </template>
                        </ul>
                    </div>

                    <div class="card overflow-hidden">
                        <h2 class="border-b border-ink-200 px-4 py-2.5 text-sm font-semibold dark:border-ink-800">Recent logins</h2>
                        <ul class="divide-y divide-ink-100 text-sm dark:divide-ink-800">
                            <template x-for="(entry, i) in overview.recent_logins" :key="i">
                                <li class="flex items-center gap-3 px-4 py-2">
                                    <span :class="entry.successful ? 'text-lagoon-600' : 'text-red-500'" x-html="entry.successful ? checkIcon : xIcon"></span>
                                    <span class="min-w-0 flex-1 truncate" x-text="entry.email || entry.name || '?'"></span>
                                    <span class="hidden text-xs text-ink-400 sm:block" x-text="entry.method + (entry.reason ? ` · ${entry.reason}` : '')"></span>
                                    <span class="text-xs text-ink-500" x-text="formatDate(entry.created_at)"></span>
                                </li>
                            </template>
                        </ul>
                    </div>
                </div>
            </div>
        </template>
    </section>

    <!-- ═══════════════ Users ═══════════════ -->
    <section x-show="tab === 'users'" x-cloak>
        <div class="mb-3 flex flex-wrap items-center gap-2">
            <input type="search" class="field max-w-xs" placeholder="Search name or email…"
                   x-model="q" @keydown.enter="loadUsers(1)" aria-label="Search users">
            <select class="field w-36" x-model="roleFilter" @change="loadUsers(1)" aria-label="Filter by role">
                <option value="">All roles</option>
                <template x-for="role in allRoles" :key="role"><option :value="role" x-text="role"></option></template>
            </select>
            <select class="field w-36" x-model="statusFilter" @change="loadUsers(1)" aria-label="Filter by status">
                <option value="">All statuses</option>
                <option value="active">active</option>
                <option value="suspended">suspended</option>
                <option value="pending">pending</option>
                <option value="deleted">deleted</option>
            </select>
            <span class="flex-1"></span>
            <button class="btn-primary" @click="showCreate = true"><?= icon('user-plus', 'h-4 w-4') ?> New user</button>
        </div>

        <div class="card overflow-x-auto">
            <table class="w-full min-w-[720px] text-left text-sm">
                <thead class="border-b border-ink-200 text-xs uppercase tracking-wide text-ink-500 dark:border-ink-800">
                    <tr>
                        <th class="px-4 py-2.5">User</th>
                        <th class="px-4 py-2.5">Role</th>
                        <th class="px-4 py-2.5">Status</th>
                        <th class="px-4 py-2.5">Storage</th>
                        <th class="px-4 py-2.5">Photos</th>
                        <th class="px-4 py-2.5">Last login</th>
                        <th class="px-4 py-2.5 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-ink-100 dark:divide-ink-800">
                    <template x-for="entry in users" :key="entry.id">
                        <tr>
                            <td class="px-4 py-2.5">
                                <p class="font-medium" x-text="entry.name"></p>
                                <p class="text-xs text-ink-500" x-text="entry.email"></p>
                            </td>
                            <td class="px-4 py-2.5">
                                <template x-if="canAssignRoles && entry.id !== selfId">
                                    <select class="field w-36 py-1 text-xs" :value="entry.role"
                                            @change="changeRole(entry, $event.target.value)"
                                            aria-label="Change role">
                                        <template x-for="role in allRoles" :key="role">
                                            <option :value="role" x-text="role" :selected="role === entry.role"></option>
                                        </template>
                                    </select>
                                </template>
                                <template x-if="!canAssignRoles || entry.id === selfId">
                                    <span class="text-xs" x-text="entry.role"></span>
                                </template>
                            </td>
                            <td class="px-4 py-2.5">
                                <span class="rounded-full px-2 py-0.5 text-xs font-medium"
                                      :class="{
                                          'bg-lagoon-50 text-lagoon-700 dark:bg-lagoon-900/40 dark:text-lagoon-200': entry.status === 'active',
                                          'bg-red-50 text-red-700': entry.status === 'suspended',
                                          'bg-ink-100 text-ink-600 dark:bg-ink-800 dark:text-ink-300': !['active','suspended'].includes(entry.status)
                                      }"
                                      x-text="entry.status"></span>
                            </td>
                            <td class="px-4 py-2.5 text-xs">
                                <span x-text="formatBytes(entry.storage_used)"></span>
                                <span class="text-ink-400" x-text="entry.storage_quota > 0 ? ` / ${formatBytes(entry.storage_quota)}` : ' / role default'"></span>
                            </td>
                            <td class="px-4 py-2.5 text-xs" x-text="entry.photos_count"></td>
                            <td class="px-4 py-2.5 text-xs" x-text="formatDate(entry.last_login_at)"></td>
                            <td class="px-4 py-2.5">
                                <div class="flex justify-end gap-1 text-xs" x-show="entry.id !== selfId">
                                    <button class="btn-ghost px-2 py-1" @click="toggleSuspend(entry)"
                                            x-text="entry.status === 'suspended' ? 'Activate' : 'Suspend'"></button>
                                    <button class="btn-ghost px-2 py-1" @click="resetPassword(entry)">Reset pw</button>
                                    <button class="btn-ghost px-2 py-1" @click="editQuota(entry)">Quota</button>
                                    <button class="btn-ghost px-2 py-1 text-red-600" @click="deleteUser(entry)">Delete</button>
                                </div>
                                <span class="block text-right text-xs text-ink-400" x-show="entry.id === selfId">you</span>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <div class="mt-3 flex items-center gap-3 text-sm" x-show="usersPages > 1">
            <button class="btn-ghost" :disabled="usersPage <= 1" @click="loadUsers(usersPage - 1)"><?= icon('chevron-left', 'h-4 w-4') ?> Prev</button>
            <span class="text-ink-500" x-text="`Page ${usersPage} of ${usersPages} · ${usersTotal} users`"></span>
            <button class="btn-ghost" :disabled="usersPage >= usersPages" @click="loadUsers(usersPage + 1)">Next <?= icon('chevron-right', 'h-4 w-4') ?></button>
        </div>

        <!-- create user modal -->
        <div x-show="showCreate" x-cloak class="fixed inset-0 z-40 grid place-items-center bg-black/50 p-4"
             @keydown.escape.window="showCreate = false">
            <div class="card w-full max-w-sm p-5" @click.outside="showCreate = false" role="dialog" aria-label="Create user">
                <h2 class="mb-4 text-lg font-semibold">Create user</h2>
                <form @submit.prevent="createUser">
                    <label class="mb-1 block text-sm font-medium" for="cu-name">Name</label>
                    <input id="cu-name" class="field" required x-model="createForm.name">

                    <label class="mb-1 mt-3 block text-sm font-medium" for="cu-email">Email</label>
                    <input id="cu-email" type="email" class="field" required x-model="createForm.email">

                    <label class="mb-1 mt-3 block text-sm font-medium" for="cu-password">Password</label>
                    <input id="cu-password" type="text" class="field" required minlength="10" x-model="createForm.password">

                    <label class="mb-1 mt-3 block text-sm font-medium" for="cu-role">Role</label>
                    <select id="cu-role" class="field" x-model="createForm.role">
                        <template x-for="role in roles" :key="role"><option :value="role" x-text="role"></option></template>
                    </select>

                    <label class="mb-1 mt-3 block text-sm font-medium" for="cu-quota">Quota GB (blank = role default)</label>
                    <input id="cu-quota" type="number" min="0" class="field" x-model="createForm.quota_gb">

                    <div class="mt-5 flex justify-end gap-2">
                        <button type="button" class="btn-ghost" @click="showCreate = false">Cancel</button>
                        <button type="submit" class="btn-primary" :disabled="creating">
                            <span x-show="!creating">Create</span><span x-show="creating" x-cloak>Creating…</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </section>

    <!-- ═══════════════ Content moderation ═══════════════ -->
    <section x-show="tab === 'content'" x-cloak>
        <div class="mb-3 flex flex-wrap items-center gap-2">
            <div class="flex overflow-hidden rounded-xl border border-ink-200 dark:border-ink-700" role="group" aria-label="Content type">
                <template x-for="view in [
                    { key: 'photos', label: 'Photos' },
                    { key: 'albums', label: 'Albums' },
                    { key: 'shares', label: 'Share links' }
                ]" :key="view.key">
                    <button
                        class="px-3 py-1.5 text-sm transition-colors"
                        :class="contentView === view.key
                            ? 'bg-lagoon-600 text-white'
                            : 'text-ink-600 hover:bg-ink-100 dark:text-ink-300 dark:hover:bg-ink-800'"
                        @click="setContentView(view.key)"
                        x-text="view.label"
                    ></button>
                </template>
            </div>

            <template x-if="contentView === 'photos'">
                <div class="flex flex-wrap items-center gap-2">
                    <input type="search" class="field max-w-xs" placeholder="Filename or owner email…"
                           x-model="contentQuery" @keydown.enter="loadContent(1)" aria-label="Search content">
                    <label class="flex items-center gap-2 text-sm">
                        <input type="checkbox" class="rounded border-ink-300" x-model="contentTrashed" @change="loadContent(1)">
                        In recycle bin
                    </label>
                </div>
            </template>
        </div>

        <!-- ---------- photos ---------- -->
        <template x-if="contentView === 'photos'">
            <div>
                <div class="mb-3 flex flex-wrap items-center gap-2" x-show="content.length">
                    <button class="btn-ghost border border-ink-200 text-sm dark:border-ink-700" @click="toggleAllContent()">
                        <span x-text="contentChosen.length === content.length ? 'Clear selection' : 'Select all on page'"></span>
                    </button>
                    <span class="text-sm text-ink-500" x-text="`${contentChosen.length} selected`"></span>
                    <span class="flex-1"></span>
                    <button class="btn-ghost border border-ink-200 text-sm dark:border-ink-700"
                            :disabled="!contentChosen.length" @click="deleteChosenContent(false)"><?= icon('trash-2', 'h-4 w-4') ?> To recycle bin</button>
                    <button class="btn-danger text-sm" :disabled="!contentChosen.length" @click="deleteChosenContent(true)"><?= icon('triangle-alert', 'h-4 w-4') ?> Delete permanently</button>
                </div>

                <div class="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-6">
                    <template x-for="photo in content" :key="photo.public_id">
                        <div class="card overflow-hidden">
                            <button
                                type="button"
                                class="relative block aspect-square w-full overflow-hidden bg-ink-200 dark:bg-ink-800"
                                :class="isContentChosen(photo.public_id) && 'ring-4 ring-lagoon-500'"
                                @click="toggleContent(photo.public_id)"
                                :aria-pressed="isContentChosen(photo.public_id)"
                            >
                                <img x-show="photo.thumb_url" :src="photo.thumb_url" alt=""
                                     class="h-full w-full object-cover" loading="lazy">
                                <span x-show="!photo.thumb_url"
                                      class="grid h-full w-full place-items-center text-xs text-ink-500"
                                      x-text="photo.status"></span>
                                <span x-show="isContentChosen(photo.public_id)" x-cloak
                                      class="absolute right-1.5 top-1.5 grid h-5 w-5 place-items-center rounded-full bg-lagoon-600 text-white"><?= icon('check', 'h-3 w-3') ?></span>
                                <span x-show="photo.deleted_at" x-cloak
                                      class="absolute left-1.5 top-1.5 rounded bg-red-600 px-1.5 py-0.5 text-[10px] text-white">binned</span>
                            </button>
                            <div class="p-2 text-xs">
                                <p class="truncate font-medium" :title="photo.original_filename" x-text="photo.original_filename"></p>
                                <p class="truncate text-ink-500" x-text="photo.owner_email"></p>
                                <p class="text-ink-400" x-text="`${formatBytes(photo.size_bytes)} · ${photo.kind}`"></p>
                            </div>
                        </div>
                    </template>
                </div>

                <p x-show="!content.length" x-cloak class="py-16 text-center text-sm text-ink-500">
                    No photos match this filter.
                </p>

                <div class="mt-4 flex items-center gap-3 text-sm" x-show="contentPages > 1">
                    <button class="btn-ghost" :disabled="contentPage <= 1" @click="loadContent(contentPage - 1)"><?= icon('chevron-left', 'h-4 w-4') ?> Prev</button>
                    <span class="text-ink-500" x-text="`Page ${contentPage} of ${contentPages} · ${contentTotal} photos`"></span>
                    <button class="btn-ghost" :disabled="contentPage >= contentPages" @click="loadContent(contentPage + 1)">Next <?= icon('chevron-right', 'h-4 w-4') ?></button>
                </div>
            </div>
        </template>

        <!-- ---------- albums ---------- -->
        <template x-if="contentView === 'albums'">
            <div class="card overflow-x-auto">
                <table class="w-full min-w-[640px] text-left text-sm">
                    <thead class="border-b border-ink-200 text-xs uppercase tracking-wide text-ink-500 dark:border-ink-800">
                        <tr>
                            <th class="px-4 py-2.5">Album</th>
                            <th class="px-4 py-2.5">Owner</th>
                            <th class="px-4 py-2.5">Photos</th>
                            <th class="px-4 py-2.5">Visibility</th>
                            <th class="px-4 py-2.5">Live links</th>
                            <th class="px-4 py-2.5 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-ink-100 dark:divide-ink-800">
                        <template x-for="album in allAlbums" :key="album.id">
                            <tr>
                                <td class="px-4 py-2.5 font-medium" x-text="album.title"></td>
                                <td class="px-4 py-2.5 text-xs" x-text="album.owner_email"></td>
                                <td class="px-4 py-2.5 text-xs" x-text="album.photos_count"></td>
                                <td class="px-4 py-2.5 text-xs" x-text="album.visibility"></td>
                                <td class="px-4 py-2.5 text-xs" x-text="album.live_shares"></td>
                                <td class="px-4 py-2.5 text-right">
                                    <button class="btn-ghost px-2 py-1 text-xs text-red-600" @click="deleteAnyAlbum(album)">Delete</button>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
                <p x-show="!allAlbums.length" x-cloak class="py-10 text-center text-sm text-ink-500">No albums.</p>
            </div>
        </template>

        <!-- ---------- share links ---------- -->
        <template x-if="contentView === 'shares'">
            <div class="card overflow-x-auto">
                <table class="w-full min-w-[720px] text-left text-sm">
                    <thead class="border-b border-ink-200 text-xs uppercase tracking-wide text-ink-500 dark:border-ink-800">
                        <tr>
                            <th class="px-4 py-2.5">Subject</th>
                            <th class="px-4 py-2.5">Owner</th>
                            <th class="px-4 py-2.5">Views</th>
                            <th class="px-4 py-2.5">Downloads</th>
                            <th class="px-4 py-2.5">State</th>
                            <th class="px-4 py-2.5 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-ink-100 dark:divide-ink-800">
                        <template x-for="share in allShares" :key="share.id">
                            <tr>
                                <td class="px-4 py-2.5">
                                    <p class="font-medium" x-text="share.subject_title || `${share.type} #${share.subject_id}`"></p>
                                    <p class="truncate text-xs text-ink-400" x-text="share.url"></p>
                                </td>
                                <td class="px-4 py-2.5 text-xs" x-text="share.owner_email"></td>
                                <td class="px-4 py-2.5 text-xs" x-text="share.views"></td>
                                <td class="px-4 py-2.5 text-xs" x-text="share.downloads"></td>
                                <td class="px-4 py-2.5 text-xs" x-text="share.revoked ? 'revoked' : 'active'"></td>
                                <td class="px-4 py-2.5 text-right">
                                    <button class="btn-ghost px-2 py-1 text-xs text-red-600"
                                            x-show="!share.revoked" @click="revokeAnyShare(share)">Revoke</button>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
                <p x-show="!allShares.length" x-cloak class="py-10 text-center text-sm text-ink-500">No share links.</p>
            </div>
        </template>
    </section>

    <!-- ═══════════════ Audit log ═══════════════ -->
    <section x-show="tab === 'audit'" x-cloak>
        <div class="mb-3 flex flex-wrap items-center gap-2">
            <input type="search" class="field max-w-xs" placeholder="Filter by action, e.g. photo. or admin."
                   x-model="auditAction" @keydown.enter="loadAudit(true)" aria-label="Filter audit actions">
            <button class="btn-ghost" @click="loadAudit(true)">Apply</button>
        </div>

        <div class="card overflow-x-auto">
            <table class="w-full min-w-[640px] text-left text-sm">
                <thead class="border-b border-ink-200 text-xs uppercase tracking-wide text-ink-500 dark:border-ink-800">
                    <tr>
                        <th class="px-4 py-2.5">When</th>
                        <th class="px-4 py-2.5">Who</th>
                        <th class="px-4 py-2.5">Action</th>
                        <th class="px-4 py-2.5">Subject</th>
                        <th class="px-4 py-2.5">Details</th>
                        <th class="px-4 py-2.5">IP</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-ink-100 dark:divide-ink-800">
                    <template x-for="event in audit" :key="event.id">
                        <tr>
                            <td class="whitespace-nowrap px-4 py-2 text-xs" x-text="formatDate(event.created_at)"></td>
                            <td class="px-4 py-2 text-xs" x-text="event.user_email || 'system'"></td>
                            <td class="px-4 py-2"><code class="text-xs" x-text="event.action"></code></td>
                            <td class="px-4 py-2 text-xs" x-text="event.subject_type ? `${event.subject_type} #${event.subject_id}` : '—'"></td>
                            <td class="max-w-[220px] truncate px-4 py-2 text-xs text-ink-500" x-text="metaText(event.meta)"></td>
                            <td class="px-4 py-2 text-xs text-ink-400" x-text="event.ip || '—'"></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <div class="mt-3 text-center">
            <button class="btn-ghost" x-show="!auditDone" @click="loadAudit()">Load more</button>
            <p class="text-xs text-ink-400" x-show="auditDone">End of log.</p>
        </div>
    </section>

    <!-- ═══════════════ Settings ═══════════════ -->
    <section x-show="tab === 'settings' && canSystem" x-cloak>
        <template x-if="settings">
            <div class="grid gap-6 lg:grid-cols-2">
                <!-- Google SSO -->
                <form class="card p-6" @submit.prevent="saveSettings('google')">
                    <h2 class="mb-1 flex items-center gap-2 text-base font-semibold"><?= icon('key', 'h-4 w-4 text-lagoon-600') ?> Google Sign-In</h2>
                    <p class="mb-4 text-xs text-ink-500">
                        Google Cloud Console → APIs &amp; Services → Credentials → OAuth 2.0 Client ID (Web).
                        Saved values go live immediately — no restart, no .env edit.
                    </p>

                    <label class="mb-1 block text-sm font-medium">Client ID</label>
                    <input class="field font-mono text-xs" x-model="settings.google.client_id"
                           placeholder="1234567890-xxxx.apps.googleusercontent.com">

                    <label class="mb-1 mt-3 block text-sm font-medium">
                        Client secret
                        <span class="font-normal text-ink-400" x-text="settings.google.client_secret_set ? '(saved — blank keeps it)' : '(not set)'"></span>
                    </label>
                    <input type="password" class="field font-mono text-xs" x-model="settings.google.client_secret" autocomplete="new-password">

                    <label class="mb-1 mt-3 block text-sm font-medium">Redirect URI override <span class="font-normal text-ink-400">(optional)</span></label>
                    <input class="field font-mono text-xs" x-model="settings.google.redirect_uri" :placeholder="settings.google.computed_redirect">
                    <p class="mt-2 rounded-lg bg-ink-100 px-3 py-2 text-xs text-ink-600 dark:bg-ink-900 dark:text-ink-300">
                        Add this exact URI in Google Console:<br>
                        <code class="break-all" x-text="settings.google.redirect_uri || settings.google.computed_redirect"></code>
                    </p>

                    <div class="mt-4 flex justify-end">
                        <button type="submit" class="btn-primary" :disabled="savingGroup === 'google'"
                                x-text="savingGroup === 'google' ? 'Saving…' : 'Save Google settings'"></button>
                    </div>
                </form>

                <!-- DigitalOcean Spaces -->
                <form class="card p-6" @submit.prevent="saveSettings('spaces')">
                    <h2 class="mb-1 flex items-center gap-2 text-base font-semibold"><?= icon('hard-drive', 'h-4 w-4 text-lagoon-600') ?> DigitalOcean Spaces</h2>
                    <p class="mb-4 text-xs text-ink-500">
                        S3-compatible object storage. Switch the driver to <strong>spaces</strong> only after
                        the connection test passes; <strong>local</strong> keeps files on this server.
                    </p>

                    <label class="mb-1 block text-sm font-medium">Storage driver</label>
                    <select class="field" x-model="settings.spaces.driver">
                        <option value="local">local — this server's disk</option>
                        <option value="spaces">spaces — DigitalOcean</option>
                    </select>

                    <div class="mt-3 grid grid-cols-2 gap-3">
                        <div>
                            <label class="mb-1 block text-sm font-medium">Access key</label>
                            <input class="field font-mono text-xs" x-model="settings.spaces.key">
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">
                                Secret <span class="font-normal text-ink-400" x-text="settings.spaces.secret_set ? '(saved)' : ''"></span>
                            </label>
                            <input type="password" class="field font-mono text-xs" x-model="settings.spaces.secret" autocomplete="new-password">
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">Region</label>
                            <input class="field" x-model="settings.spaces.region" placeholder="sgp1">
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">Bucket</label>
                            <input class="field" x-model="settings.spaces.bucket">
                        </div>
                    </div>

                    <label class="mb-1 mt-3 block text-sm font-medium">Endpoint</label>
                    <input class="field font-mono text-xs" x-model="settings.spaces.endpoint" placeholder="https://sgp1.digitaloceanspaces.com">

                    <label class="mb-1 mt-3 block text-sm font-medium">CDN URL <span class="font-normal text-ink-400">(optional)</span></label>
                    <input class="field font-mono text-xs" x-model="settings.spaces.cdn_url" placeholder="https://cdn.example.com">

                    <div x-show="testResult.spaces" x-cloak class="mt-3 rounded-lg px-3 py-2 text-sm"
                         :class="testResult.spaces?.ok ? 'bg-lagoon-50 text-lagoon-800 dark:bg-lagoon-900/40 dark:text-lagoon-200' : 'bg-red-50 text-red-700'"
                         x-text="testResult.spaces?.ok ? testResult.spaces.message : testResult.spaces?.error"></div>

                    <div class="mt-4 flex justify-end gap-2">
                        <button type="button" class="btn-ghost border border-ink-200 dark:border-ink-700"
                                @click="testStorage()" :disabled="testing === 'spaces'"
                                x-text="testing === 'spaces' ? 'Testing…' : 'Test connection'"></button>
                        <button type="submit" class="btn-primary" :disabled="savingGroup === 'spaces'"
                                x-text="savingGroup === 'spaces' ? 'Saving…' : 'Save storage settings'"></button>
                    </div>
                </form>

                <!-- SMTP -->
                <form class="card p-6 lg:col-span-2" @submit.prevent="saveSettings('mail')">
                    <h2 class="mb-1 flex items-center gap-2 text-base font-semibold"><?= icon('mail', 'h-4 w-4 text-lagoon-600') ?> Email (SMTP)</h2>
                    <p class="mb-4 text-xs text-ink-500">
                        Powers password resets and email verification. While unset, registration
                        auto-activates accounts and "forgot password" quietly does nothing.
                    </p>

                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div class="sm:col-span-2">
                            <label class="mb-1 block text-sm font-medium">SMTP host</label>
                            <input class="field" x-model="settings.mail.host" placeholder="smtp.example.com">
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">Port</label>
                            <input type="number" class="field" x-model="settings.mail.port" placeholder="587">
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium">Encryption</label>
                            <select class="field" x-model="settings.mail.encryption">
                                <option value="tls">STARTTLS (587)</option>
                                <option value="ssl">SSL (465)</option>
                                <option value="none">None</option>
                            </select>
                        </div>
                        <div class="sm:col-span-2">
                            <label class="mb-1 block text-sm font-medium">Username</label>
                            <input class="field" x-model="settings.mail.username" autocomplete="off">
                        </div>
                        <div class="sm:col-span-2">
                            <label class="mb-1 block text-sm font-medium">
                                Password <span class="font-normal text-ink-400" x-text="settings.mail.password_set ? '(saved — blank keeps it)' : ''"></span>
                            </label>
                            <input type="password" class="field" x-model="settings.mail.password" autocomplete="new-password">
                        </div>
                        <div class="sm:col-span-2">
                            <label class="mb-1 block text-sm font-medium">From address</label>
                            <input type="email" class="field" x-model="settings.mail.from_address" placeholder="no-reply@photos.mv">
                        </div>
                        <div class="sm:col-span-2">
                            <label class="mb-1 block text-sm font-medium">From name</label>
                            <input class="field" x-model="settings.mail.from_name" placeholder="Photos.mv">
                        </div>
                    </div>

                    <div x-show="testResult.mail" x-cloak class="mt-3 rounded-lg px-3 py-2 text-sm"
                         :class="testResult.mail?.ok ? 'bg-lagoon-50 text-lagoon-800 dark:bg-lagoon-900/40 dark:text-lagoon-200' : 'bg-red-50 text-red-700'"
                         x-text="testResult.mail?.ok ? testResult.mail.message : testResult.mail?.error"></div>

                    <div class="mt-4 flex justify-end gap-2">
                        <button type="button" class="btn-ghost border border-ink-200 dark:border-ink-700"
                                @click="testMail()" :disabled="testing === 'mail'"
                                x-text="testing === 'mail' ? 'Sending…' : 'Send me a test email'"></button>
                        <button type="submit" class="btn-primary" :disabled="savingGroup === 'mail'"
                                x-text="savingGroup === 'mail' ? 'Saving…' : 'Save mail settings'"></button>
                    </div>
                </form>
            </div>
        </template>
    </section>
</div>
