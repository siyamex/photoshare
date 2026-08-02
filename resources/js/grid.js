/**
 * Justified photo grid, the Google Photos row layout.
 *
 * Tiles keep their aspect ratio and each row is scaled to fill the container
 * width exactly, so there are no ragged right edges. Thumbnails load lazily
 * via IntersectionObserver and fade in over their dominant colour, which
 * avoids the layout shift a plain <img> grid produces.
 */

import { icon } from './icons.js';

const DEFAULT_TARGET_HEIGHT = 220;
// A touch of breathing room suits the rounded tiles.
const GAP = 6;

/**
 * Partition items into rows whose scaled height is close to targetHeight.
 *
 * @param {Array<{aspect:number}>} items
 * @param {number} containerWidth
 * @param {number} targetHeight
 * @returns {Array<{items:Array, height:number}>}
 */
export function layoutRows(items, containerWidth, targetHeight = DEFAULT_TARGET_HEIGHT) {
    const rows = [];
    let current = [];
    let aspectSum = 0;

    const usableWidth = Math.max(1, containerWidth);

    for (const item of items) {
        // Missing dimensions (still processing) get a 4:3 placeholder.
        const aspect = Number.isFinite(item.aspect) && item.aspect > 0 ? item.aspect : 4 / 3;

        current.push({ ...item, aspect });
        aspectSum += aspect;

        const gaps = GAP * (current.length - 1);
        const rowHeight = (usableWidth - gaps) / aspectSum;

        // Close the row once adding another tile would squash it below target.
        if (rowHeight < targetHeight && current.length > 0) {
            rows.push({ items: current, height: rowHeight });
            current = [];
            aspectSum = 0;
        }
    }

    if (current.length) {
        const gaps = GAP * (current.length - 1);
        const naturalHeight = (usableWidth - gaps) / aspectSum;

        // The final partial row must not stretch to fill: a single portrait
        // photo would become absurdly tall.
        rows.push({ items: current, height: Math.min(naturalHeight, targetHeight * 1.15) });
    }

    return rows;
}

/** Pick the best available source, preferring modern formats. */
export function bestSource(photo, sizeName) {
    const size = photo.sources?.[sizeName] || {};

    return size.avif || size.webp || size.jpeg || null;
}

/**
 * The best source that actually preserves the photo's shape.
 *
 * `thumb` is a centre-cropped square — the only derivative that is. Using it
 * in a tile shaped to the real photo crops it a second time, which reads as
 * the image being zoomed in. Preference order therefore skips it entirely,
 * and it is only returned as a last resort when nothing else was generated.
 *
 * @returns {{url:string,width:number,height:number,cropped:boolean}|null}
 */
export function aspectSource(photo, preferred = ['small', 'medium', 'large']) {
    for (const name of preferred) {
        const source = bestSource(photo, name);

        if (source) return { ...source, cropped: false };
    }

    const thumb = bestSource(photo, 'thumb');

    return thumb ? { ...thumb, cropped: true } : null;
}

export function largestSource(photo) {
    for (const name of ['large', 'medium', 'small', 'thumb']) {
        const source = bestSource(photo, name);
        if (source) return source;
    }

    return null;
}

/**
 * Renders rows into a container element and wires lazy loading.
 * Kept as imperative DOM code rather than Alpine templates because a
 * 5,000-tile grid built through Alpine's reactivity is unusably slow.
 */
