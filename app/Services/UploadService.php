<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\AuthService;
use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Models\Photo;
use App\Models\User;
use App\Queue\Jobs\ProcessMedia;
use App\Queue\Queue;
use App\Support\Logger;
use RuntimeException;
use Throwable;

/**
 * Resumable chunked uploads.
 *
 * Flow: init -> PUT chunk (any order, retryable) -> complete.
 * Chunks land on local disk; only the assembled original is pushed to Spaces,
 * because Spaces multipart minimums (5 MB) do not suit small phone photos.
 */
final class UploadService
{
    /**
     * Create a session. Rejects the upload up-front if it cannot possibly fit
     * in the user's quota, so we do not transfer bytes we will refuse.
     *
     * @return array<string,mixed>
     */
    public function init(
        array $user,
        string $filename,
        int $sizeBytes,
        int $chunkSize,
        ?string $clientChecksum,
        ?int $albumId,
    ): array {
        $userId = (int) $user['id'];

        $maxUpload = (int) ($user['max_upload_bytes'] ?? 0);
        $maxUpload = $maxUpload > 0 ? $maxUpload : (int) Config::get('media.max_upload_bytes', 2 * 1024 ** 3);

        if ($sizeBytes <= 0) {
            throw HttpException::unprocessable('File size must be greater than zero.');
        }

        if ($sizeBytes > $maxUpload) {
            throw HttpException::payloadTooLarge(sprintf(
                'That file is %s. The per-file limit is %s.',
                self::humanBytes($sizeBytes),
                self::humanBytes($maxUpload),
            ));
        }

        $this->assertQuota($user, $sizeBytes);

        // Extension must be in the accepted set before we accept any bytes;
        // the authoritative magic-byte check happens at completion.
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        if ($extension === '' || ! $this->extensionAccepted($extension)) {
            throw HttpException::unprocessable(
                "Files of type '.{$extension}' are not supported."
            );
        }

        // A client checksum lets us skip the transfer entirely for a re-upload.
        if ($clientChecksum !== null) {
            $existing = Photo::findByChecksum($userId, $clientChecksum);

            if ($existing !== null && $existing['deleted_at'] === null) {
                return [
                    'duplicate' => true,
                    'photo'     => Photo::toPublicArray($existing, Photo::derivatives((int) $existing['id'])),
                ];
            }
        }

        $maxChunk  = (int) Config::get('storage.chunks.max_chunk_size', 8 * 1024 * 1024);
        $chunkSize = max(256 * 1024, min($chunkSize > 0 ? $chunkSize : $maxChunk, $maxChunk));

        $totalChunks = (int) ceil($sizeBytes / $chunkSize);
        $uploadId    = AuthService::uuid4();

        if ($albumId !== null) {
            $album = Database::instance()->selectOne(
                'SELECT id, user_id FROM albums WHERE id = :id AND deleted_at IS NULL',
                ['id' => $albumId],
            );

            if ($album === null || (int) $album['user_id'] !== $userId) {
                throw HttpException::notFound('Album not found.');
            }
        }

        $now = gmdate('Y-m-d H:i:s');

        $sessionId = Database::instance()->insert('upload_sessions', [
            'upload_id'       => $uploadId,
            'user_id'         => $userId,
            'filename'        => mb_substr(self::sanitiseFilename($filename), 0, 255),
            'size_bytes'      => $sizeBytes,
            'chunk_size'      => $chunkSize,
            'total_chunks'    => $totalChunks,
            'client_checksum' => $clientChecksum,
            'album_id'        => $albumId,
            'status'          => 'pending',
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);

        return [
            'duplicate'    => false,
            'upload_id'    => $uploadId,
            'session_id'   => $sessionId,
            'chunk_size'   => $chunkSize,
            'total_chunks' => $totalChunks,
            'received'     => [],
        ];
    }

    /** Report which chunks are already held, so a client can resume. */
    public function status(array $user, string $uploadId): array
    {
        $session = $this->session($user, $uploadId);

        $received = array_map(
            static fn (array $row): int => (int) $row['chunk_index'],
            Database::instance()->select(
                'SELECT chunk_index FROM upload_chunks WHERE upload_session_id = :id ORDER BY chunk_index',
                ['id' => (int) $session['id']],
            ),
        );

        return [
            'upload_id'    => $session['upload_id'],
            'status'       => $session['status'],
            'chunk_size'   => (int) $session['chunk_size'],
            'total_chunks' => (int) $session['total_chunks'],
            'received'     => $received,
            'bytes'        => (int) $session['received_bytes'],
        ];
    }

    /**
     * Persist one chunk. Re-sending the same index is idempotent, which is what
     * makes network retries safe.
     */
    public function storeChunk(array $user, string $uploadId, int $chunkIndex, string $temporaryPath): array
    {
        $session = $this->session($user, $uploadId);

        if (in_array($session['status'], ['completed', 'expired', 'failed'], true)) {
            throw HttpException::conflict('This upload session is no longer accepting chunks.');
        }

        $totalChunks = (int) $session['total_chunks'];

        if ($chunkIndex < 0 || $chunkIndex >= $totalChunks) {
            throw HttpException::unprocessable("Chunk index {$chunkIndex} is outside 0.." . ($totalChunks - 1) . '.');
        }

        $size = (int) filesize($temporaryPath);

        if ($size <= 0) {
            throw HttpException::unprocessable('Received an empty chunk.');
        }

        $chunkSize = (int) $session['chunk_size'];
        $isLast    = $chunkIndex === $totalChunks - 1;
        $expected  = $isLast
            ? ((int) $session['size_bytes'] - $chunkSize * ($totalChunks - 1))
            : $chunkSize;

        // Guards against a client that lies about chunk sizes to overflow the
        // declared total.
        if ($size > $chunkSize || (! $isLast && $size !== $chunkSize)) {
            throw HttpException::unprocessable(sprintf(
                'Chunk %d is %d bytes; expected %d.',
                $chunkIndex,
                $size,
                $expected,
            ));
        }

        $directory = $this->chunkDirectory($uploadId);

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException('Cannot create the chunk directory.');
        }

        $destination = $directory . DIRECTORY_SEPARATOR . $chunkIndex . '.part';

        if (! @rename($temporaryPath, $destination)) {
            // rename fails across volumes; copy is the fallback.
            if (! @copy($temporaryPath, $destination)) {
                throw new RuntimeException('Failed to persist the chunk.');
            }

            @unlink($temporaryPath);
        }

        $db  = Database::instance();
        $now = gmdate('Y-m-d H:i:s');

        $db->statement(
            'INSERT INTO upload_chunks (upload_session_id, chunk_index, size_bytes, checksum_sha256, received_at)
             VALUES (:session_id, :chunk_index, :size_bytes, :checksum, :received_at)
             ON DUPLICATE KEY UPDATE size_bytes = VALUES(size_bytes), received_at = VALUES(received_at)',
            [
                'session_id'  => (int) $session['id'],
                'chunk_index' => $chunkIndex,
                'size_bytes'  => $size,
                'checksum'    => hash_file('sha256', $destination),
                'received_at' => $now,
            ],
        );

        // Recompute from the chunk rows rather than incrementing, so a resent
        // chunk cannot inflate the counters.
        $totals = $db->selectOne(
            'SELECT COUNT(*) AS chunks, COALESCE(SUM(size_bytes), 0) AS bytes
             FROM upload_chunks WHERE upload_session_id = :id',
            ['id' => (int) $session['id']],
        ) ?? ['chunks' => 0, 'bytes' => 0];

        $db->update('upload_sessions', [
            'received_chunks' => (int) $totals['chunks'],
            'received_bytes'  => (int) $totals['bytes'],
            'status'          => 'uploading',
            'updated_at'      => $now,
        ], ['id' => (int) $session['id']]);

        return [
            'upload_id'       => $uploadId,
            'chunk_index'     => $chunkIndex,
            'received_chunks' => (int) $totals['chunks'],
            'total_chunks'    => $totalChunks,
            'complete'        => (int) $totals['chunks'] === $totalChunks,
        ];
    }

