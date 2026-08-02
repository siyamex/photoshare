/**
 * Resumable chunked uploader.
 *
 * Protocol:
 *   POST /uploads                        -> { upload_id, chunk_size, total_chunks }
 *   PUT  /uploads/{id}/chunks/{index}    -> idempotent, any order, retryable
 *   POST /uploads/{id}/complete          -> assembles server-side, returns the photo
 *
 * Interrupted uploads resume by asking GET /uploads/{id} which chunks already
 * landed, so a dropped connection costs one chunk, not the whole file.
 */

import { api, post, get, putBinary, ApiError } from './api.js';

// Only hash files small enough to fit in memory. WebCrypto has no incremental
// digest API, so a 2 GB file cannot be hashed client-side without exhausting
// the tab. Above this threshold the server computes the checksum while it
// assembles, and de-duplication still happens — just one round trip later.
const CLIENT_HASH_LIMIT = 64 * 1024 * 1024;

const MAX_PARALLEL_CHUNKS = 3;
const MAX_CHUNK_ATTEMPTS = 4;

export const UploadState = {
    QUEUED: 'queued',
    HASHING: 'hashing',
    UPLOADING: 'uploading',
    ASSEMBLING: 'assembling',
    DONE: 'done',
    DUPLICATE: 'duplicate',
    FAILED: 'failed',
    CANCELLED: 'cancelled',
};

async function sha256Hex(file) {
    if (!crypto?.subtle) return null;

    try {
        const buffer = await file.arrayBuffer();
        const digest = await crypto.subtle.digest('SHA-256', buffer);

        return Array.from(new Uint8Array(digest))
            .map((byte) => byte.toString(16).padStart(2, '0'))
            .join('');
    } catch {
        // Out of memory, or a file the browser could not read — proceed
        // without a client checksum rather than failing the upload.
        return null;
    }
}

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

/**
 * One file's upload. Reports progress through the `onChange` callback so the
 * Alpine component can stay a dumb renderer.
 */
export class Upload {
    constructor(file, { albumId = null, onChange = () => {} } = {}) {
        this.file = file;
        this.albumId = albumId;
        this.onChange = onChange;

        this.id = `${file.name}-${file.size}-${file.lastModified}-${Math.random().toString(36).slice(2, 8)}`;
        this.state = UploadState.QUEUED;
        this.uploadedBytes = 0;
        this.error = null;
        this.photo = null;
        this.uploadId = null;

        this.controller = new AbortController();
        this.cancelled = false;
    }

    get progress() {
        if (this.state === UploadState.DONE || this.state === UploadState.DUPLICATE) return 100;
        if (!this.file.size) return 0;

        // Cap at 99 until the server confirms, so the bar never sits at 100
        // while assembly is still running.
        return Math.min(99, Math.round((this.uploadedBytes / this.file.size) * 100));
    }

    touch(patch = {}) {
        Object.assign(this, patch);
        this.onChange(this);
    }

    cancel() {
        this.cancelled = true;
        this.controller.abort();
        this.touch({ state: UploadState.CANCELLED });

        if (this.uploadId) {
            // Best effort: free the server's chunk directory.
            api(`/uploads/${this.uploadId}`, { method: 'DELETE' }).catch(() => {});
        }
    }

    async start() {
        try {
            let checksum = null;

            if (this.file.size <= CLIENT_HASH_LIMIT) {
                this.touch({ state: UploadState.HASHING });
                checksum = await sha256Hex(this.file);
            }

            if (this.cancelled) return this;

            const session = await post('/uploads', {
                filename: this.file.name,
                size: this.file.size,
                checksum,
                album_id: this.albumId,
            });

            // The server already holds these exact bytes for this user.
            if (session.duplicate) {
                this.touch({
                    state: UploadState.DUPLICATE,
                    photo: session.photo,
                    uploadedBytes: this.file.size,
                });

                return this;
            }

            this.uploadId = session.upload_id;
            const chunkSize = session.chunk_size;
            const totalChunks = session.total_chunks;

            // Resume: skip anything the server already has.
            const alreadyHave = new Set(session.received || []);

            if (alreadyHave.size) {
                this.uploadedBytes = alreadyHave.size * chunkSize;
            }

            this.touch({ state: UploadState.UPLOADING });

            const pending = [];
            for (let index = 0; index < totalChunks; index += 1) {
                if (!alreadyHave.has(index)) pending.push(index);
            }

            await this.uploadChunks(pending, chunkSize, totalChunks);

            if (this.cancelled) return this;

            this.touch({ state: UploadState.ASSEMBLING });

            const result = await post(`/uploads/${this.uploadId}/complete`);

            this.touch({
                state: result.duplicate ? UploadState.DUPLICATE : UploadState.DONE,
                photo: result.photo,
                uploadedBytes: this.file.size,
            });
        } catch (error) {
            if (this.cancelled) return this;

            this.touch({
                state: UploadState.FAILED,
                error: error instanceof ApiError ? error.message : 'Upload failed. Please try again.',
            });
        }

        return this;
    }

