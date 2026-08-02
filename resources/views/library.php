<?php
/**
 * @var array  $user
 * @var string $view
 * @var string $accept
 * @var string $apiBase
 * @var string $appUrl
 * @var int    $maxBytes
 * @var int    $chunkSize
 */

use App\Core\Config;
use App\Core\View;

View::layout('layouts.app');

$title = ucfirst($view) . ' · ' . Config::get('app.name');

/*
 * Each section gets its own icon colour. Colour is decoration here, never the
 * only signal — the active item is also marked by its background and
 * aria-current, so this stays readable for colour-blind users.
 */
$nav = [
    'photos'    => ['label' => 'Photos',      'icon' => 'image',   'tint' => 'text-sky-500',     'count' => 'total'],
    'albums'    => ['label' => 'Albums',      'icon' => 'folder',  'tint' => 'text-amber-500',   'count' => 'albums'],
    'favorites' => ['label' => 'Favourites',  'icon' => 'heart',   'tint' => 'text-rose-500',    'count' => 'favorites'],
    'videos'    => ['label' => 'Videos',      'icon' => 'video',   'tint' => 'text-violet-500',  'count' => 'videos'],
    'shared'    => ['label' => 'Shared',      'icon' => 'link',    'tint' => 'text-lagoon-500',  'count' => null],
    'places'    => ['label' => 'Places',      'icon' => 'map-pin', 'tint' => 'text-emerald-500', 'count' => null],
    'trash'     => ['label' => 'Recycle bin', 'icon' => 'trash-2', 'tint' => 'text-ink-400',     'count' => 'trashed'],
];
?>
<div
    x-data="library({ view: '<?= e($view) ?>', maxBytes: <?= (int) $maxBytes ?>, accept: '<?= e($accept) ?>' })"
    @dragover.prevent="dragging = true"
    @dragleave.prevent="dragging = false"
    @drop="handleDrop($event)"
    class="flex min-h-screen"
