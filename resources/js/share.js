/**
 * Public share gallery: renders the embedded photo JSON with the same
 * justified grid + PhotoSwipe the library uses. No auth, no API calls for the
 * photos — everything the page needs was server-rendered into #share-data.
 *
 * Viewers pick their own layout (a client reviewing proofs wants big tiles;
 * someone scanning 300 shots wants small squares), can run a slideshow, and —
 * when the photographer allows it — mark favourites so their picks come back
 * to the photographer.
 */

import PhotoSwipeLightbox from 'photoswipe/lightbox';
import PhotoSwipe from 'photoswipe';
import { PhotoGrid, largestSource } from './grid.js';

const LAYOUT_KEY = 'photosmv-share-layout';

export default function share() {
    return {
        photos: [],
        token: '',
        allowDownload: false,
        allowFavorites: false,
        grid: null,
        lightbox: null,
        layout: 'justified',
        slideshow: false,
        slideshowTimer: null,

        // ---- client proofing ------------------------------------------------
        favorites: new Set(),
        counts: {},
        clientName: '',
        askingName: false,
        pendingName: '',
        showOnlyFavorites: false,
        savingFavorite: false,
        error: null,

        init() {
            let data = {};

            try {
                data = JSON.parse(document.getElementById('share-data')?.textContent || '{}');
            } catch {
                data = {};
            }

            this.photos = data.photos || [];
            this.token = data.token || '';
            this.allowDownload = Boolean(data.allow_download);
            this.allowFavorites = Boolean(data.allow_favorites);
            this.clientName = localStorage.getItem(this.nameKey) || '';

            const appUrl = document.body.dataset.appUrl || '';

            this.grid = new PhotoGrid(this.$refs.grid, {
                onOpen: (index, items) => this.open(index, items),
                downloadUrl: this.allowDownload
                    ? (photo) => `${appUrl}/s/${this.token}/dl/${photo.public_id}`
                    : null,
                onFavorite: this.allowFavorites ? (photo) => this.toggleFavorite(photo) : null,
                isFavorite: (photo) => this.favorites.has(photo.public_id),
                favoriteCount: (photo) => this.counts[photo.public_id] || 0,
            });

            // Remember the viewer's choice across galleries.
            const stored = localStorage.getItem(LAYOUT_KEY);
            if (['justified', 'square', 'large'].includes(stored)) this.layout = stored;

            this.grid.layout = this.layout;
            this.grid.setItems(this.visiblePhotos);

            this.lightbox = new PhotoSwipeLightbox({
                pswpModule: PhotoSwipe,
                bgOpacity: 0.96,
                showHideAnimationType: 'zoom',
                counter: true,
            });

            // Stop the slideshow when the viewer closes the lightbox.
            this.lightbox.on('close', () => this.stopSlideshow());
            this.lightbox.init();

            if (this.allowFavorites) this.loadFavorites();
        },

        destroy() {
            this.stopSlideshow();
            this.grid?.destroy();
            this.lightbox?.destroy();
        },

        get shareBase() {
            return `${document.body.dataset.appUrl || ''}/s/${this.token}`;
        },

        /** Name is per-share, so one client can use several galleries. */
        get nameKey() {
            return `photosmv-client-name-${this.token}`;
        },

        get favoriteTotal() {
            return this.favorites.size;
        },

        get visiblePhotos() {
            return this.showOnlyFavorites
                ? this.photos.filter((p) => this.favorites.has(p.public_id))
                : this.photos;
        },

        // ---- favourites -----------------------------------------------------
        async loadFavorites() {
            try {
                const response = await fetch(`${this.shareBase}/favorites`, {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                });

                if (!response.ok) return;

                const data = await response.json();

                this.favorites = new Set(data.favorites || []);
                this.counts = data.counts || {};

                // Repaint hearts now that we know what was already picked.
                this.photos.forEach((photo) => this.grid.refreshFavorite(photo.public_id));
            } catch {
                // A gallery that cannot reach the favourites endpoint should
                // still be browsable; the hearts simply start empty.
            }
        },

        async toggleFavorite(photo) {
            if (this.savingFavorite) return;

            // Optimistic: flip immediately, reconcile with the server after.
            const wasPicked = this.favorites.has(photo.public_id);

            if (wasPicked) this.favorites.delete(photo.public_id);
            else this.favorites.add(photo.public_id);

            this.counts[photo.public_id] = Math.max(0, (this.counts[photo.public_id] || 0) + (wasPicked ? -1 : 1));
            this.grid.refreshFavorite(photo.public_id);

            this.savingFavorite = true;

            try {
                const response = await fetch(`${this.shareBase}/favorites/${photo.public_id}`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
                    body: JSON.stringify({ name: this.clientName || null }),
                });

                if (!response.ok) throw new Error((await response.json().catch(() => ({}))).message || 'Failed');

                const result = await response.json();

                // Trust the server's tally.
                if (result.favorited) this.favorites.add(photo.public_id);
                else this.favorites.delete(photo.public_id);

                this.counts[photo.public_id] = result.count;
                this.grid.refreshFavorite(photo.public_id);

                // First pick: ask who they are, so the photographer can tell
                // two people apart on the same link.
                if (result.favorited && !this.clientName) this.askingName = true;
            } catch (error) {
                // Roll the optimistic change back.
                if (wasPicked) this.favorites.add(photo.public_id);
                else this.favorites.delete(photo.public_id);

                this.counts[photo.public_id] = Math.max(0, (this.counts[photo.public_id] || 0) + (wasPicked ? 1 : -1));
                this.grid.refreshFavorite(photo.public_id);

                this.error = error.message || 'Could not save that. Please try again.';
                setTimeout(() => {
                    this.error = null;
                }, 4000);
            } finally {
                this.savingFavorite = false;

                if (this.showOnlyFavorites) this.grid.setItems(this.visiblePhotos);
            }
        },

        async saveName() {
            const name = this.pendingName.trim();

            if (!name) {
                this.askingName = false;

                return;
            }

            try {
                await fetch(`${this.shareBase}/who`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
                    body: JSON.stringify({ name }),
                });

                this.clientName = name;
                localStorage.setItem(this.nameKey, name);
            } catch {
                /* naming is a nicety; never block the picking */
            } finally {
                this.askingName = false;
                this.pendingName = '';
            }
        },

        toggleFavoritesFilter() {
            this.showOnlyFavorites = !this.showOnlyFavorites;
            this.grid.setItems(this.visiblePhotos);
        },

        // ---- layout ---------------------------------------------------------
        setLayout(mode) {
            this.layout = mode;
            localStorage.setItem(LAYOUT_KEY, mode);
            this.grid.setLayout(mode);
        },

        get downloadAllUrl() {
            return `${this.shareBase}/download-all`;
        },

        // ---- slideshow ------------------------------------------------------
        startSlideshow() {
            const items = this.visiblePhotos;

            if (!items.length) return;

            this.slideshow = true;
            this.open(0, items);

            this.slideshowTimer = setInterval(() => {
                const pswp = this.lightbox?.pswp;

                if (!pswp) {
                    this.stopSlideshow();

                    return;
                }

                if (pswp.currIndex >= pswp.getNumItems() - 1) pswp.goTo(0);
                else pswp.next();
            }, 3500);
        },

        stopSlideshow() {
            this.slideshow = false;

            if (this.slideshowTimer) {
                clearInterval(this.slideshowTimer);
                this.slideshowTimer = null;
            }
        },

        toggleSlideshow() {
            this.slideshow ? this.stopSlideshow() : this.startSlideshow();
        },

        open(index, items) {
            const slides = items
                .map((photo) => {
                    const source = largestSource(photo);

                    return source
                        ? {
                              src: source.url,
                              width: source.width,
                              height: source.height,
                              alt: photo.title || photo.filename,
                          }
                        : null;
                })
                .filter(Boolean);

            if (slides.length) this.lightbox.loadAndOpen(Math.min(index, slides.length - 1), slides);
        },
    };
}