    /** Bounded-concurrency worker pool over the pending chunk indexes. */
    async uploadChunks(indexes, chunkSize, totalChunks) {
        const queue = [...indexes];
        const workers = [];
        const parallel = Math.min(MAX_PARALLEL_CHUNKS, queue.length || 1);

        for (let worker = 0; worker < parallel; worker += 1) {
            workers.push(
                (async () => {
                    while (queue.length && !this.cancelled) {
                        const index = queue.shift();
                        await this.uploadChunk(index, chunkSize, totalChunks);
                    }
                })(),
            );
        }

        await Promise.all(workers);
    }

    async uploadChunk(index, chunkSize, totalChunks) {
        const start = index * chunkSize;
        const end = index === totalChunks - 1 ? this.file.size : Math.min(start + chunkSize, this.file.size);
        const blob = this.file.slice(start, end);

        let lastError = null;

        for (let attempt = 1; attempt <= MAX_CHUNK_ATTEMPTS; attempt += 1) {
            if (this.cancelled) return;

            try {
                await putBinary(`/uploads/${this.uploadId}/chunks/${index}`, blob, {
                    signal: this.controller.signal,
                });

                this.touch({ uploadedBytes: this.uploadedBytes + blob.size });

                return;
            } catch (error) {
                lastError = error;

                // A 4xx other than 429 means retrying will not help.
                if (error instanceof ApiError && error.status >= 400 && error.status < 500 && error.status !== 429) {
                    throw error;
                }

                if (attempt < MAX_CHUNK_ATTEMPTS) {
                    await sleep(500 * 2 ** (attempt - 1));
                }
            }
        }

        throw lastError || new Error(`Chunk ${index} failed.`);
    }
}

/**
 * Serialises uploads two at a time. Photographers drop 300 files at once;
 * firing 300 concurrent sessions would collapse both the browser and PHP-FPM.
 */
export class UploadQueue {
    constructor({ concurrency = 2, onChange = () => {} } = {}) {
        this.concurrency = concurrency;
        this.onChange = onChange;
        this.uploads = [];
        this.running = 0;
        this.waiting = [];
    }

    add(files, { albumId = null } = {}) {
        const added = [];

        for (const file of files) {
            const upload = new Upload(file, { albumId, onChange: () => this.onChange(this) });
            this.uploads.push(upload);
            this.waiting.push(upload);
            added.push(upload);
        }

        this.onChange(this);
        this.pump();

        return added;
    }

    pump() {
        while (this.running < this.concurrency && this.waiting.length) {
            const upload = this.waiting.shift();

            if (upload.cancelled) continue;

            this.running += 1;

            upload
                .start()
                .catch(() => {})
                .finally(() => {
                    this.running -= 1;
                    this.onChange(this);
                    this.pump();
                });
        }
    }

    retry(upload) {
        if (![UploadState.FAILED, UploadState.CANCELLED].includes(upload.state)) return;

        upload.cancelled = false;
        upload.controller = new AbortController();
        upload.error = null;
        upload.uploadedBytes = 0;
        upload.touch({ state: UploadState.QUEUED });

        this.waiting.push(upload);
        this.pump();
    }

    cancelAll() {
        this.waiting = [];
        this.uploads.forEach((upload) => {
            if ([UploadState.QUEUED, UploadState.HASHING, UploadState.UPLOADING].includes(upload.state)) {
                upload.cancel();
            }
        });
    }

    clearFinished() {
        this.uploads = this.uploads.filter(
            (upload) => ![UploadState.DONE, UploadState.DUPLICATE, UploadState.CANCELLED].includes(upload.state),
        );
        this.onChange(this);
    }

    get stats() {
        const counts = { total: this.uploads.length, done: 0, failed: 0, active: 0, duplicate: 0 };

        for (const upload of this.uploads) {
            if (upload.state === UploadState.DONE) counts.done += 1;
            else if (upload.state === UploadState.DUPLICATE) counts.duplicate += 1;
            else if (upload.state === UploadState.FAILED) counts.failed += 1;
            else if (upload.state !== UploadState.CANCELLED) counts.active += 1;
        }

        return counts;
    }
}