    /**
     * Assemble, validate, store and enqueue. This is the only place a photo row
     * is created from an upload.
     */
    public function complete(array $user, string $uploadId): array
    {
        $session = $this->session($user, $uploadId);
        $userId  = (int) $user['id'];
        $db      = Database::instance();

        if ((string) $session['status'] === 'completed' && $session['photo_id'] !== null) {
            $photo = Photo::find((int) $session['photo_id']);

            if ($photo !== null) {
                return ['photo' => Photo::toPublicArray($photo, Photo::derivatives((int) $photo['id']))];
            }
        }

        $totalChunks = (int) $session['total_chunks'];

        $received = array_map(
            static fn (array $row): int => (int) $row['chunk_index'],
            $db->select(
                'SELECT chunk_index FROM upload_chunks WHERE upload_session_id = :id ORDER BY chunk_index',
                ['id' => (int) $session['id']],
            ),
        );

        $missing = array_values(array_diff(range(0, $totalChunks - 1), $received));

        if ($missing !== []) {
            throw HttpException::badRequest(
                'Upload is incomplete; ' . count($missing) . ' chunk(s) are still missing.',
                ['missing_chunks' => array_slice($missing, 0, 100)],
            );
        }

        $db->update('upload_sessions', [
            'status'     => 'assembling',
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['id' => (int) $session['id']]);

        $assembled = storage_path('tmp/assembled-' . $uploadId . '.bin');

        try {
            $checksum = $this->assemble($uploadId, $totalChunks, $assembled);

            $actualSize = (int) filesize($assembled);

            if ($actualSize !== (int) $session['size_bytes']) {
                throw HttpException::unprocessable(sprintf(
                    'Assembled size is %d bytes but %d were declared.',
                    $actualSize,
                    (int) $session['size_bytes'],
                ));
            }

            if ($session['client_checksum'] !== null
                && ! hash_equals((string) $session['client_checksum'], $checksum)) {
                throw HttpException::unprocessable(
                    'The assembled file does not match the checksum the client declared. Please retry the upload.'
                );
            }

            // Authoritative format decision, from the bytes themselves.
            $type = MediaTypes::sniff($assembled, (string) $session['filename']);

            // Re-check the quota: other uploads may have completed since init.
            $freshUser = User::find($userId) ?? $user;
            $this->assertQuota($freshUser, $actualSize);

            $duplicate = Photo::findByChecksum($userId, $checksum);

            if ($duplicate !== null) {
                $this->finishSession($session, $duplicate['deleted_at'] === null ? (int) $duplicate['id'] : null);

                if ($duplicate['deleted_at'] === null) {
                    Logger::info('Duplicate upload short-circuited.', [
                        'user_id'  => $userId,
                        'photo_id' => (int) $duplicate['id'],
                    ]);

                    return [
                        'duplicate' => true,
                        'photo'     => Photo::toPublicArray($duplicate, Photo::derivatives((int) $duplicate['id'])),
                    ];
                }

                // The prior copy is in the recycle bin; restore it rather than
                // creating a second row that would violate the unique index.
                Photo::update((int) $duplicate['id'], ['deleted_at' => null, 'status' => 'pending']);
                Queue::push(ProcessMedia::class, ['photo_id' => (int) $duplicate['id']]);

                $restored = Photo::find((int) $duplicate['id']);

                return [
                    'restored' => true,
                    'photo'    => Photo::toPublicArray($restored ?? $duplicate),
                ];
            }

            $publicId   = AuthService::uuid4();
            $storageKey = StorageFactory::originalKey($userId, $publicId, $type['extension']);

            // Originals stay private; only derivatives are public-read.
            StorageFactory::make()->putFile($storageKey, $assembled, $type['mime'], false);

            $photoId = $db->transaction(function (Database $db) use (
                $userId,
                $publicId,
                $session,
                $storageKey,
                $type,
                $actualSize,
                $checksum
            ): int {
                $photoId = Photo::create([
                    'user_id'           => $userId,
                    'public_id'         => $publicId,
                    'original_filename' => $session['filename'],
                    'storage_key'       => $storageKey,
                    'kind'              => $type['kind'],
                    'format'            => $type['key'],
                    'mime'              => $type['mime'],
                    'size_bytes'        => $actualSize,
                    'checksum_sha256'   => $checksum,
                    'status'            => 'pending',
                ]);

                if ($session['album_id'] !== null) {
                    $db->statement(
                        'INSERT IGNORE INTO album_photos (album_id, photo_id, position, added_by, added_at)
                         VALUES (:album_id, :photo_id, 0, :added_by, :added_at)',
                        [
                            'album_id'  => (int) $session['album_id'],
                            'photo_id'  => $photoId,
                            'added_by'  => $userId,
                            'added_at'  => gmdate('Y-m-d H:i:s'),
                        ],
                    );

                    $db->statement(
                        'UPDATE albums SET photos_count = (
                            SELECT COUNT(*) FROM album_photos WHERE album_id = :album_id
                         ) WHERE id = :album_id2',
                        ['album_id' => (int) $session['album_id'], 'album_id2' => (int) $session['album_id']],
                    );
                }

                User::addStorageUsed($userId, $actualSize);

                $db->statement(
                    'INSERT INTO storage_usage (user_id, day, bytes_added, uploads_count)
                     VALUES (:user_id, :day, :bytes, 1)
                     ON DUPLICATE KEY UPDATE
                        bytes_added = bytes_added + VALUES(bytes_added),
                        uploads_count = uploads_count + 1',
                    ['user_id' => $userId, 'day' => gmdate('Y-m-d'), 'bytes' => $actualSize],
                );

                return $photoId;
            });

            $this->finishSession($session, $photoId);

            Queue::push(ProcessMedia::class, ['photo_id' => $photoId]);

            $photo = Photo::find($photoId);

            return [
                'duplicate' => false,
                'photo'     => Photo::toPublicArray($photo ?? []),
            ];
        } catch (Throwable $e) {
            $db->update('upload_sessions', [
                'status'     => 'failed',
                'error'      => mb_substr($e->getMessage(), 0, 500),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ], ['id' => (int) $session['id']]);

            throw $e;
        } finally {
            if (is_file($assembled)) {
                @unlink($assembled);
            }
        }
    }

