<?php
/**
 * Public share gallery. Anonymous; data is embedded as JSON and rendered by
 * the `share` Alpine component (grid + PhotoSwipe from the same bundle).
 *
 * @var array  $share
 * @var string $title
 * @var string $owner
 * @var array  $photos
 */

use App\Core\Config;
use App\Core\View;

View::layout('layouts.app');

$appName = (string) Config::get('app.name');
$count   = count($photos);
$payload = [
    'token'           => $share['token'],
    'allow_download'  => (bool) $share['allow_download'],
    'allow_favorites' => (bool) ($share['allow_favorites'] ?? true),
    'photos'          => $photos,
];
?>
<div x-data="share" class="min-h-screen">
    <header class="border-b border-ink-200 dark:border-ink-800">
        <div class="mx-auto flex max-w-6xl items-center gap-3 px-4 py-4">
            <span class="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-gradient-to-br from-lagoon-500 to-lagoon-700">
                <?= icon('camera', 'h-5 w-5 text-white') ?>
            </span>
            <div class="min-w-0 flex-1">
                <h1 class="truncate text-lg font-semibold"><?= e($title) ?></h1>
                <p class="truncate text-xs text-ink-500">
                    <?= e($count) ?> item<?= $count === 1 ? '' : 's' ?>
                    <?php if ($owner !== '') : ?> · shared by <?= e($owner) ?><?php endif; ?>
                    · <?= e($appName) ?>
                </p>
            </div>
            <?php if ((bool) $share['allow_download'] && $count > 0) : ?>
                <a class="btn-primary shrink-0" :href="downloadAllUrl" title="Download every photo as a ZIP">
                    <?= icon('download', 'h-4 w-4') ?>
                    <span class="hidden sm:inline">Download all</span>
                </a>
            <?php endif; ?>
        </div>

        <?php if ($count > 0) : ?>
            <!-- viewer controls: layout + slideshow -->
            <div class="mx-auto flex max-w-6xl flex-wrap items-center gap-2 px-4 pb-3">
                <span class="text-xs text-ink-500">View</span>

                <div class="flex overflow-hidden rounded-xl border border-ink-200 dark:border-ink-700" role="group" aria-label="Layout">
                    <?php foreach ([
                        'justified' => ['rows-3', 'Justified'],
                        'square'    => ['grid-3x3', 'Grid'],
                        'large'     => ['square', 'Large'],
                    ] as $mode => [$iconName, $label]) : ?>
                        <button
                            class="flex items-center gap-1.5 px-3 py-1.5 text-sm transition-colors"
                            :class="layout === '<?= e($mode) ?>'
                                ? 'bg-lagoon-600 text-white'
                                : 'text-ink-600 hover:bg-ink-100 dark:text-ink-300 dark:hover:bg-ink-800'"
                            :aria-pressed="layout === '<?= e($mode) ?>'"
                            title="<?= e($label) ?> view"
                            @click="setLayout('<?= e($mode) ?>')"
                        >
                            <?= icon($iconName, 'h-4 w-4') ?>
                            <span class="hidden sm:inline"><?= e($label) ?></span>
                        </button>
                    <?php endforeach; ?>
                </div>

                <button class="btn-ghost border border-ink-200 text-sm dark:border-ink-700" @click="toggleSlideshow()">
                    <span class="flex items-center gap-1.5" x-show="!slideshow">
                        <?= icon('play', 'h-4 w-4') ?> Slideshow
                    </span>
                    <span class="flex items-center gap-1.5" x-show="slideshow" x-cloak>
                        <?= icon('pause', 'h-4 w-4') ?> Stop
                    </span>
                </button>

                <?php if ((bool) ($share['allow_favorites'] ?? true)) : ?>
                    <!-- Show only what this client picked. -->
                    <button
                        class="btn-ghost border text-sm"
                        :class="showOnlyFavorites
                            ? 'border-rose-400 bg-rose-50 text-rose-700 dark:bg-rose-900/30 dark:text-rose-200'
                            : 'border-ink-200 dark:border-ink-700'"
                        :aria-pressed="showOnlyFavorites"
                        x-show="favoriteTotal > 0"
                        x-cloak
                        @click="toggleFavoritesFilter()"
                    >
                        <?= icon('heart', 'h-4 w-4') ?>
                        <span x-text="showOnlyFavorites ? 'Show all' : `My picks (${favoriteTotal})`"></span>
                    </button>
                <?php endif; ?>

                <span class="flex-1"></span>
                <span class="hidden text-xs text-ink-400 sm:inline">Click a photo to enlarge</span>
            </div>

            <?php if ((bool) ($share['allow_favorites'] ?? true)) : ?>
                <!-- Proofing instructions: the heart is not obvious otherwise. -->
                <div class="mx-auto max-w-6xl px-4 pb-3">
                    <div class="flex flex-wrap items-center gap-2 rounded-xl border border-rose-200 bg-rose-50/70 px-3 py-2 text-sm dark:border-rose-900/50 dark:bg-rose-900/20">
                        <?= icon('heart', 'h-4 w-4 shrink-0 text-rose-500') ?>
                        <span class="text-ink-700 dark:text-ink-200">
                            <strong>Choosing your favourites?</strong>
                            Tap the heart on any photo — <?= e($owner !== '' ? $owner : 'the photographer') ?> will see your picks.
                        </span>
                        <span class="flex-1"></span>
                        <span class="text-xs text-ink-500" x-show="clientName" x-cloak
                              x-text="`Saving as ${clientName}`"></span>
                        <button class="text-xs text-rose-700 underline dark:text-rose-300"
                                x-show="clientName" x-cloak
                                @click="pendingName = clientName; askingName = true">change</button>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </header>

    <!-- transient error -->
    <div x-show="error" x-cloak
         class="mx-auto mb-2 max-w-6xl px-4">
        <p class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert" x-text="error"></p>
    </div>

    <!-- who is picking? asked once, after the first heart -->
    <div x-show="askingName" x-cloak
         class="fixed inset-0 z-40 grid place-items-center bg-black/50 p-4"
         @keydown.escape.window="askingName = false">
        <div class="card w-full max-w-sm p-5" @click.outside="askingName = false" role="dialog" aria-label="Your name">
            <h2 class="text-lg font-semibold">Nice pick!</h2>
            <p class="mt-1 mb-4 text-sm text-ink-500">
                What should we call you? This lets the photographer tell your selection
                apart from anyone else viewing this gallery. Optional.
            </p>

            <form @submit.prevent="saveName">
                <label class="mb-1 block text-sm font-medium" for="client-name">Your name</label>
                <input id="client-name" class="field" maxlength="80" x-model="pendingName"
                       placeholder="e.g. Aishath" x-ref="nameInput">

                <div class="mt-4 flex justify-end gap-2">
                    <button type="button" class="btn-ghost" @click="askingName = false">Skip</button>
                    <button type="submit" class="btn-primary">Save</button>
                </div>
            </form>
        </div>
    </div>

    <main class="mx-auto max-w-6xl px-4 py-4">
        <?php if ($count === 0) : ?>
            <div class="grid place-items-center py-24 text-center">
                <div class="max-w-sm">
                    <div class="mx-auto mb-4 grid h-16 w-16 place-items-center rounded-2xl bg-ink-100 dark:bg-ink-900">
                        <?= icon('folder-open', 'h-7 w-7 text-ink-400') ?>
                    </div>
                    <h2 class="text-lg font-semibold">Nothing here yet</h2>
                    <p class="mt-1 text-sm text-ink-500">
                        This album has no photos in it yet. The link stays valid — anything added
                        later will appear here automatically.
                    </p>
                </div>
            </div>
        <?php endif; ?>

        <div x-ref="grid" class="min-h-8"></div>
    </main>

    <footer class="pb-8 pt-2 text-center text-xs text-ink-400">
        Shared privately via <?= e($appName) ?>. Please respect the owner's photos.
    </footer>

    <script type="application/json" id="share-data"><?=
        // JSON in a data script tag is inert under CSP; the escaper below
        // keeps a hostile caption from closing the tag early.
        str_replace('</', '<\/', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}')
    ?></script>
</div>