export class PhotoGrid {
    constructor(container, {
        onOpen,
        onSelect,
        onModeChange,
        targetHeight = DEFAULT_TARGET_HEIGHT,
        downloadUrl = null,
        onFavorite = null,
        isFavorite = null,
        favoriteCount = null,
    } = {}) {
        this.container = container;
        this.onOpen = onOpen || (() => {});
        this.onSelect = onSelect || (() => {});
        this.targetHeight = targetHeight;
        // Optional: (photo) => href. When set, tiles get a download button
        // (used by public share pages) and the owner's favourite heart is
        // omitted in favour of the client picker below.
        this.downloadUrl = downloadUrl;

        /*
         * Client proofing on share pages: a heart the visitor toggles, plus
         * how many people have picked that photo. All three must be supplied
         * together, or none.
         */
        this.onFavorite = onFavorite;
        this.isFavorite = isFavorite;
        this.favoriteCount = favoriteCount;
        // 'justified' | 'square' | 'large' — chosen by the viewer.
        this.layout = 'justified';
        this.items = [];
        this.selected = new Set();

        this.observer = new IntersectionObserver(
            (entries) => {
                for (const entry of entries) {
                    if (!entry.isIntersecting) continue;

                    const img = entry.target;
                    const src = img.dataset.src;

                    if (src && !img.src) {
                        img.src = src;
                    }

                    this.observer.unobserve(img);
                }
            },
            { rootMargin: '400px 0px' },
        );

        this.container.style.setProperty('--grid-gap', `${GAP}px`);

        // Anchor for shift-click range selection.
        this.lastToggledIndex = null;

        /*
         * Selection has to work without a keyboard. Three plain-language ways
         * in, on top of the power-user modifiers:
         *   - Select mode: a button turns every tap into a selection tap
         *   - Drag a box over the photos
         *   - Long-press a photo (touch)
         */
        this.selectMode = false;
        this.onModeChange = onModeChange || (() => {});

        this.marquee = null;
        this.dragStart = null;
        this.suppressClick = false;
        this.longPressTimer = null;

        this.container.addEventListener('click', (event) => this.handleClick(event));
        this.container.addEventListener('keydown', (event) => this.handleKeydown(event));
        this.container.addEventListener('pointerdown', (event) => this.handlePointerDown(event));

        // Bound once so they can be removed on destroy().
        this.onPointerMove = (event) => this.handlePointerMove(event);
        this.onPointerUp = (event) => this.handlePointerUp(event);
        window.addEventListener('pointermove', this.onPointerMove);
        window.addEventListener('pointerup', this.onPointerUp);
        window.addEventListener('pointercancel', this.onPointerUp);

        // Re-flow on resize, coalesced to one layout per frame.
        this.resizeObserver = new ResizeObserver(() => this.scheduleRender());
        this.resizeObserver.observe(this.container);
    }

    setItems(items) {
        /*
         * A photo whose only rendition is the square crop must be laid out as
         * a square, or the row would size the tile to the real photo's shape
         * and crop that square again. Normalising here keeps layoutRows and
         * buildTile in agreement.
         */
        this.items = items.map((photo) => {
            const source = aspectSource(photo);

            return source?.cropped ? { ...photo, aspect: 1 } : photo;
        });

        this.render();
    }

    scheduleRender() {
        if (this.pendingFrame) return;

        this.pendingFrame = requestAnimationFrame(() => {
            this.pendingFrame = null;
            this.render();
        });
    }

    render() {
        const width = this.container.clientWidth;

        if (!width) return;

        const fragment = document.createDocumentFragment();

        if (this.layout === 'square' || this.layout === 'large') {
            /*
             * Masonry columns. Every tile takes the full column width and its
             * own natural height, so a portrait stays portrait and a landscape
             * stays landscape — nothing is ever cropped or zoomed. Uniform
             * square tiles were rejected for exactly that reason.
             */
            const wrapper = document.createElement('div');
            wrapper.className = this.layout === 'square' ? 'photo-masonry' : 'photo-masonry-large';

            this.items.forEach((photo) => wrapper.appendChild(this.buildTile(photo, null)));
            fragment.appendChild(wrapper);
        } else {
            // Shorter rows on narrow screens: a phone should see ~3 tiles per
            // row rather than one enormous photo.
            const target = width < 480 ? 118 : width < 768 ? 160 : this.targetHeight;

            layoutRows(this.items, width, target).forEach((row) => {
                const rowElement = document.createElement('div');
                rowElement.className = 'photo-row';

                row.items.forEach((photo) => {
                    rowElement.appendChild(this.buildTile(photo, row.height));
                });

                fragment.appendChild(rowElement);
            });
        }

        this.container.replaceChildren(fragment);
        this.syncSelectionMode();

        this.container.querySelectorAll('img[data-src]').forEach((img) => this.observer.observe(img));
    }

