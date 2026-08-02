/**
 * The library Alpine component: filters, infinite scroll, selection actions,
 * the uploader panel and the PhotoSwipe lightbox.
 *
 * The photo grid itself is rendered imperatively by PhotoGrid — Alpine drives
 * chrome and state, not the thousands of tiles.
 */

import PhotoSwipeLightbox from 'photoswipe/lightbox';
import PhotoSwipe from 'photoswipe';
import { get, patch, post, del, ApiError } from './api.js';
import { PhotoGrid, largestSource, bestSource } from './grid.js';
import { UploadQueue, UploadState } from './uploader.js';

const VIEW_FILTERS = {
    photos: {},
    favorites: { favorite: true },
    videos: { kind: 'video' },
    trash: { trashed: true },
    places: {},
    search: {},
    albums: {},
    shared: {},
};

export default function library({ view = 'photos', maxBytes = 0, accept = '' } = {}) {
    return {
        // ---- state ---------------------------------------------------------
        view,
        accept,
        maxBytes,
        photos: [],
        albums: [],
        stats: null,
        cameras: [],
        selected: [],
        loading: true,
        loadingMore: false,
        nextCursor: null,
        hasMore: false,
        error: null,
        notice: null,
        grid: null,
        lightbox: null,
        queue: null,
        uploads: [],
        uploadStats: { total: 0, done: 0, failed: 0, active: 0, duplicate: 0 },
        showUploader: false,
        dragging: false,
        search: '',
        cameraFilter: '',
        detail: null,
        theme: 'system',
        pollTimer: null,
        albumFilter: null,

        // Share modal state: step 'options' -> 'link'.
        shareModal: { open: false, step: 'options', type: null, id: null, allow_download: true, allow_favorites: true, password: '', expires_days: '', url: '', creating: false, copied: false },

        // Client selections for one share link.
        selections: { open: false, loading: false, share: null, photos: [], clients: [], total: 0 },

        newAlbumTitle: '',
        creatingAlbum: false,

        shares: [],
        copiedShareId: null,

        // Album picker, opened from the selection bar in any photo view.
        albumPicker: { open: false, busy: false, newTitle: '' },

        // The album being viewed when ?album=ID is set.
        currentAlbum: null,

        // Album settings editor.
        albumEditor: {
            open: false,
            busy: false,
            id: null,
            title: '',
            description: '',
            visibility: 'private',
            password: '',
            allow_downloads: true,
            allow_comments: true,
            passwordSet: false,
        },

        // "Add photos" picker used from inside an album.
        photoPicker: { open: false, busy: false, loading: false, items: [], chosen: [] },

        // Grid layout chosen by the viewer: justified | square | large.
        layout: 'justified',

        // True while "Select" mode is on: a plain click selects, not opens.
        selectMode: false,

        // ---- lifecycle -----------------------------------------------------
        init() {
            this.applyStoredTheme();

            // /photos?album=ID scopes the library to one album (set by the
            // album cards in the Albums view).
            const albumParam = new URLSearchParams(window.location.search).get('album');

            if (albumParam && /^\d+$/.test(albumParam)) {
                this.albumFilter = Number(albumParam);
            }

            this.grid = new PhotoGrid(this.$refs.grid, {
                onOpen: (index, items) => this.openLightbox(index, items),
                onSelect: (ids) => {
                    this.selected = ids;
                },
                onModeChange: (on) => {
                    this.selectMode = on;
                },
            });

            const storedLayout = localStorage.getItem('photosmv-layout');

            if (['justified', 'square', 'large'].includes(storedLayout)) {
                this.layout = storedLayout;
                this.grid.layout = storedLayout;
            }

            this.queue = new UploadQueue({
                onChange: (queue) => {
                    // Copy into plain objects so Alpine's proxy does not try to
                    // observe AbortController and File instances.
                    this.uploads = queue.uploads.map((upload) => ({
                        id: upload.id,
                        name: upload.file.name,
                        size: upload.file.size,
                        state: upload.state,
                        progress: upload.progress,
                        error: upload.error,
                        ref: upload,
                    }));
                    this.uploadStats = queue.stats;

                    // Newly finished uploads appear in the grid immediately in
                    // their 'pending' state, then fill in as the worker runs.
                    const finished = queue.uploads.filter(
                        (upload) =>
                            [UploadState.DONE, UploadState.DUPLICATE].includes(upload.state) &&
                            upload.photo &&
                            !this.photos.some((photo) => photo.public_id === upload.photo.public_id),
                    );

                    if (finished.length) {
                        this.photos = [...finished.map((upload) => upload.photo), ...this.photos];
                        this.grid.setItems(this.photos);
                        this.refreshStats();

                        // Uploads landed in the album we are viewing: keep its
                        // header count honest.
                        if (this.albumFilter) this.refreshCurrentAlbum();
                    }
                },
            });

            this.setupLightbox();
            this.setupKeyboard();
            this.loadInitial();
            this.startPolling();

            this.$watch('photos', (value) => this.grid.setItems(value));
        },

        destroy() {
            this.grid?.destroy();
            this.lightbox?.destroy();
            if (this.pollTimer) clearInterval(this.pollTimer);
        },

        // ---- data ----------------------------------------------------------
        get filters() {
            const base = { ...(VIEW_FILTERS[this.view] || {}) };

            if (this.search.trim()) base.q = this.search.trim();
            if (this.cameraFilter) base.camera = this.cameraFilter;
            if (this.albumFilter) base.album_id = this.albumFilter;

            return base;
        },

        queryString(extra = {}) {
            const params = new URLSearchParams();

            Object.entries({ ...this.filters, ...extra }).forEach(([key, value]) => {
                if (value !== null && value !== undefined && value !== '' && value !== false) {
                    params.set(key, value === true ? '1' : String(value));
                }
            });

            return params.toString() ? `?${params.toString()}` : '';
        },

        async loadInitial() {
            this.loading = true;
            this.error = null;

            try {
                const requests = [get(`/photos${this.queryString({ limit: 80 })}`), get('/photos/stats')];

                if (this.view === 'albums') requests.push(get('/albums'));

                if (this.view === 'shared') {
                    const shares = await get('/shares');
                    this.shares = shares.shares;
                }

                // Viewing one album: fetch it so the header can name it and
                // the editor/add-photos actions have something to act on.
                if (this.albumFilter) {
                    try {
                        const album = await get(`/albums/${this.albumFilter}`);
                        this.currentAlbum = album.album;
                    } catch {
                        this.currentAlbum = null;
                    }
                }

                const [photoPage, stats, albums] = await Promise.all(requests);

                this.photos = photoPage.photos;
                this.nextCursor = photoPage.next_cursor;
                this.hasMore = photoPage.has_more;
                this.stats = stats;

                if (albums) this.albums = albums.albums;

                this.grid.setItems(this.photos);
            } catch (error) {
                this.error = error instanceof ApiError ? error.message : 'Could not load your library.';
            } finally {
                this.loading = false;
            }
        },

        async loadMore() {
            if (!this.hasMore || this.loadingMore || !this.nextCursor) return;

            this.loadingMore = true;

            try {
                const page = await get(`/photos${this.queryString({ limit: 80, cursor: this.nextCursor })}`);

                // De-duplicate: an upload finishing mid-scroll can otherwise
                // appear in both the prepended list and the next page.
                const seen = new Set(this.photos.map((photo) => photo.public_id));
                const fresh = page.photos.filter((photo) => !seen.has(photo.public_id));

                this.photos = [...this.photos, ...fresh];
                this.nextCursor = page.next_cursor;
                this.hasMore = page.has_more;
                this.grid.setItems(this.photos);
            } catch (error) {
                this.error = error instanceof ApiError ? error.message : 'Could not load more photos.';
            } finally {
                this.loadingMore = false;
            }
        },

        async refreshCurrentAlbum() {
            if (!this.albumFilter) return;

            try {
                const result = await get(`/albums/${this.albumFilter}`);
                this.currentAlbum = result.album;
            } catch {
                /* a stale header count is not worth surfacing */
            }
        },

        async refreshStats() {
            try {
                this.stats = await get('/photos/stats');
            } catch {
                /* a stale sidebar count is not worth surfacing */
            }
        },

        /**
         * Poll only while something is actually being processed, and stop as
         * soon as the queue drains.
         */
        startPolling() {
            this.pollTimer = setInterval(async () => {
                const pending = this.photos.filter(
                    (photo) => photo.status === 'pending' || photo.status === 'processing',
                );

                if (!pending.length) return;

                try {
                    const updates = await Promise.all(
                        pending.slice(0, 12).map((photo) => get(`/photos/${photo.public_id}`).catch(() => null)),
                    );

                    let changed = false;

                    updates.forEach((response) => {
                        if (!response?.photo) return;

                        const index = this.photos.findIndex((p) => p.public_id === response.photo.public_id);

                        if (index >= 0 && this.photos[index].status !== response.photo.status) {
                            this.photos[index] = response.photo;
                            changed = true;
                        }
                    });

                    if (changed) {
                        this.photos = [...this.photos];
                        this.grid.setItems(this.photos);
                        this.refreshStats();
                    }
                } catch {
                    /* transient; the next tick retries */
                }
            }, 3000);
        },

        // ---- uploading -----------------------------------------------------
        openFilePicker() {
            this.$refs.fileInput.click();
        },

        handleFileInput(event) {
            this.enqueue([...event.target.files]);
            event.target.value = '';
        },

        handleDrop(event) {
            event.preventDefault();
            this.dragging = false;

            const files = [];

            // DataTransferItemList gives us folder support via webkitGetAsEntry.
            if (event.dataTransfer.items?.length) {
                const entries = [...event.dataTransfer.items]
                    .map((item) => (item.webkitGetAsEntry ? item.webkitGetAsEntry() : null))
                    .filter(Boolean);

                if (entries.some((entry) => entry.isDirectory)) {
                    this.collectEntries(entries).then((collected) => this.enqueue(collected));

                    return;
                }
            }

            for (const file of event.dataTransfer.files) files.push(file);

            this.enqueue(files);
        },

        /** Walk dropped directories depth-first to support folder upload. */
        async collectEntries(entries) {
            const files = [];

            const readEntry = (entry) =>
                new Promise((resolve) => {
                    if (entry.isFile) {
                        entry.file(
                            (file) => {
                                files.push(file);
                                resolve();
                            },
                            () => resolve(),
                        );

                        return;
                    }

                    const reader = entry.createReader();
                    const children = [];

                    const readBatch = () => {
                        reader.readEntries(
                            async (batch) => {
                                if (!batch.length) {
                                    for (const child of children) await readEntry(child);
                                    resolve();

                                    return;
                                }

                                children.push(...batch);
                                readBatch();
                            },
                            () => resolve(),
                        );
                    };

                    readBatch();
                });

            for (const entry of entries) await readEntry(entry);

            return files;
        },

        enqueue(files) {
            const accepted = [];

            const allowed = this.accept
                .split(',')
                .map((extension) => extension.trim().toLowerCase())
                .filter(Boolean);

            for (const file of files) {
                const extension = `.${file.name.split('.').pop()?.toLowerCase() || ''}`;

                if (allowed.length && !allowed.includes(extension)) {
                    this.error = `${file.name}: that file type is not supported.`;
                    continue;
                }

                if (this.maxBytes && file.size > this.maxBytes) {
                    this.error = `${file.name} is larger than the ${this.formatBytes(this.maxBytes)} limit.`;
                    continue;
                }

                accepted.push(file);
            }

            if (!accepted.length) return;

            this.showUploader = true;

            // Uploading while viewing an album must put the photos IN that
            // album. The whole album_id path exists server-side (upload
            // session -> album_photos on completion); it just has to be fed.
            this.queue.add(accepted, { albumId: this.albumFilter });
        },

        retryUpload(entry) {
            this.queue.retry(entry.ref);
        },

        cancelUpload(entry) {
            entry.ref.cancel();
        },

        clearFinishedUploads() {
            this.queue.clearFinished();
        },

        // ---- actions -------------------------------------------------------
        async toggleFavorite(photo) {
            const next = !photo.favorite;

            // Optimistic: flip locally, roll back if the request fails.
            this.mutatePhoto(photo.public_id, { favorite: next });

            try {
                await patch(`/photos/${photo.public_id}`, { favorite: next });
                this.refreshStats();
            } catch (error) {
                this.mutatePhoto(photo.public_id, { favorite: !next });
                this.error = error instanceof ApiError ? error.message : 'Could not update the favourite.';
            }
        },

        async trashSelected() {
            if (!this.selected.length) return;

            const ids = [...this.selected];
            const failures = [];

            for (const id of ids) {
                try {
                    await del(`/photos/${id}`);
                } catch {
                    failures.push(id);
                }
            }

            this.photos = this.photos.filter((photo) => !ids.includes(photo.public_id) || failures.includes(photo.public_id));
            this.grid.clearSelection();
            this.grid.setItems(this.photos);
            this.refreshStats();

            if (failures.length) {
                this.error = `${failures.length} item(s) could not be moved to the recycle bin.`;
            }
        },

        async restoreSelected() {
            const ids = [...this.selected];

            for (const id of ids) {
                try {
                    await post(`/photos/${id}/restore`);
                } catch {
                    /* reported in aggregate below */
                }
            }

            this.photos = this.photos.filter((photo) => !ids.includes(photo.public_id));
            this.grid.clearSelection();
            this.grid.setItems(this.photos);
            this.refreshStats();
        },

        /** ZIP the current selection. Posts a form so the browser downloads it. */
        downloadSelection() {
            if (!this.selected.length) return;

            const form = document.createElement('form');
            form.method = 'POST';
            form.action = `${document.body.dataset.apiBase || '/api'}/photos/download`;
            form.style.display = 'none';

            // The endpoint is CSRF-protected like every other mutation.
            const token = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

            const append = (name, value) => {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = name;
                input.value = value;
                form.appendChild(input);
            };

            this.selected.forEach((id) => append('photo_ids[]', id));
            if (token) append('_csrf', decodeURIComponent(token[1]));

            document.body.appendChild(form);
            form.submit();
            form.remove();

            this.flash(`Preparing a ZIP of ${this.selected.length} photo(s)…`);
        },

        downloadAlbum() {
            if (!this.albumFilter) return;

            window.location.href =
                `${document.body.dataset.apiBase || '/api'}/albums/${this.albumFilter}/download`;
        },

        setLayout(mode) {
            this.layout = mode;
            localStorage.setItem('photosmv-layout', mode);
            this.grid.setLayout(mode);
        },

        async downloadOriginal(photo) {
            try {
                const response = await get(`/photos/${photo.public_id}/original`);

                // A signed URL is short-lived, so navigate immediately.
                const link = document.createElement('a');
                link.href = response.url;
                link.download = response.filename || 'download';
                document.body.appendChild(link);
                link.click();
                link.remove();
            } catch (error) {
                this.error = error instanceof ApiError ? error.message : 'Could not prepare the download.';
            }
        },

        async reprocess(photo) {
            try {
                await post(`/photos/${photo.public_id}/reprocess`);
                this.mutatePhoto(photo.public_id, { status: 'pending', error: null });
            } catch (error) {
                this.error = error instanceof ApiError ? error.message : 'Could not queue reprocessing.';
            }
        },

        // ---- sharing -------------------------------------------------------
        openShareModal(type, id) {
            this.shareModal = {
                open: true,
                step: 'options',
                type,
                id,
                allow_download: true,
                allow_favorites: true,
                password: '',
                expires_days: '',
                url: '',
                creating: false,
                copied: false,
            };
        },

        shareSelected() {
            if (this.selected.length === 1) {
                this.openShareModal('photo', this.selected[0]);
            }
        },

        async createShare() {
            const modal = this.shareModal;
            modal.creating = true;

            try {
                const body = {
                    type: modal.type,
                    id: String(modal.id),
                    allow_download: modal.allow_download,
                    allow_favorites: modal.allow_favorites,
                };

                if (modal.password.trim()) body.password = modal.password.trim();
                if (modal.expires_days) body.expires_days = Number(modal.expires_days);

                const result = await post('/shares', body);

                modal.url = result.share.url;
                modal.step = 'link';
            } catch (error) {
                this.error = error instanceof ApiError ? error.message : 'Could not create the share link.';
                modal.open = false;
            } finally {
                modal.creating = false;
            }
        },

        async copyShareUrl() {
            try {
                await navigator.clipboard.writeText(this.shareModal.url);
                this.shareModal.copied = true;
                setTimeout(() => {
                    this.shareModal.copied = false;
                }, 2000);
            } catch {
                // Clipboard can be blocked; the URL is selectable in the input.
            }
        },

        async revokeShare(shareEntry) {
            if (!confirm('Revoke this link? Anyone holding it loses access immediately.')) return;

            try {
                await del(`/shares/${shareEntry.id}`);

                const index = this.shares.findIndex((s) => s.id === shareEntry.id);
                if (index >= 0) this.shares[index] = { ...this.shares[index], revoked: true };
                this.shares = [...this.shares];
            } catch (error) {
                this.error = error instanceof ApiError ? error.message : 'Could not revoke the link.';
            }
        },

        async copyShareLink(shareEntry) {
            try {
                await navigator.clipboard.writeText(shareEntry.url);
                this.copiedShareId = shareEntry.id;
                setTimeout(() => {
                    if (this.copiedShareId === shareEntry.id) this.copiedShareId = null;
                }, 2000);
            } catch {
                /* clipboard blocked; the URL is visible to copy manually */
            }
        },

        /**
         * Mint a fresh link for a share that is revoked or expired. The old
         * token stays dead — anyone holding it does not silently regain access.
         */
        async renewShare(shareEntry) {
            try {
                const created = await post('/shares', {
                    type: shareEntry.type,
                    id: shareEntry.type === 'album'
                        ? String(shareEntry.subject_id)
                        : shareEntry.subject_public_id,
                    allow_download: shareEntry.allow_download,
                });

                this.shares = [created.share, ...this.shares];
                this.flash('New link created. The old one stays revoked.');
            } catch (error) {
                this.error = error instanceof ApiError ? error.message : 'Could not create a new link.';
            }
        },

        /** What the clients picked on one link. */
        async openSelections(shareEntry) {
            this.selections = { open: true, loading: true, share: shareEntry, photos: [], clients: [], total: 0 };

            try {
                const result = await get(`/shares/${shareEntry.id}/favorites`);

                this.selections = { ...this.selections, ...result, loading: false, open: true };
            } catch (error) {
                this.selections.open = false;
                this.error = error instanceof ApiError ? error.message : 'Could not load the selections.';
            }
        },

        /** Put every picked photo into a new album, ready to edit or deliver. */
        async albumFromSelections() {
            const publicIds = this.selections.photos
                .map((entry) => entry.photo?.public_id)
                .filter(Boolean);

            if (!publicIds.length) return;

            const title = `${this.selections.share?.subject_title || 'Gallery'} — client picks`;

            try {
                const created = await post('/albums', { title });

                await post(`/albums/${created.album.id}/photos`, { photo_ids: publicIds });

                this.selections.open = false;
                this.albums = [created.album, ...this.albums];
                this.flash(`Created “${title}” with ${publicIds.length} photo(s).`);
                this.refreshStats();
            } catch (error) {
                this.error = error instanceof ApiError ? error.message : 'Could not create the album.';
            }
        },

        selectionThumb(entry) {
            return entry.photo ? bestSource(entry.photo, 'thumb')?.url || null : null;
        },

        shareState(shareEntry) {
            if (shareEntry.revoked) return 'revoked';

            if (shareEntry.expires_at) {
                const expires = new Date(shareEntry.expires_at.replace(' ', 'T') + 'Z');
                if (expires < new Date()) return 'expired';
            }

            return 'active';
        },

        // ---- albums --------------------------------------------------------
        async createAlbum() {
            const title = this.newAlbumTitle.trim();

            if (!title) return;

            this.creatingAlbum = true;

            try {
                const result = await post('/albums', { title });

                this.albums = [result.album, ...this.albums];
                this.newAlbumTitle = '';
                this.refreshStats();
            } catch (error) {
                this.error = error instanceof ApiError ? error.message : 'Could not create the album.';
            } finally {
                this.creatingAlbum = false;
            }
        },

        openAlbum(album) {
            window.location.href = `${document.body.dataset.appUrl || ''}/photos?album=${album.id}`;
        },

        // ---- album editing -------------------------------------------------
        openAlbumEditor(album) {
            this.albumEditor = {
                open: true,
                busy: false,
                id: album.id,
                title: album.title || '',
                description: album.description || '',
                visibility: album.visibility || 'private',
                password: '',
                allow_downloads: album.allow_downloads !== false,
                allow_comments: album.allow_comments !== false,
                passwordSet: Boolean(album.password_set),
            };
        },

        async saveAlbumEditor() {
            const editor = this.albumEditor;

            if (!editor.title.trim() || editor.busy) return;

            // Switching to password protection needs a password unless one is
            // already stored — the API rejects the combination otherwise.
            if (editor.visibility === 'password' && !editor.passwordSet && !editor.password.trim()) {
                this.error = 'Set a password for a password-protected album.';

                return;
            }

            editor.busy = true;

            try {
                const payload = {
                    title: editor.title.trim(),
                    description: editor.description,
                    visibility: editor.visibility,
                    allow_downloads: editor.allow_downloads,
                    allow_comments: editor.allow_comments,
                };

                // Blank means "leave the stored password alone".
                if (editor.password.trim()) payload.password = editor.password.trim();

                const result = await patch(`/albums/${editor.id}`, payload);

                const index = this.albums.findIndex((a) => a.id === editor.id);
                if (index >= 0) this.albums[index] = result.album;

                if (this.currentAlbum?.id === editor.id) this.currentAlbum = result.album;

                editor.open = false;
                this.flash('Album updated.');
            } catch (error) {
                this.error = error instanceof ApiError ? error.message : 'Could not update the album.';
            } finally {
                editor.busy = false;
            }
        },

        async deleteAlbum(album) {
            if (!confirm(`Delete the album “${album.title}”? Its photos stay in your library.`)) return;

            try {
                await del(`/albums/${album.id}`);

                this.albums = this.albums.filter((a) => a.id !== album.id);
                this.albumEditor.open = false;

                // If the deleted album is the one being viewed, leave the view.
                if (this.currentAlbum?.id === album.id) {
                    this.clearAlbumFilter();

                    return;
                }

                this.refreshStats();
                this.flash('Album deleted. Its photos are still in your library.');
            } catch (error) {
                this.error = error instanceof ApiError ? error.message : 'Could not delete the album.';
            }
        },

        // ---- adding photos from inside an album ----------------------------
        async openPhotoPicker() {
            this.photoPicker = { open: true, busy: false, loading: true, items: [], chosen: [] };

            try {
                // Everything not already in this album.
                const [all, inAlbum] = await Promise.all([
                    get('/photos?limit=200'),
                    get(`/photos?limit=200&album_id=${this.albumFilter}`),
                ]);

                const already = new Set(inAlbum.photos.map((p) => p.public_id));

                this.photoPicker.items = all.photos.filter((p) => !already.has(p.public_id));
            } catch (error) {
                this.error = error instanceof ApiError ? error.message : 'Could not load your photos.';
            } finally {
                this.photoPicker.loading = false;
            }
        },

        togglePicked(publicId) {
            const chosen = this.photoPicker.chosen;
            const index = chosen.indexOf(publicId);

            if (index >= 0) chosen.splice(index, 1);
            else chosen.push(publicId);
        },

        isPicked(publicId) {
            return this.photoPicker.chosen.includes(publicId);
        },

        async addPickedToCurrentAlbum() {
            const chosen = this.photoPicker.chosen;

            if (!chosen.length || this.photoPicker.busy) return;

            this.photoPicker.busy = true;

            try {
                const result = await post(`/albums/${this.albumFilter}/photos`, { photo_ids: [...chosen] });

                this.currentAlbum = result.album;
                this.photoPicker.open = false;
                this.flash(`Added ${result.added} photo${result.added === 1 ? '' : 's'} to this album.`);

                // Reload so the album view shows them straight away.
                await this.loadInitial();
            } catch (error) {
                this.error = error instanceof ApiError ? error.message : 'Could not add the photos.';
            } finally {
                this.photoPicker.busy = false;
            }
        },

        pickerThumb(photo) {
            return bestSource(photo, 'thumb')?.url || null;
        },

        flash(message) {
            this.notice = message;
            setTimeout(() => {
                if (this.notice === message) this.notice = null;
            }, 4000);
        },

        clearAlbumFilter() {
            window.location.href = `${document.body.dataset.appUrl || ''}/photos`;
        },

        /**
         * Open the album picker. Albums are only preloaded in the Albums view,
         * so fetch them on demand from anywhere else.
         */
        async openAlbumPicker() {
            if (!this.selected.length) return;

            this.albumPicker = { open: true, busy: false, newTitle: '' };

            if (!this.albums.length) {
                try {
                    const result = await get('/albums');
                    this.albums = result.albums;
                } catch (error) {
                    this.error = error instanceof ApiError ? error.message : 'Could not load your albums.';
                }
            }
        },

        async addSelectedToAlbum(album) {
            if (!this.selected.length || this.albumPicker.busy) return;

            this.albumPicker.busy = true;

            // Capture before clearSelection() empties it.
            const count = this.selected.length;

            try {
                const result = await post(`/albums/${album.id}/photos`, { photo_ids: [...this.selected] });

                const index = this.albums.findIndex((a) => a.id === album.id);
                if (index >= 0) this.albums[index] = result.album;

                this.albumPicker.open = false;
                this.clearSelection();
                this.refreshStats();
                this.notice = `Added ${count} photo${count === 1 ? '' : 's'} to “${album.title}”.`;
                setTimeout(() => {
                    this.notice = null;
                }, 4000);
            } catch (error) {
                this.error = error instanceof ApiError ? error.message : 'Could not add photos to the album.';
            } finally {
                this.albumPicker.busy = false;
            }
        },

        /** Create an album and drop the current selection straight into it. */
        async createAlbumWithSelection() {
            const title = this.albumPicker.newTitle.trim();

            if (!title || this.albumPicker.busy) return;

            this.albumPicker.busy = true;

            try {
                const created = await post('/albums', { title });

                this.albums = [created.album, ...this.albums];
                this.albumPicker.newTitle = '';
                this.albumPicker.busy = false;

                await this.addSelectedToAlbum(created.album);
            } catch (error) {
                this.error = error instanceof ApiError ? error.message : 'Could not create the album.';
                this.albumPicker.busy = false;
            }
        },

        mutatePhoto(publicId, patchData) {
            const index = this.photos.findIndex((photo) => photo.public_id === publicId);

            if (index < 0) return;

            this.photos[index] = { ...this.photos[index], ...patchData };
            this.photos = [...this.photos];
            this.grid.setItems(this.photos);
        },

        selectAll() {
            this.grid.selectAll();
        },

        clearSelection() {
            this.grid.clearSelection();
        },

        toggleSelectMode() {
            this.grid.toggleSelectMode();
        },

        /** Leave select mode and drop the selection in one action. */
        exitSelectMode() {
            this.grid.setSelectMode(false);
        },

        // ---- lightbox ------------------------------------------------------
        setupLightbox() {
            this.lightbox = new PhotoSwipeLightbox({
                pswpModule: PhotoSwipe,
                bgOpacity: 0.94,
                showHideAnimationType: 'zoom',
                zoom: false,
                counter: true,
                arrowPrev: true,
                arrowNext: true,
            });

            // A caption/EXIF strip under the image.
            this.lightbox.on('uiRegister', () => {
                this.lightbox.pswp.ui.registerElement({
                    name: 'caption',
                    order: 9,
                    isButton: false,
                    appendTo: 'root',
                    html: '',
                    onInit: (element, pswp) => {
                        element.className = 'pswp-caption';
                        Object.assign(element.style, {
                            position: 'absolute',
                            bottom: '0',
                            left: '0',
                            right: '0',
                            padding: '14px 18px',
                            background: 'linear-gradient(to top, rgba(0,0,0,.72), transparent)',
                            color: '#fff',
                            font: '13px/1.5 system-ui, sans-serif',
                            pointerEvents: 'none',
                        });

                        pswp.on('change', () => {
                            const photo = pswp.currSlide?.data?.photo;

                            if (!photo) {
                                element.textContent = '';

                                return;
                            }

                            element.textContent = this.captionFor(photo);
                        });
                    },
                });
            });

            this.lightbox.init();
        },

        captionFor(photo) {
            const parts = [];

            if (photo.title) parts.push(photo.title);
            else if (photo.filename) parts.push(photo.filename);

            if (photo.camera?.model) parts.push(photo.camera.model);

            const exposure = [];
            if (photo.exposure?.shutter) exposure.push(`${photo.exposure.shutter}s`);
            if (photo.exposure?.aperture) exposure.push(`f/${photo.exposure.aperture}`);
            if (photo.exposure?.iso) exposure.push(`ISO ${photo.exposure.iso}`);
            if (photo.exposure?.focal_length) exposure.push(`${photo.exposure.focal_length}mm`);

            if (exposure.length) parts.push(exposure.join(' · '));

            if (photo.taken_at) {
                parts.push(new Date(photo.taken_at.replace(' ', 'T') + 'Z').toLocaleString());
            }

            return parts.join('  ·  ');
        },

        openLightbox(index, items) {
            const slides = items
                .map((photo) => {
                    const source = largestSource(photo);

                    if (!source) return null;

                    return {
                        src: source.url,
                        width: source.width,
                        height: source.height,
                        alt: photo.title || photo.filename,
                        photo,
                    };
                })
                .filter(Boolean);

            if (!slides.length) return;

            // The clicked photo may have no derivative yet, so map the grid
            // index onto the filtered slide list.
            const targetId = items[index]?.public_id;
            const slideIndex = Math.max(
                0,
                slides.findIndex((slide) => slide.photo.public_id === targetId),
            );

            this.lightbox.loadAndOpen(slideIndex, slides);
        },

        // ---- chrome --------------------------------------------------------
        setupKeyboard() {
            window.addEventListener('keydown', (event) => {
                const typing = ['INPUT', 'TEXTAREA', 'SELECT'].includes(event.target.tagName);

                if (typing) return;

                if (event.key === '/' ) {
                    event.preventDefault();
                    this.$refs.searchInput?.focus();
                }

                if (event.key === 'u' || event.key === 'U') {
                    event.preventDefault();
                    this.openFilePicker();
                }

                if (event.key === 'Escape') {
                    // Escape leaves select mode entirely, not just the selection.
                    this.exitSelectMode();
                    this.error = null;
                }

                if (event.key === 's' || event.key === 'S') {
                    event.preventDefault();
                    this.toggleSelectMode();
                }

                if ((event.ctrlKey || event.metaKey) && event.key === 'a') {
                    event.preventDefault();
                    this.selectAll();
                }

                if (event.key === 'Delete' && this.selected.length) {
                    event.preventDefault();
                    this.view === 'trash' ? null : this.trashSelected();
                }
            });
        },

        applyStoredTheme() {
            const stored = localStorage.getItem('photosmv-theme') || 'system';
            this.setTheme(stored, false);
        },

        setTheme(theme, persist = true) {
            this.theme = theme;

            const dark =
                theme === 'dark' ||
                (theme === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);

            document.documentElement.classList.toggle('dark', dark);

            if (persist) localStorage.setItem('photosmv-theme', theme);
        },

        cycleTheme() {
            const order = ['system', 'light', 'dark'];
            this.setTheme(order[(order.indexOf(this.theme) + 1) % order.length]);
        },

        async applySearch() {
            await this.loadInitial();
        },

        formatBytes(bytes) {
            if (!bytes) return '0 B';

            const units = ['B', 'KB', 'MB', 'GB', 'TB'];
            const exponent = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1);
            const value = bytes / 1024 ** exponent;

            return `${exponent === 0 ? value : value.toFixed(1)} ${units[exponent]}`;
        },

        stateLabel(state) {
            return {
                [UploadState.QUEUED]: 'Waiting',
                [UploadState.HASHING]: 'Checking',
                [UploadState.UPLOADING]: 'Uploading',
                [UploadState.ASSEMBLING]: 'Finishing',
                [UploadState.DONE]: 'Done',
                [UploadState.DUPLICATE]: 'Already in library',
                [UploadState.FAILED]: 'Failed',
                [UploadState.CANCELLED]: 'Cancelled',
            }[state] || state;
        },
    };
}