>
    <!-- ───────────────────────── sidebar ───────────────────────── -->
    <aside class="hidden w-60 shrink-0 border-r border-ink-200 p-4 lg:block dark:border-ink-800">
        <a href="<?= e($appUrl) ?>/photos" class="mb-6 flex items-center gap-2 px-2">
            <span class="grid h-9 w-9 place-items-center rounded-xl bg-gradient-to-br from-lagoon-500 to-lagoon-700 shadow-md shadow-lagoon-600/25">
                <?= icon('camera', 'h-5 w-5 text-white') ?>
            </span>
            <span class="font-semibold"><?= e((string) Config::get('app.name')) ?></span>
        </a>

        <nav class="space-y-1">
            <?php foreach ($nav as $key => $item) : ?>
                <a
                    href="<?= e($appUrl) ?>/<?= e($key) ?>"
                    class="nav-link <?= $view === $key ? 'nav-link-active' : '' ?>"
                    <?= $view === $key ? 'aria-current="page"' : '' ?>
                >
                    <?= icon($item['icon'], 'h-5 w-5 shrink-0 ' . $item['tint']) ?>
                    <span class="flex-1"><?= e($item['label']) ?></span>
                    <?php if ($item['count'] !== null) : ?>
                        <span
                            class="text-xs text-ink-400"
                            x-show="stats"
                            x-text="stats?.<?= e($item['count']) ?> ?? ''"
                            x-cloak
                        ></span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        </nav>

        <!-- storage meter -->
        <div class="mt-8 rounded-lg bg-ink-100 p-3 dark:bg-ink-900">
            <?php
            $quota     = (int) ($user['storage']['quota'] ?? 0);
            $used      = (int) ($user['storage']['used'] ?? 0);
            $unlimited = (bool) ($user['storage']['unlimited'] ?? false);
            $percent   = $unlimited ? 0 : min(100, (float) ($user['storage']['percent'] ?? 0));
            ?>
            <div class="mb-2 flex items-baseline justify-between text-xs">
                <span class="font-medium">Storage</span>
                <span class="text-ink-500">
                    <?= $unlimited ? 'Unlimited' : e(round($percent, 1) . '%') ?>
                </span>
            </div>

            <?php if (! $unlimited) : ?>
                <div
                    class="h-1.5 overflow-hidden rounded-full bg-ink-200 dark:bg-ink-800"
                    role="progressbar"
                    aria-valuenow="<?= e((string) round($percent)) ?>"
                    aria-valuemin="0"
                    aria-valuemax="100"
                    aria-label="Storage used"
                >
                    <div
                        class="h-full rounded-full <?= $percent > 90 ? 'bg-red-500' : 'bg-lagoon-500' ?>"
                        style="width: <?= e((string) max(2, $percent)) ?>%"
                    ></div>
                </div>
            <?php endif; ?>

            <p class="mt-2 text-[11px] text-ink-500">
                <span x-text="formatBytes(stats?.bytes ?? <?= $used ?>)"></span>
                <?php if (! $unlimited) : ?>
                    of <?= e(App\Services\UploadService::humanBytes($quota)) ?>
                <?php endif; ?>
            </p>
        </div>

        <!-- Selecting photos is not discoverable unless it is spelled out. -->
        <div class="mt-8 rounded-xl border border-ink-200 p-3 dark:border-ink-800">
            <p class="mb-2 flex items-center gap-1.5 text-xs font-medium">
                <?= icon('info', 'h-3.5 w-3.5 text-lagoon-500') ?> Selecting photos
            </p>
            <ul class="space-y-1 text-[11px] leading-relaxed text-ink-500">
                <li>Press <kbd class="rounded bg-ink-200 px-1 dark:bg-ink-800">S</kbd> or <strong>Select</strong>, then click photos</li>
                <li><kbd class="rounded bg-ink-200 px-1 dark:bg-ink-800">Ctrl</kbd>/<kbd class="rounded bg-ink-200 px-1 dark:bg-ink-800">⌘</kbd>+click adds one</li>
                <li><kbd class="rounded bg-ink-200 px-1 dark:bg-ink-800">Shift</kbd>+click selects a range</li>
                <li>Or drag a box across the grid</li>
            </ul>
            <p class="mt-2 text-[11px] text-ink-400">
                <kbd class="rounded bg-ink-200 px-1 dark:bg-ink-800">U</kbd> upload ·
                <kbd class="rounded bg-ink-200 px-1 dark:bg-ink-800">/</kbd> search
            </p>
        </div>
    </aside>

    <!-- ───────────────────────── main ───────────────────────── -->
    <div class="flex min-w-0 flex-1 flex-col">
        <header class="sticky top-0 z-20 border-b border-ink-200 bg-ink-50/90 backdrop-blur dark:border-ink-800 dark:bg-ink-950/90">
            <div class="flex items-center gap-3 px-4 py-3">
                <h1 class="text-lg font-semibold lg:hidden"><?= e(ucfirst($view)) ?></h1>

                <div class="relative min-w-0 flex-1 max-w-md">
                    <input
                        x-ref="searchInput"
                        type="search"
                        class="field pl-9"
                        placeholder="Search your photos…"
                        x-model="search"
                        @keydown.enter.prevent="applySearch()"
                        aria-label="Search photos"
                    >
                    <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-ink-400"><?= icon('search', 'h-4 w-4 text-ink-400') ?></span>
                </div>

                <select
                    class="field hidden w-44 sm:block"
                    x-model="cameraFilter"
                    @change="applySearch()"
                    aria-label="Filter by camera"
                >
                    <option value="">All cameras</option>
                    <template x-for="camera in cameras" :key="camera.model">
                        <option :value="camera.model" x-text="`${camera.model} (${camera.count})`"></option>
                    </template>
                </select>

                <!-- select mode: makes plain taps select, no modifier keys -->
                <button
                    class="btn-ghost border"
                    :class="selectMode
                        ? 'border-lagoon-500 bg-lagoon-50 text-lagoon-800 dark:bg-lagoon-900/40 dark:text-lagoon-200'
                        : 'border-ink-200 dark:border-ink-700'"
                    :aria-pressed="selectMode"
                    @click="toggleSelectMode()"
                    title="Select photos by tapping them"
                >
                    <?= icon('check', 'h-4 w-4') ?>
                    <span class="hidden sm:inline" x-text="selectMode ? 'Done' : 'Select'"></span>
                </button>

                <!-- layout switcher -->
                <div class="hidden overflow-hidden rounded-xl border border-ink-200 sm:flex dark:border-ink-700" role="group" aria-label="Layout">
                    <?php foreach ([
                        'justified' => ['rows-3', 'Justified'],
                        'square'    => ['grid-3x3', 'Grid'],
                        'large'     => ['square', 'Large'],
                    ] as $mode => [$iconName, $label]) : ?>
                        <button
                            class="px-2.5 py-2 transition-colors"
                            :class="layout === '<?= e($mode) ?>'
                                ? 'bg-lagoon-600 text-white'
                                : 'text-ink-600 hover:bg-ink-100 dark:text-ink-300 dark:hover:bg-ink-800'"
                            :aria-pressed="layout === '<?= e($mode) ?>'"
                            title="<?= e($label) ?> view"
                            @click="setLayout('<?= e($mode) ?>')"
                        ><?= icon($iconName, 'h-4 w-4') ?></button>
                    <?php endforeach; ?>
                </div>

                <button class="btn-ghost hidden sm:inline-flex" @click="cycleTheme()" :title="`Theme: ${theme}`" aria-label="Change theme">
                    <span x-show="theme === 'system'" x-cloak><?= icon('monitor', 'h-4 w-4') ?></span>
                    <span x-show="theme === 'light'" x-cloak><?= icon('sun', 'h-4 w-4') ?></span>
                    <span x-show="theme === 'dark'" x-cloak><?= icon('moon', 'h-4 w-4') ?></span>
                </button>

                <?php if (! empty($canAdmin)) : ?>
                    <a href="<?= e($appUrl) ?>/admin" class="btn-ghost" title="Admin panel" aria-label="Admin panel"><?= icon('shield', 'h-4 w-4 text-amber-600') ?></a>
                <?php endif; ?>

                <button class="btn-primary px-3 sm:px-4" @click="openFilePicker()">
                    <?= icon('upload', 'h-4 w-4') ?><span class="hidden sm:inline">Upload</span>
                </button>

                <a href="<?= e($appUrl) ?>/settings" class="ml-1 block shrink-0" title="Settings" aria-label="Settings">
                    <?php if (! empty($user['avatar_url'])) : ?>
                        <img src="<?= e((string) $user['avatar_url']) ?>" alt="" class="h-9 w-9 rounded-full object-cover ring-2 ring-lagoon-500/40">
                    <?php else : ?>
                        <span class="grid h-9 w-9 place-items-center rounded-full bg-gradient-to-br from-lagoon-500 to-lagoon-700 text-sm font-semibold text-white">
                            <?= e(mb_strtoupper(mb_substr((string) $user['name'], 0, 1))) ?>
                        </span>
                    <?php endif; ?>
                </a>

                <form method="post" action="<?= e($appUrl) ?>/logout">
                    <button type="submit" class="btn-ghost" title="Sign out" aria-label="Sign out"><?= icon('log-out', 'h-4 w-4') ?></button>
                </form>
            </div>

            <!-- selection action bar -->
            <div
                x-show="selected.length || selectMode"
                x-cloak
                class="flex flex-wrap items-center gap-2 border-t border-ink-200 bg-lagoon-50 px-4 py-2 text-sm dark:border-ink-800 dark:bg-lagoon-900/30"
            >
                <span class="font-medium" x-show="selected.length" x-text="`${selected.length} selected`"></span>
                <span class="text-ink-600 dark:text-ink-300" x-show="selectMode && !selected.length">
                    Click photos to select them
                </span>

                <!-- How to extend a selection, stated rather than assumed. -->
                <span class="hidden items-center gap-1.5 text-xs text-ink-500 md:flex" x-show="selected.length">
                    <?= icon('info', 'h-3.5 w-3.5') ?>
                    <span>
                        <kbd class="rounded bg-white px-1 py-0.5 font-sans shadow-xs dark:bg-ink-800">Shift</kbd>+click
                        for a range ·
                        <kbd class="rounded bg-white px-1 py-0.5 font-sans shadow-xs dark:bg-ink-800">Ctrl</kbd>/<kbd class="rounded bg-white px-1 py-0.5 font-sans shadow-xs dark:bg-ink-800">⌘</kbd>+click
                        to add one
                    </span>
                </span>

                <button class="btn-ghost" @click="selectAll()">Select all</button>
                <button class="btn-ghost" x-show="selected.length" @click="clearSelection()">Clear</button>
                <button class="btn-ghost" x-show="selectMode" @click="exitSelectMode()">Done</button>
                <span class="flex-1"></span>

                <?php if ($view === 'trash') : ?>
                    <button class="btn-primary" @click="restoreSelected()">Restore</button>
                <?php else : ?>
                    <button class="btn-ghost" @click="openAlbumPicker()" title="Add the selection to an album">
                        <?= icon('folder', 'h-4 w-4 text-amber-500') ?><span class="hidden sm:inline">Add to album</span>
                    </button>
                    <button class="btn-ghost" @click="downloadSelection()" title="Download the selection as a ZIP">
                        <?= icon('download', 'h-4 w-4 text-emerald-600') ?><span class="hidden sm:inline">Download</span>
                    </button>
                    <button
                        class="btn-ghost"
                        x-show="selected.length === 1"
                        @click="shareSelected()"
                        title="Create a share link"
                    ><?= icon('share-2', 'h-4 w-4 text-lagoon-600') ?><span class="hidden sm:inline">Share</span></button>
                    <button class="btn-danger" @click="trashSelected()">
                        <?= icon('trash-2', 'h-4 w-4') ?><span class="hidden sm:inline">Move to recycle bin</span>
                    </button>
                <?php endif; ?>
            </div>
        </header>

        <main class="flex-1 p-4 pb-20 lg:pb-4">
            <!-- error toast -->
            <div
                x-show="error"
                x-cloak
                class="mb-4 flex items-start gap-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700"
                role="alert"
            >
                <span class="flex-1" x-text="error"></span>
                <button @click="error = null" aria-label="Dismiss"><?= icon('x', 'h-4 w-4') ?></button>
            </div>

            <!-- success toast -->
            <div
                x-show="notice"
                x-cloak
                x-transition.opacity
                class="mb-4 rounded-lg bg-lagoon-50 px-3 py-2 text-sm text-lagoon-800 dark:bg-lagoon-900/40 dark:text-lagoon-200"
                role="status"
                x-text="notice"
            ></div>

            <!-- album header, shown when viewing a single album -->
            <div x-show="albumFilter" x-cloak class="mb-4">
                <button
                    class="mb-3 inline-flex items-center gap-1.5 text-sm text-ink-500 hover:text-ink-800 dark:hover:text-ink-200"
                    @click="clearAlbumFilter()"
                >
                    <?= icon('arrow-left', 'h-4 w-4') ?> All photos
                </button>

                <div class="flex flex-wrap items-center gap-3">
                    <div class="min-w-0 flex-1">
                        <h2 class="truncate text-xl font-semibold" x-text="currentAlbum?.title || 'Album'"></h2>
                        <p class="text-sm text-ink-500">
                            <span x-text="`${currentAlbum?.photos_count ?? 0} photos`"></span>
                            <span x-show="currentAlbum?.visibility && currentAlbum.visibility !== 'private'"
                                  x-text="` · ${currentAlbum?.visibility}`"></span>
                            <span x-show="currentAlbum?.password_set" class="inline-flex align-middle"> · <?= icon('lock', 'h-3 w-3') ?></span>
                        </p>
                        <p class="mt-1 max-w-2xl text-sm text-ink-500" x-show="currentAlbum?.description"
                           x-text="currentAlbum?.description"></p>
                    </div>

                    <div class="flex flex-wrap gap-2">
                        <button class="btn-primary" @click="openPhotoPicker()"><?= icon('plus', 'h-4 w-4') ?> Add photos</button>
                        <button class="btn-ghost border border-ink-200 dark:border-ink-700"
                                @click="openFilePicker()" title="Upload straight into this album"><?= icon('upload', 'h-4 w-4 text-sky-600') ?> Upload here</button>
                        <button class="btn-ghost border border-ink-200 dark:border-ink-700"
                                @click="downloadAlbum()" x-show="(currentAlbum?.photos_count ?? 0) > 0"
                                title="Download the whole album as a ZIP"><?= icon('download', 'h-4 w-4 text-emerald-600') ?> Download all</button>
                        <button class="btn-ghost border border-ink-200 dark:border-ink-700"
                                @click="openAlbumEditor(currentAlbum)" x-show="currentAlbum"><?= icon('settings', 'h-4 w-4 text-ink-500') ?> Edit album</button>
                        <button class="btn-ghost border border-ink-200 dark:border-ink-700"
                                @click="openShareModal('album', currentAlbum.id)" x-show="currentAlbum"><?= icon('share-2', 'h-4 w-4 text-lagoon-600') ?> Share</button>
                    </div>
                </div>
            </div>

            <?php if ($view === 'albums') : ?>
            <!-- ═══════ albums view ═══════ -->
            <div class="mb-4 flex flex-wrap items-center gap-2">
                <input
                    type="text"
                    class="field max-w-xs"
                    placeholder="New album title…"
                    x-model="newAlbumTitle"
                    @keydown.enter="createAlbum()"
                    aria-label="New album title"
                >
                <button class="btn-primary" :disabled="creatingAlbum || !newAlbumTitle.trim()" @click="createAlbum()">
                    <?= icon('plus', 'h-4 w-4') ?> Create album
                </button>
            </div>

            <div x-show="!loading && !albums.length" x-cloak class="grid place-items-center py-24 text-center">
                <div class="max-w-sm">
                    <div class="mx-auto mb-4 grid h-16 w-16 place-items-center rounded-2xl bg-ink-100 dark:bg-ink-900"><?= icon('folder', 'h-8 w-8 text-amber-500') ?></div>
                    <h2 class="text-lg font-semibold">No albums yet</h2>
                    <p class="mt-1 text-sm text-ink-500">
                        Create one above. To fill it, go to <strong>Photos</strong>, select images
                        (ctrl/⌘-click, or press <kbd class="rounded bg-ink-200 px-1 dark:bg-ink-800">X</kbd>),
                        then choose <strong>Add to album</strong>.
                    </p>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-4">
                <template x-for="album in albums" :key="album.id">
                    <div class="card overflow-hidden">
                        <button
                            class="block aspect-[4/3] w-full cursor-pointer overflow-hidden bg-ink-200 dark:bg-ink-800"
                            @click="openAlbum(album)"
                            :aria-label="`Open album ${album.title}`"
                        >
                            <img
                                x-show="album.cover_url"
                                :src="album.cover_url"
                                :alt="album.title"
                                class="h-full w-full object-cover transition-transform hover:scale-105"
                                loading="lazy"
                            >
                            <span x-show="!album.cover_url" class="grid h-full w-full place-items-center"><?= icon('folder', 'h-8 w-8 text-ink-400') ?></span>
                        </button>
                        <div class="p-3">
                            <p class="truncate font-medium" x-text="album.title"></p>
                            <p class="text-xs text-ink-500">
                                <span x-text="`${album.photos_count} photos`"></span>
                                <span x-show="album.visibility !== 'private'" x-text="` · ${album.visibility}`"></span>
                                <span x-show="album.password_set" class="inline-flex align-middle"> · <?= icon('lock', 'h-3 w-3') ?></span>
                            </p>
                            <div class="mt-2 flex flex-wrap gap-1 text-xs">
                                <button class="btn-ghost px-2 py-1" @click="openAlbum(album)">Open</button>
                                <button class="btn-ghost px-2 py-1" @click="openAlbumEditor(album)"><?= icon('settings', 'h-3.5 w-3.5 text-ink-500') ?> Edit</button>
                                <button class="btn-ghost px-2 py-1" @click="openShareModal('album', album.id)"><?= icon('share-2', 'h-3.5 w-3.5 text-lagoon-600') ?> Share</button>
                            </div>
                        </div>
                    </div>
                </template>
            </div>
            <?php endif; ?>

            <?php if ($view === 'shared') : ?>
            <!-- ═══════ shared links view ═══════ -->
            <div x-show="!loading && !shares.length" x-cloak class="grid place-items-center py-24 text-center">
                <div class="max-w-sm">
                    <div class="mx-auto mb-4 grid h-16 w-16 place-items-center rounded-2xl bg-ink-100 dark:bg-ink-900"><?= icon('link', 'h-8 w-8 text-lagoon-500') ?></div>
                    <h2 class="text-lg font-semibold">No share links yet</h2>
                    <p class="mt-1 text-sm text-ink-500">
                        Select a photo and press <strong>Share</strong>, or share an album from the Albums tab.
                        Every link you create shows up here.
                    </p>
                </div>
            </div>

            <div class="space-y-3">
                <template x-for="entry in shares" :key="entry.id">
                    <div class="card flex flex-wrap items-center gap-3 p-4">
                        <span class="text-ink-400"><template x-if="entry.type === 'album'"><span><?= icon('folder', 'h-5 w-5') ?></span></template><template x-if="entry.type !== 'album'"><span><?= icon('image', 'h-5 w-5') ?></span></template></span>

                        <div class="min-w-0 flex-1">
                            <p class="truncate font-medium" x-text="entry.subject_title || `${entry.type} #${entry.subject_id}`"></p>
                            <p class="truncate text-xs text-ink-500" x-text="entry.url"></p>
                            <p class="mt-0.5 text-xs text-ink-400">
                                <span x-text="`${entry.views} views · ${entry.downloads} downloads`"></span>
                                <span x-show="entry.password_set"> · locked</span>
                                <span x-show="!entry.allow_download"> · downloads off</span>
                                <span x-show="entry.expires_at" x-text="` · expires ${new Date(entry.expires_at.replace(' ', 'T') + 'Z').toLocaleDateString()}`"></span>
                            </p>

                            <!-- Client picks: the reason a photographer opens this screen. -->
                            <button
                                x-show="entry.favorites_count > 0"
                                x-cloak
                                class="mt-1.5 inline-flex items-center gap-1.5 rounded-full bg-rose-50 px-2.5 py-1 text-xs font-medium text-rose-700 hover:bg-rose-100 dark:bg-rose-900/30 dark:text-rose-200"
                                @click="openSelections(entry)"
                            >
                                <?= icon('heart', 'h-3.5 w-3.5 fill-current') ?>
                                <span x-text="`${entry.favorites_count} client pick${entry.favorites_count === 1 ? '' : 's'} — view`"></span>
                            </button>
                            <span x-show="entry.allow_favorites && !entry.favorites_count" x-cloak
                                  class="mt-1.5 block text-xs text-ink-400">No client picks yet</span>
                        </div>

                        <span
                            class="rounded-full px-2 py-0.5 text-xs font-medium"
                            :class="{
                                'bg-lagoon-50 text-lagoon-700 dark:bg-lagoon-900/40 dark:text-lagoon-200': shareState(entry) === 'active',
                                'bg-amber-50 text-amber-700': shareState(entry) === 'expired',
                                'bg-ink-100 text-ink-500 dark:bg-ink-800 dark:text-ink-400': shareState(entry) === 'revoked'
                            }"
                            x-text="shareState(entry)"
                        ></span>

                        <div class="flex gap-1">
                            <a class="btn-ghost px-2 py-1 text-xs" :href="entry.url" target="_blank" rel="noopener"
                               x-show="shareState(entry) === 'active'">Open</a>
                            <button class="btn-ghost px-2 py-1 text-xs" @click="copyShareLink(entry)"
                                    x-show="shareState(entry) === 'active'"
                                    x-text="copiedShareId === entry.id ? 'Copied' : 'Copy'"></button>
                            <button class="btn-ghost px-2 py-1 text-xs text-red-600" @click="revokeShare(entry)"
                                    x-show="shareState(entry) === 'active'">Revoke</button>
                            <button class="btn-ghost px-2 py-1 text-xs" @click="renewShare(entry)"
                                    x-show="shareState(entry) !== 'active'"
                                    title="Create a fresh link; the old one stays dead"><?= icon('refresh-cw', 'h-3.5 w-3.5') ?> New link</button>
                        </div>
                    </div>
                </template>
            </div>
            <?php endif; ?>

            <!-- loading skeleton -->
            <div x-show="loading<?= in_array($view, ['albums', 'shared'], true) ? ' && false' : '' ?>" class="grid grid-cols-2 gap-1 sm:grid-cols-4 lg:grid-cols-6">
                <template x-for="i in 18" :key="i">
                    <div class="aspect-square animate-pulse rounded bg-ink-200 dark:bg-ink-800"></div>
                </template>
            </div>

            <!-- empty state -->
            <div
                x-show="<?= in_array($view, ['albums', 'shared'], true) ? 'false' : '!loading && !photos.length' ?>"
                x-cloak
                class="grid place-items-center py-24 text-center"
            >
                <div class="max-w-sm">
                    <div class="mx-auto mb-4 grid h-16 w-16 place-items-center rounded-2xl bg-ink-100 dark:bg-ink-900"><?= icon($view === 'trash' ? 'trash-2' : 'camera', 'h-8 w-8 ' . ($view === 'trash' ? 'text-ink-400' : 'text-lagoon-500')) ?></div>
                    <h2 class="text-lg font-semibold">
                        <?= $view === 'trash' ? 'The recycle bin is empty' : 'Nothing here yet' ?>
                    </h2>
                    <p class="mt-1 text-sm text-ink-500">
                        <?php if ($view === 'trash') : ?>
                            Deleted photos stay here for 30 days before they are removed for good.
                        <?php else : ?>
                            Drag photos anywhere on this page, or press
                            <kbd class="rounded bg-ink-200 px-1 dark:bg-ink-800">U</kbd> to choose files.
                            JPEG, HEIC, RAW, TIFF, video — all handled.
                        <?php endif; ?>
                    </p>

                    <?php if ($view !== 'trash') : ?>
                        <button class="btn-primary mt-6" @click="openFilePicker()">Select photos</button>
                    <?php endif; ?>
                </div>
            </div>

            <!-- the grid; rendered imperatively by PhotoGrid -->
            <div x-ref="grid" class="min-h-4 <?= in_array($view, ['albums', 'shared'], true) ? 'hidden' : '' ?>"></div>

            <!-- infinite scroll sentinel -->
            <div
                x-show="<?= in_array($view, ['albums', 'shared'], true) ? 'false' : 'hasMore' ?>"
                x-intersect.margin.600px="loadMore()"
                class="grid place-items-center py-8 text-sm text-ink-400"
            >
                <span x-show="loadingMore" x-cloak>Loading more…</span>
            </div>
        </main>
    </div>

    <!-- ───────────────────────── mobile bottom nav ───────────────────────── -->
    <nav
        class="fixed inset-x-0 bottom-0 z-30 flex border-t border-ink-200 bg-white/95 backdrop-blur lg:hidden dark:border-ink-800 dark:bg-ink-950/95"
        aria-label="Primary"
    >
        <?php foreach ([
            'photos'    => ['image', 'Photos', 'text-sky-500'],
            'albums'    => ['folder', 'Albums', 'text-amber-500'],
            'favorites' => ['heart', 'Favs', 'text-rose-500'],
            'videos'    => ['video', 'Videos', 'text-violet-500'],
            'shared'    => ['link', 'Shared', 'text-lagoon-500'],
            'trash'     => ['trash-2', 'Bin', 'text-ink-400'],
        ] as $key => [$iconName, $label, $tint]) : ?>
            <a
                href="<?= e($appUrl) ?>/<?= e($key) ?>"
                class="flex flex-1 flex-col items-center gap-0.5 py-2 text-[11px] <?= $view === $key ? 'font-semibold text-lagoon-700 dark:text-lagoon-300' : 'text-ink-500' ?>"
                <?= $view === $key ? 'aria-current="page"' : '' ?>
            >
                <?= icon($iconName, 'h-5 w-5 ' . $tint) ?>
                <?= e($label) ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <!-- ─────────────────────── client selections ─────────────────────── -->
    <div
        x-show="selections.open"
        x-cloak
        class="fixed inset-0 z-40 grid place-items-center overflow-y-auto bg-black/50 p-4"
        @keydown.escape.window="selections.open = false"
    >
        <div class="card my-8 flex max-h-[85vh] w-full max-w-4xl flex-col p-5"
             @click.outside="selections.open = false" role="dialog" aria-label="Client selections">
            <div class="mb-4 flex flex-wrap items-center gap-3">
                <div class="min-w-0 flex-1">
                    <h2 class="flex items-center gap-2 text-lg font-semibold">
                        <?= icon('heart', 'h-5 w-5 fill-current text-rose-500') ?>
                        Client picks
                    </h2>
                    <p class="truncate text-sm text-ink-500"
                       x-text="`${selections.share?.subject_title || ''} · ${selections.total} pick(s) from ${selections.clients.length} client(s)`"></p>
                </div>

                <button class="btn-primary" x-show="selections.photos.length" @click="albumFromSelections()">
                    <?= icon('folder', 'h-4 w-4') ?> Make an album from these
                </button>
                <button class="btn-ghost" @click="selections.open = false">Close</button>
            </div>

            <p x-show="selections.loading" class="py-10 text-center text-sm text-ink-500">Loading…</p>

            <div class="flex-1 overflow-y-auto" x-show="!selections.loading">
                <!-- who picked what -->
                <div class="mb-4 flex flex-wrap gap-2" x-show="selections.clients.length">
                    <template x-for="client in selections.clients" :key="client.name + client.first_at">
                        <span class="inline-flex items-center gap-1.5 rounded-full bg-ink-100 px-3 py-1 text-xs dark:bg-ink-800">
                            <?= icon('user', 'h-3.5 w-3.5 text-ink-400') ?>
                            <strong x-text="client.name"></strong>
                            <span class="text-ink-500" x-text="`${client.count} pick${client.count === 1 ? '' : 's'}`"></span>
                        </span>
                    </template>
                </div>

                <!-- most-wanted first -->
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
                    <template x-for="entry in selections.photos" :key="entry.photo?.public_id || Math.random()">
                        <div class="card overflow-hidden">
                            <div class="relative aspect-square bg-ink-200 dark:bg-ink-800">
                                <img x-show="selectionThumb(entry)" :src="selectionThumb(entry)" alt=""
                                     class="h-full w-full object-cover" loading="lazy">
                                <span class="absolute left-1.5 top-1.5 inline-flex items-center gap-1 rounded-full bg-rose-500 px-2 py-0.5 text-xs font-semibold text-white">
                                    <?= icon('heart', 'h-3 w-3 fill-current') ?>
                                    <span x-text="entry.count"></span>
                                </span>
                            </div>
                            <div class="p-2 text-xs">
                                <p class="truncate font-medium" x-text="entry.photo?.filename || 'Photo'"></p>
                                <p class="truncate text-ink-500" x-text="entry.pickers.join(', ')"></p>
                            </div>
                        </div>
                    </template>
                </div>

                <p x-show="!selections.photos.length" x-cloak class="py-10 text-center text-sm text-ink-500">
                    No picks yet. Send the link to your client and their favourites will appear here.
                </p>
            </div>
        </div>
    </div>

    <!-- ───────────────────────── album editor ───────────────────────── -->
    <div
        x-show="albumEditor.open"
        x-cloak
        class="fixed inset-0 z-40 grid place-items-center overflow-y-auto bg-black/50 p-4"
        @keydown.escape.window="albumEditor.open = false"
    >
        <div class="card my-8 w-full max-w-md p-5" @click.outside="albumEditor.open = false" role="dialog" aria-label="Album settings">
            <h2 class="mb-4 text-lg font-semibold">Album settings</h2>

            <form @submit.prevent="saveAlbumEditor">
                <label class="mb-1 block text-sm font-medium" for="ae-title">Title</label>
                <input id="ae-title" class="field" required minlength="1" maxlength="191" x-model="albumEditor.title">

                <label class="mb-1 mt-4 block text-sm font-medium" for="ae-desc">Description</label>
                <textarea id="ae-desc" class="field" rows="3" maxlength="5000" x-model="albumEditor.description"></textarea>

                <label class="mb-1 mt-4 block text-sm font-medium" for="ae-vis">Who can see it</label>
                <select id="ae-vis" class="field" x-model="albumEditor.visibility">
                    <option value="private">Private — only me</option>
                    <option value="public">Public — anyone with the link</option>
                    <option value="password">Password protected</option>
                    <option value="shared">Shared with specific people</option>
                    <option value="collaborative">Collaborative</option>
                    <option value="hidden">Hidden</option>
                </select>

                <div x-show="albumEditor.visibility === 'password'" x-cloak class="mt-3">
                    <label class="mb-1 block text-sm font-medium" for="ae-pass">
                        Album password
                        <span class="font-normal text-ink-400" x-show="albumEditor.passwordSet">(saved — blank keeps it)</span>
                    </label>
                    <input id="ae-pass" type="text" class="field" minlength="4" maxlength="191"
                           autocomplete="off" x-model="albumEditor.password" placeholder="At least 4 characters">
                </div>

                <div class="mt-4 space-y-2">
                    <label class="flex items-center gap-2 text-sm">
                        <input type="checkbox" class="rounded border-ink-300" x-model="albumEditor.allow_downloads">
                        Allow downloading originals
                    </label>
                    <label class="flex items-center gap-2 text-sm">
                        <input type="checkbox" class="rounded border-ink-300" x-model="albumEditor.allow_comments">
                        Allow comments
                    </label>
                </div>

                <div class="mt-5 flex items-center gap-2">
                    <button
                        type="button"
                        class="btn-ghost px-2 text-sm text-red-600"
                        @click="deleteAlbum({ id: albumEditor.id, title: albumEditor.title })"
                    >Delete album</button>
                    <span class="flex-1"></span>
                    <button type="button" class="btn-ghost" @click="albumEditor.open = false">Cancel</button>
                    <button type="submit" class="btn-primary" :disabled="albumEditor.busy">
                        <span x-show="!albumEditor.busy">Save changes</span>
                        <span x-show="albumEditor.busy" x-cloak>Saving…</span>
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- ───────────────── add photos to this album ───────────────── -->
    <div
        x-show="photoPicker.open"
        x-cloak
        class="fixed inset-0 z-40 grid place-items-center bg-black/50 p-4"
        @keydown.escape.window="photoPicker.open = false"
    >
        <div class="card flex max-h-[85vh] w-full max-w-3xl flex-col p-5" @click.outside="photoPicker.open = false"
             role="dialog" aria-label="Add photos to album">
            <div class="mb-3 flex items-center gap-3">
                <div>
                    <h2 class="text-lg font-semibold">Add photos</h2>
                    <p class="text-sm text-ink-500" x-text="`${photoPicker.chosen.length} selected`"></p>
                </div>
                <span class="flex-1"></span>
                <button class="btn-ghost" @click="photoPicker.open = false">Cancel</button>
                <button class="btn-primary" :disabled="photoPicker.busy || !photoPicker.chosen.length"
                        @click="addPickedToCurrentAlbum()"
                        x-text="photoPicker.busy ? 'Adding…' : `Add ${photoPicker.chosen.length}`"></button>
            </div>

            <p x-show="photoPicker.loading" class="py-10 text-center text-sm text-ink-500">Loading your photos…</p>

            <p x-show="!photoPicker.loading && !photoPicker.items.length" x-cloak
               class="py-10 text-center text-sm text-ink-500">
                Every photo in your library is already in this album.
            </p>

            <div class="grid flex-1 grid-cols-3 gap-2 overflow-y-auto sm:grid-cols-4 md:grid-cols-6">
                <template x-for="photo in photoPicker.items" :key="photo.public_id">
                    <button
                        type="button"
                        class="relative aspect-square overflow-hidden rounded-lg bg-ink-200 dark:bg-ink-800"
                        :class="isPicked(photo.public_id) && 'ring-4 ring-lagoon-500'"
                        @click="togglePicked(photo.public_id)"
                        :aria-pressed="isPicked(photo.public_id)"
                        :aria-label="photo.filename"
                    >
                        <img x-show="pickerThumb(photo)" :src="pickerThumb(photo)" alt=""
                             class="h-full w-full object-cover" loading="lazy">
                        <span x-show="!pickerThumb(photo)" class="grid h-full w-full place-items-center text-[10px] text-ink-500">
                            processing…
                        </span>
                        <span x-show="isPicked(photo.public_id)" x-cloak
                              class="absolute right-1 top-1 grid h-5 w-5 place-items-center rounded-full bg-lagoon-600 text-white"><?= icon('check', 'h-3 w-3') ?></span>
                    </button>
                </template>
            </div>
        </div>
    </div>

    <!-- ───────────────────────── album picker ───────────────────────── -->
    <div
        x-show="albumPicker.open"
        x-cloak
        class="fixed inset-0 z-40 grid place-items-center bg-black/50 p-4"
        @keydown.escape.window="albumPicker.open = false"
    >
        <div class="card w-full max-w-sm p-5" @click.outside="albumPicker.open = false" role="dialog" aria-label="Add to album">
            <h2 class="mb-1 text-lg font-semibold">Add to album</h2>
            <p class="mb-4 text-sm text-ink-500" x-text="`${selected.length} photo${selected.length === 1 ? '' : 's'} selected`"></p>

            <div class="max-h-64 space-y-1 overflow-y-auto">
                <template x-for="album in albums" :key="album.id">
                    <button
                        class="flex w-full items-center gap-3 rounded-xl px-3 py-2 text-left text-sm transition-colors hover:bg-ink-100 disabled:opacity-50 dark:hover:bg-ink-800"
                        :disabled="albumPicker.busy"
                        @click="addSelectedToAlbum(album)"
                    >
                        <span class="grid h-10 w-10 shrink-0 place-items-center overflow-hidden rounded-lg bg-ink-200 dark:bg-ink-800">
                            <img x-show="album.cover_url" :src="album.cover_url" alt="" class="h-full w-full object-cover">
                            <span x-show="!album.cover_url"><?= icon('folder', 'h-5 w-5 text-ink-400') ?></span>
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate font-medium" x-text="album.title"></span>
                            <span class="block text-xs text-ink-500" x-text="`${album.photos_count} photos`"></span>
                        </span>
                        <?= icon('plus', 'h-4 w-4 text-ink-400') ?>
                    </button>
                </template>

                <p x-show="!albums.length" x-cloak class="px-3 py-4 text-center text-sm text-ink-500">
                    You have no albums yet — create one below.
                </p>
            </div>

            <div class="mt-4 border-t border-ink-200 pt-4 dark:border-ink-800">
                <label class="mb-1 block text-sm font-medium" for="picker-new">New album</label>
                <div class="flex gap-2">
                    <input
                        id="picker-new"
                        type="text"
                        class="field flex-1"
                        placeholder="Album title…"
                        x-model="albumPicker.newTitle"
                        @keydown.enter.prevent="createAlbumWithSelection()"
                    >
                    <button
                        class="btn-primary shrink-0"
                        :disabled="albumPicker.busy || !albumPicker.newTitle.trim()"
                        @click="createAlbumWithSelection()"
                    ><?= icon('plus', 'h-4 w-4') ?> Create &amp; add</button>
                </div>
            </div>

            <div class="mt-4 flex justify-end">
                <button class="btn-ghost" @click="albumPicker.open = false">Cancel</button>
            </div>
        </div>
    </div>

    <!-- ───────────────────────── share modal ───────────────────────── -->
    <div
        x-show="shareModal.open"
        x-cloak
        class="fixed inset-0 z-40 grid place-items-center bg-black/50 p-4"
        @keydown.escape.window="shareModal.open = false"
    >
        <div class="card w-full max-w-sm p-5" @click.outside="shareModal.open = false" role="dialog" aria-label="Share">
            <h2 class="mb-1 text-lg font-semibold">
                Share <span x-text="shareModal.type === 'album' ? 'album' : 'photo'"></span>
            </h2>

            <!-- step 1: options -->
            <template x-if="shareModal.step === 'options'">
                <form @submit.prevent="createShare">
                    <p class="mb-4 text-sm text-ink-500">Anyone with the link can view. Narrow it below if you need to.</p>

                    <label class="flex items-center gap-2 text-sm">
                        <input type="checkbox" x-model="shareModal.allow_download" class="rounded border-ink-300">
                        Allow downloading originals
                    </label>

                    <label class="mt-2 flex items-start gap-2 text-sm">
                        <input type="checkbox" x-model="shareModal.allow_favorites" class="mt-0.5 rounded border-ink-300">
                        <span>
                            Let clients pick favourites
                            <span class="block text-xs text-ink-500">
                                They tap a heart on photos they want; you see the picks here.
                            </span>
                        </span>
                    </label>

                    <label class="mb-1 mt-4 block text-sm font-medium" for="share-password">Password <span class="font-normal text-ink-400">(optional)</span></label>
                    <input id="share-password" type="text" class="field" x-model="shareModal.password" autocomplete="off" minlength="4">

                    <label class="mb-1 mt-4 block text-sm font-medium" for="share-expiry">Expires</label>
                    <select id="share-expiry" class="field" x-model="shareModal.expires_days">
                        <option value="">Never</option>
                        <option value="1">After 1 day</option>
                        <option value="7">After 7 days</option>
                        <option value="30">After 30 days</option>
                        <option value="90">After 90 days</option>
                    </select>

                    <div class="mt-5 flex justify-end gap-2">
                        <button type="button" class="btn-ghost" @click="shareModal.open = false">Cancel</button>
                        <button type="submit" class="btn-primary" :disabled="shareModal.creating">
                            <span x-show="!shareModal.creating">Create link</span>
                            <span x-show="shareModal.creating" x-cloak>Creating…</span>
                        </button>
                    </div>
                </form>
            </template>

            <!-- step 2: the link -->
            <template x-if="shareModal.step === 'link'">
                <div>
                    <p class="mb-3 text-sm text-ink-500">Your link is ready — send it to anyone:</p>
                    <div class="flex gap-2">
                        <input type="text" class="field flex-1 text-xs" readonly :value="shareModal.url" @focus="$event.target.select()">
                        <button class="btn-primary shrink-0" @click="copyShareUrl()" x-text="shareModal.copied ? 'Copied' : 'Copy'"></button>
                    </div>
                    <p class="mt-3 text-xs text-ink-400">
                        Manage or revoke it any time from the <strong>Shared</strong> tab.
                    </p>
                    <div class="mt-4 flex justify-end gap-2">
                        <a class="btn-ghost border border-ink-200 dark:border-ink-700" :href="shareModal.url" target="_blank" rel="noopener">Open</a>
                        <button class="btn-primary" @click="shareModal.open = false">Done</button>
                    </div>
                </div>
            </template>
        </div>
    </div>

    <!-- ───────────────────────── upload panel ───────────────────────── -->
    <div
        x-show="showUploader && uploads.length"
        x-cloak
        x-transition.opacity
        class="fixed bottom-16 right-4 z-30 w-80 max-w-[calc(100vw-2rem)] lg:bottom-4"
    >
        <div class="card overflow-hidden">
            <div class="flex items-center gap-2 border-b border-ink-200 px-3 py-2 text-sm dark:border-ink-800">
                <strong class="flex-1">
                    Uploads
                    <span class="font-normal text-ink-500" x-text="`${uploadStats.done + uploadStats.duplicate}/${uploadStats.total}`"></span>
                </strong>
                <button class="text-ink-400 hover:text-ink-700" @click="clearFinishedUploads()" title="Clear finished"><?= icon('circle-check', 'h-4 w-4') ?></button>
                <button class="text-ink-400 hover:text-ink-700" @click="showUploader = false" aria-label="Hide uploads"><?= icon('x', 'h-4 w-4') ?></button>
            </div>

            <ul class="max-h-72 divide-y divide-ink-100 overflow-y-auto text-sm dark:divide-ink-800">
                <template x-for="entry in uploads" :key="entry.id">
                    <li class="px-3 py-2">
                        <div class="flex items-center gap-2">
                            <span class="min-w-0 flex-1 truncate" :title="entry.name" x-text="entry.name"></span>
                            <span class="shrink-0 text-xs text-ink-500" x-text="stateLabel(entry.state)"></span>
                        </div>

                        <div
                            class="mt-1.5 h-1 overflow-hidden rounded-full bg-ink-200 dark:bg-ink-800"
                            role="progressbar"
                            :aria-valuenow="entry.progress"
                            aria-valuemin="0"
                            aria-valuemax="100"
                        >
                            <div
                                class="h-full rounded-full transition-all"
                                :class="{
                                    'bg-red-500': entry.state === 'failed',
                                    'bg-ink-400': entry.state === 'cancelled' || entry.state === 'duplicate',
                                    'bg-lagoon-500': !['failed','cancelled','duplicate'].includes(entry.state)
                                }"
                                :style="`width: ${entry.state === 'duplicate' ? 100 : entry.progress}%`"
                            ></div>
                        </div>

                        <p class="mt-1 text-xs text-red-600" x-show="entry.error" x-text="entry.error" x-cloak></p>

                        <div class="mt-1 flex gap-2 text-xs">
                            <button
                                x-show="['failed','cancelled'].includes(entry.state)"
                                class="text-lagoon-700 hover:underline"
                                @click="retryUpload(entry)"
                                x-cloak
                            >Retry</button>
                            <button
                                x-show="['queued','hashing','uploading'].includes(entry.state)"
                                class="text-ink-500 hover:underline"
                                @click="cancelUpload(entry)"
                                x-cloak
                            >Cancel</button>
                        </div>
                    </li>
                </template>
            </ul>
        </div>
    </div>

    <!-- drag overlay -->
    <div
        x-show="dragging"
        x-cloak
        class="pointer-events-none fixed inset-0 z-40 grid place-items-center bg-lagoon-600/20 backdrop-blur-sm"
    >
        <div class="rounded-2xl border-2 border-dashed border-lagoon-500 bg-white/95 px-10 py-8 text-center shadow-xl dark:bg-ink-900/95">
            <?= icon('cloud-upload', 'mx-auto h-10 w-10 text-lagoon-600') ?>
            <p class="mt-2 font-semibold">Drop to upload</p>
            <p class="text-sm text-ink-500">Folders are supported</p>
        </div>
    </div>

    <input
        x-ref="fileInput"
        type="file"
        multiple
        class="hidden"
        accept="<?= e($accept) ?>"
        @change="handleFileInput($event)"
    >
</div>