    buildTile(photo, rowHeight) {
        const tile = document.createElement('figure');
        tile.className = 'photo-tile';
        tile.dataset.id = photo.public_id;
        tile.tabIndex = 0;
        tile.setAttribute('role', 'button');

        if (rowHeight !== null) {
            // Justified rows: JS computes the exact box, and it already matches
            // the photo's aspect, so object-cover never actually crops.
            tile.style.width = `${Math.round(rowHeight * photo.aspect)}px`;
            tile.style.height = `${Math.round(rowHeight)}px`;
            tile.style.flexGrow = String(photo.aspect);
        } else {
            // Masonry: reserve the photo's own aspect so the column does not
            // reflow as images arrive, and the shape is preserved exactly.
            const aspect = Number.isFinite(photo.aspect) && photo.aspect > 0 ? photo.aspect : 4 / 3;
            tile.style.aspectRatio = String(aspect);
        }

        if (photo.color) {
            tile.style.setProperty('--tile-color', photo.color);
        }

        if (this.selected.has(photo.public_id)) {
            tile.classList.add('is-selected');
        }

        // Pick a rendition sized for the tile, never the square crop.
        const source = this.layout === 'large'
            ? aspectSource(photo, ['medium', 'large', 'small'])
            : aspectSource(photo, ['small', 'medium', 'large']);

        /*
         * If only the square crop exists (an old photo processed before
         * `small` became mandatory), show the tile as a square too. Forcing a
         * square image into a wide box would crop it a second time — the very
         * thing this layout is meant to avoid.
         */
        if (source?.cropped && rowHeight === null) {
            tile.style.aspectRatio = '1';
        }

        if (source) {
            const img = document.createElement('img');
            img.dataset.src = source.url;
            img.alt = photo.title || photo.filename || 'Photo';
            img.decoding = 'async';
            img.loading = 'lazy';
            img.addEventListener('load', () => img.classList.add('is-loaded'), { once: true });
            tile.appendChild(img);
        } else {
            // No derivative yet: show why rather than an empty square.
            const badge = document.createElement('span');
            badge.className =
                'absolute inset-0 grid place-items-center text-[11px] font-medium text-white/90 px-2 text-center';
            badge.textContent =
                photo.status === 'failed' ? 'Processing failed' : 'Processing…';
            tile.appendChild(badge);
        }

        if (photo.kind === 'video') {
            tile.appendChild(this.videoBadge(photo.duration));
        }

        if (photo.kind === 'raw') {
            const raw = document.createElement('span');
            raw.className =
                'absolute left-1.5 bottom-1.5 rounded-md bg-black/65 px-1.5 py-0.5 text-[10px] font-semibold '
                + 'tracking-wide text-white backdrop-blur-sm';
            raw.textContent = 'RAW';
            tile.appendChild(raw);
        }

        // Selection checkbox. Hidden until hover, unless something is already
        // selected — then every tile shows one so the mode is obvious.
        if (!this.downloadUrl) {
            const checkbox = document.createElement('span');
            checkbox.className = 'photo-check';
            checkbox.dataset.check = '1';
            checkbox.setAttribute('role', 'checkbox');
            checkbox.setAttribute('aria-checked', this.selected.has(photo.public_id) ? 'true' : 'false');
            checkbox.setAttribute('aria-label', 'Select photo');
            checkbox.innerHTML = icon('check', 'h-3 w-3');
            tile.appendChild(checkbox);
        }

        // Client's favourite toggle (share pages only).
        if (this.onFavorite) {
            const picked = this.isFavorite(photo);
            const count = this.favoriteCount ? this.favoriteCount(photo) : 0;

            const heart = document.createElement('button');
            heart.type = 'button';
            heart.dataset.favorite = photo.public_id;
            heart.className =
                'absolute left-1.5 top-1.5 flex items-center gap-1 rounded-full px-2 py-1 text-xs '
                + 'font-medium backdrop-blur-sm transition-colors '
                + (picked
                    ? 'bg-rose-500/95 text-white'
                    : 'bg-black/45 text-white/90 hover:bg-black/70');
            heart.setAttribute('aria-pressed', picked ? 'true' : 'false');
            heart.setAttribute('aria-label', picked ? 'Remove from favourites' : 'Add to favourites');
            heart.innerHTML = icon('heart', `h-4 w-4${picked ? ' fill-current' : ''}`)
                + (count > 1 ? `<span>${count}</span>` : '');

            tile.appendChild(heart);
        }

        if (this.downloadUrl) {
            const href = this.downloadUrl(photo);

            if (href) {
                const anchor = document.createElement('a');
                anchor.href = href;
                anchor.className =
                    'absolute right-1.5 top-1.5 rounded bg-black/60 px-1.5 py-0.5 text-xs text-white hover:bg-black/85';
                anchor.innerHTML = icon('download', 'h-3.5 w-3.5');
                anchor.title = 'Download';
                anchor.setAttribute('aria-label', 'Download original');
                // Must not bubble into the tile's open-lightbox handler.
                anchor.addEventListener('click', (event) => event.stopPropagation());
                tile.appendChild(anchor);
            }
        } else if (photo.favorite) {
            const heart = document.createElement('span');
            heart.className = 'absolute right-1.5 top-1.5 text-white drop-shadow-md';
            heart.setAttribute('aria-label', 'Favourite');
            heart.innerHTML = icon('heart', 'h-4 w-4 fill-current');
            tile.appendChild(heart);
        }

        return tile;
    }