    public function abort(array $user, string $uploadId): void
    {
        $session = $this->session($user, $uploadId);

        $this->removeChunks($uploadId);

        Database::instance()->update('upload_sessions', [
            'status'     => 'failed',
            'error'      => 'Aborted by the client.',
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['id' => (int) $session['id']]);
    }

    /**
     * Concatenate chunks in index order, hashing as we stream so the file is
     * only read once.
     */
    private function assemble(string $uploadId, int $totalChunks, string $destination): string
    {
        $directory = $this->chunkDirectory($uploadId);

        if (! is_dir(dirname($destination))
            && ! @mkdir(dirname($destination), 0775, true)
            && ! is_dir(dirname($destination))) {
            throw new RuntimeException('Cannot create the assembly directory.');
        }

        $output = fopen($destination, 'wb');

        if ($output === false) {
            throw new RuntimeException('Cannot open the assembly target for writing.');
        }

        $context = hash_init('sha256');

        try {
            for ($index = 0; $index < $totalChunks; $index++) {
                $chunkPath = $directory . DIRECTORY_SEPARATOR . $index . '.part';

                if (! is_file($chunkPath)) {
                    throw HttpException::badRequest("Chunk {$index} is missing from disk.");
                }

                $input = fopen($chunkPath, 'rb');

                if ($input === false) {
                    throw new RuntimeException("Cannot read chunk {$index}.");
                }

                try {
                    while (! feof($input)) {
                        $buffer = fread($input, 1024 * 1024);

                        if ($buffer === false) {
                            throw new RuntimeException("Read error on chunk {$index}.");
                        }

                        if ($buffer === '') {
                            continue;
                        }

                        hash_update($context, $buffer);

                        if (fwrite($output, $buffer) === false) {
                            throw new RuntimeException('Write error while assembling.');
                        }
                    }
                } finally {
                    fclose($input);
                }
            }
        } finally {
            fclose($output);
        }

        $this->removeChunks($uploadId);

        return hash_final($context);
    }

    private function finishSession(array $session, ?int $photoId): void
    {
        Database::instance()->update('upload_sessions', [
            'status'     => 'completed',
            'photo_id'   => $photoId,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['id' => (int) $session['id']]);
    }

    private function assertQuota(array $user, int $incomingBytes): void
    {
        $quota = User::quotaBytes($user);

        if ($quota === 0) {
            return; // unlimited
        }

        $used = (int) ($user['storage_used'] ?? 0);

        if ($used + $incomingBytes > $quota) {
            throw new HttpException(413, sprintf(
                'This upload needs %s but only %s of your %s quota is free.',
                self::humanBytes($incomingBytes),
                self::humanBytes(max(0, $quota - $used)),
                self::humanBytes($quota),
            ));
        }
    }

    /** @return array<string,mixed> */
    private function session(array $user, string $uploadId): array
    {
        if (preg_match('/^[0-9a-f-]{36}$/i', $uploadId) !== 1) {
            throw HttpException::notFound('Upload session not found.');
        }

        $session = Database::instance()->selectOne(
            'SELECT * FROM upload_sessions WHERE upload_id = :upload_id',
            ['upload_id' => $uploadId],
        );

        // Scoped to the owner: one user must never be able to push chunks into
        // another user's session.
        if ($session === null || (int) $session['user_id'] !== (int) $user['id']) {
            throw HttpException::notFound('Upload session not found.');
        }

        return $session;
    }

    private function chunkDirectory(string $uploadId): string
    {
        if (preg_match('/^[0-9a-f-]{36}$/i', $uploadId) !== 1) {
            throw new RuntimeException('Unsafe upload id.');
        }

        return rtrim((string) Config::get('storage.chunks.path', storage_path('chunks')), '/\\')
            . DIRECTORY_SEPARATOR . $uploadId;
    }

    private function removeChunks(string $uploadId): void
    {
        $directory = $this->chunkDirectory($uploadId);

        if (! is_dir($directory)) {
            return;
        }

        foreach (glob($directory . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($directory);
    }

    private function extensionAccepted(string $extension): bool
    {
        foreach ((array) Config::get('media.formats', []) as $format) {
            if (in_array($extension, (array) ($format['ext'] ?? []), true)) {
                return true;
            }
        }

        return false;
    }

    /** Strip directory components and anything that is not filename-safe. */
    public static function sanitiseFilename(string $filename): string
    {
        $filename = str_replace(['\\', '/'], '', $filename);
        $filename = preg_replace('/[\x00-\x1F\x7F]/u', '', $filename) ?? $filename;
        $filename = trim($filename);

        return $filename === '' ? 'upload' : $filename;
    }

    public static function humanBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $index = 0;
        $value = (float) $bytes;

        while ($value >= 1024 && $index < count($units) - 1) {
            $value /= 1024;
            $index++;
        }

        return ($index === 0 ? (string) (int) $value : number_format($value, 1)) . ' ' . $units[$index];
    }
}