    videoBadge(duration) {
        const badge = document.createElement('span');
        badge.className =
            'absolute bottom-1.5 right-1.5 flex items-center gap-1 rounded-md bg-black/65 px-1.5 py-0.5 ' +
            'text-[10px] font-medium text-white backdrop-blur-sm';

        const seconds = Math.round(duration || 0);
        const minutes = Math.floor(seconds / 60);
        badge.innerHTML = icon('play', 'h-3 w-3 fill-current')
            + `<span>${minutes}:${String(seconds % 60).padStart(2, '0')}</span>`;

        return badge;
    }

    /** Turn plain clicks into selection clicks. */
    setSelectMode(on) {
        this.selectMode = on;
        this.container.classList.toggle('is-selecting', on || this.selected.size > 0);

        if (!on) this.clearSelection();

        this.onModeChange(this.selectMode);
    }

    toggleSelectMode() {
        this.setSelectMode(!this.selectMode);
    }

    // ---- drag-a-box + long-press ------------------------------------------

    handlePointerDown(event) {
        // Left button / touch / pen only, and never on the download link or
        // the favourite toggle — those are their own controls.
        if (event.button !== 0 || event.target.closest('a') || event.target.closest('[data-favorite]')) return;

        this.dragStart = { x: event.clientX, y: event.clientY, moved: false };

        const tile = event.target.closest('.photo-tile');

        // Long-press on touch enters select mode and grabs that photo — the
        // standard phone gesture, since there are no modifier keys.
        if (event.pointerType === 'touch' && tile && !this.selectMode) {
            this.longPressTimer = setTimeout(() => {
                this.longPressTimer = null;
                this.suppressClick = true;

                if (navigator.vibrate) navigator.vibrate(10);

                this.setSelectMode(true);
                this.toggleSelection(tile.dataset.id);
            }, 450);
        }
    }

    handlePointerMove(event) {
        if (!this.dragStart) return;

        const dx = event.clientX - this.dragStart.x;
        const dy = event.clientY - this.dragStart.y;

        // A few pixels of jitter is a click, not a drag.
        if (!this.dragStart.moved && Math.hypot(dx, dy) < 8) return;

        // Any real movement cancels a pending long-press.
        this.cancelLongPress();

        this.dragStart.moved = true;

        if (!this.marquee) {
            this.marquee = document.createElement('div');
            this.marquee.className = 'photo-marquee';
            document.body.appendChild(this.marquee);
        }

        const left = Math.min(event.clientX, this.dragStart.x);
        const top = Math.min(event.clientY, this.dragStart.y);

        Object.assign(this.marquee.style, {
            left: `${left}px`,
            top: `${top}px`,
            width: `${Math.abs(dx)}px`,
            height: `${Math.abs(dy)}px`,
        });

        this.applyMarquee({ left, top, right: left + Math.abs(dx), bottom: top + Math.abs(dy) });
    }

    handlePointerUp() {
        this.cancelLongPress();

        if (this.marquee) {
            this.marquee.remove();
            this.marquee = null;
            // The pointerup also fires a click; ignore that one.
            this.suppressClick = true;
        }

        this.dragStart = null;
    }

    cancelLongPress() {
        if (this.longPressTimer) {
            clearTimeout(this.longPressTimer);
            this.longPressTimer = null;
        }
    }

    /** Select every tile intersecting the dragged rectangle. */
    applyMarquee(box) {
        let changed = false;

        this.container.querySelectorAll('.photo-tile').forEach((tile) => {
            const rect = tile.getBoundingClientRect();
            const hit = rect.left < box.right
                && rect.right > box.left
                && rect.top < box.bottom
                && rect.bottom > box.top;

            const id = tile.dataset.id;

            if (hit && !this.selected.has(id)) {
                this.selected.add(id);
                tile.classList.add('is-selected');
                this.markChecked(id, true);
                changed = true;
            } else if (!hit && this.selected.has(id)) {
                // Dragging back over a tile de-selects it, so a mistake is
                // correctable without starting over.
                this.selected.delete(id);
                tile.classList.remove('is-selected');
                this.markChecked(id, false);
                changed = true;
            }
        });

        if (changed) {
            this.syncSelectionMode();
            this.onSelect([...this.selected]);
        }
    }

    handleClick(event) {
        // Swallow the click that ends a drag or a long-press.
        if (this.suppressClick) {
            this.suppressClick = false;
            event.preventDefault();
            event.stopPropagation();

            return;
        }

        // The favourite toggle must not also open the lightbox.
        const heart = event.target.closest('[data-favorite]');

        if (heart) {
            event.preventDefault();
            event.stopPropagation();

            const photo = this.items.find((item) => item.public_id === heart.dataset.favorite);
            if (photo) this.onFavorite?.(photo);

            return;
        }

        const tile = event.target.closest('.photo-tile');
        if (!tile) return;

        const id = tile.dataset.id;
        const index = this.items.findIndex((item) => item.public_id === id);

        if (index < 0) return;

        const onCheckbox = Boolean(event.target.closest('[data-check]'));

        // Shift-click extends from the last toggled tile, so a client can grab
        // a whole run without clicking each one.
        if (event.shiftKey && this.lastToggledIndex !== null) {
            event.preventDefault();
            this.selectRange(this.lastToggledIndex, index);

            return;
        }

        // Select mode, the checkbox, a modifier, or an existing selection.
        if (this.selectMode || onCheckbox || event.ctrlKey || event.metaKey || this.selected.size > 0) {
            event.preventDefault();
            this.toggleSelection(id);

            return;
        }

        this.onOpen(index, this.items);
    }

    /** Select every tile between two indexes, inclusive. */
    selectRange(from, to) {
        const [start, end] = from <= to ? [from, to] : [to, from];

        for (let index = start; index <= end; index += 1) {
            const item = this.items[index];

            if (!item) continue;

            this.selected.add(item.public_id);
            this.tileFor(item.public_id)?.classList.add('is-selected');
            this.markChecked(item.public_id, true);
        }

        this.lastToggledIndex = to;
        this.syncSelectionMode();
        this.onSelect([...this.selected]);
    }

    tileFor(id) {
        return this.container.querySelector(`.photo-tile[data-id="${CSS.escape(id)}"]`);
    }

    markChecked(id, checked) {
        this.tileFor(id)?.querySelector('[data-check]')?.setAttribute('aria-checked', checked ? 'true' : 'false');
    }

    /** Reveal every checkbox while selecting, or while a selection exists. */
    syncSelectionMode() {
        this.container.classList.toggle('is-selecting', this.selectMode || this.selected.size > 0);
    }

    handleKeydown(event) {
        const tile = event.target.closest('.photo-tile');
        if (!tile) return;

        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            const index = this.items.findIndex((item) => item.public_id === tile.dataset.id);

            if (index >= 0) this.onOpen(index, this.items);
        }

        if (event.key === 'x' || event.key === 'X') {
            event.preventDefault();
            this.toggleSelection(tile.dataset.id);
        }
    }

    toggleSelection(id) {
        if (this.selected.has(id)) {
            this.selected.delete(id);
        } else {
            this.selected.add(id);
        }

        const isSelected = this.selected.has(id);

        this.tileFor(id)?.classList.toggle('is-selected', isSelected);
        this.markChecked(id, isSelected);

        this.lastToggledIndex = this.items.findIndex((item) => item.public_id === id);

        this.syncSelectionMode();
        this.onSelect([...this.selected]);
    }

    clearSelection() {
        this.selected.clear();
        this.container.querySelectorAll('.photo-tile.is-selected').forEach((tile) => {
            tile.classList.remove('is-selected');
        });
        this.container.querySelectorAll('[data-check]').forEach((box) => box.setAttribute('aria-checked', 'false'));
        this.lastToggledIndex = null;
        this.syncSelectionMode();
        this.onSelect([]);
    }

    selectAll() {
        this.items.forEach((item) => this.selected.add(item.public_id));
        this.container.querySelectorAll('.photo-tile').forEach((tile) => tile.classList.add('is-selected'));
        this.container.querySelectorAll('[data-check]').forEach((box) => box.setAttribute('aria-checked', 'true'));
        this.syncSelectionMode();
        this.onSelect([...this.selected]);
    }

    /**
     * Repaint one photo's heart in place. Re-rendering the whole grid would
     * work but makes a masonry column reflow and the page jump under the
     * cursor, which feels broken when you are picking through a set.
     */
    refreshFavorite(publicId) {
        const heart = this.container.querySelector(`[data-favorite="${CSS.escape(publicId)}"]`);
        const photo = this.items.find((item) => item.public_id === publicId);

        if (!heart || !photo || !this.isFavorite) return;

        const picked = this.isFavorite(photo);
        const count = this.favoriteCount ? this.favoriteCount(photo) : 0;

        heart.className =
            'absolute left-1.5 top-1.5 flex items-center gap-1 rounded-full px-2 py-1 text-xs '
            + 'font-medium backdrop-blur-sm transition-colors '
            + (picked
                ? 'bg-rose-500/95 text-white'
                : 'bg-black/45 text-white/90 hover:bg-black/70');
        heart.setAttribute('aria-pressed', picked ? 'true' : 'false');
        heart.setAttribute('aria-label', picked ? 'Remove from favourites' : 'Add to favourites');
        heart.innerHTML = icon('heart', `h-4 w-4${picked ? ' fill-current' : ''}`)
            + (count > 1 ? `<span>${count}</span>` : '');
    }

    /** Switch the layout algorithm at runtime (client view modes). */
    setLayout(mode) {
        this.layout = mode;
        this.render();
    }

    destroy() {
        this.observer.disconnect();
        this.resizeObserver.disconnect();
        this.cancelLongPress();
        this.marquee?.remove();

        window.removeEventListener('pointermove', this.onPointerMove);
        window.removeEventListener('pointerup', this.onPointerUp);
        window.removeEventListener('pointercancel', this.onPointerUp);
    }
}
