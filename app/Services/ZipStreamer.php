<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Photo;
use App\Support\Logger;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Builds a ZIP of original files and streams it to the client.
 *
 * ZipArchive needs a real file on disk, so the archive is assembled in the
 * temp directory, streamed out, then deleted — always, including on failure.
 * Storage originals are pulled down one at a time so memory stays flat
 * regardless of album size.
 */
final class ZipStreamer
{
    /** Refuse absurd archives rather than melting the box. */
    private const MAX_FILES = 500;
    private const MAX_BYTES = 8 * 1024 ** 3;

    /**
     * @param list<array<string,mixed>> $photos raw photo rows
     */
    public static function streamPhotos(array $photos, string $downloadName): void
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('ext-zip is not installed, so ZIP downloads are unavailable.');
        }

        if ($photos === []) {
            throw new RuntimeException('There is nothing to download.');
        }

        if (count($photos) > self::MAX_FILES) {
            throw new RuntimeException(sprintf(
                'This selection has %d files; ZIP downloads are limited to %d at a time.',
                count($photos),
                self::MAX_FILES,
            ));
        }

        $totalBytes = array_sum(array_map(static fn (array $p): int => (int) $p['size_bytes'], $photos));

        if ($totalBytes > self::MAX_BYTES) {
            throw new RuntimeException(sprintf(
                'This selection is %s; ZIP downloads are limited to %s.',
                UploadService::humanBytes($totalBytes),
                UploadService::humanBytes(self::MAX_BYTES),
            ));
        }

        $workDirectory = storage_path('tmp/zip-' . bin2hex(random_bytes(8)));

        if (! @mkdir($workDirectory, 0775, true) && ! is_dir($workDirectory)) {
            throw new RuntimeException('Cannot create a working directory for the archive.');
        }

        $archivePath = $workDirectory . DIRECTORY_SEPARATOR . 'archive.zip';

        try {
            $zip = new ZipArchive();

            if ($zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not create the archive.');
            }

            $storage = StorageFactory::make();
            $used    = [];
            $added   = 0;

            foreach ($photos as $photo) {
                $local = $workDirectory . DIRECTORY_SEPARATOR . 'f' . $added . '.bin';

                if (! $storage->getToFile((string) $photo['storage_key'], $local)) {
                    Logger::warning('Skipping a missing original while zipping.', [
                        'photo_id' => (int) $photo['id'],
                        'key'      => $photo['storage_key'],
                    ]);

                    continue;
                }

                $zip->addFile($local, self::uniqueEntryName((string) $photo['original_filename'], $used));
                $added++;
            }

            if ($added === 0) {
                $zip->close();

                throw new RuntimeException('None of the original files could be read.');
            }

            // close() is what actually writes the archive; the per-file
            // temporaries must survive until this returns.
            if (! $zip->close()) {
                throw new RuntimeException('Failed to finalise the archive.');
            }

            self::send($archivePath, $downloadName);
        } finally {
            self::cleanup($workDirectory);
        }
    }

    /**
     * ZIP entries must be unique and must not contain path separators, or an
     * extractor could be tricked into writing outside the target directory.
     *
     * @param array<string,int> $used
     */
    private static function uniqueEntryName(string $filename, array &$used): string
    {
        $safe = str_replace(['\\', '/', "\0"], '', $filename);
        $safe = preg_replace('/[\x00-\x1F\x7F]/u', '', $safe) ?? $safe;
        $safe = ltrim(trim($safe), '.');

        if ($safe === '') {
            $safe = 'photo';
        }

        $key = strtolower($safe);

        if (! isset($used[$key])) {
            $used[$key] = 1;

            return $safe;
        }

        $extension = pathinfo($safe, PATHINFO_EXTENSION);
        $base      = pathinfo($safe, PATHINFO_FILENAME);
        $candidate = sprintf('%s (%d)%s', $base, $used[$key]++, $extension === '' ? '' : '.' . $extension);

        return $candidate;
    }

    private static function send(string $archivePath, string $downloadName): void
    {
        $size = (int) filesize($archivePath);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        http_response_code(200);
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . self::headerSafe($downloadName) . '"');
        header('Content-Length: ' . $size);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');

        $handle = fopen($archivePath, 'rb');

        if ($handle === false) {
            throw new RuntimeException('Cannot read the finished archive.');
        }

        while (! feof($handle)) {
            $chunk = fread($handle, 262144);

            if ($chunk === false || $chunk === '') {
                break;
            }

            echo $chunk;
            flush();

            if (connection_aborted() === 1) {
                break;
            }
        }

        fclose($handle);
    }

    /** Strip anything that could break out of the Content-Disposition value. */
    private static function headerSafe(string $name): string
    {
        $name = preg_replace('/[^\w\-. ]+/u', '_', $name) ?? 'download';
        $name = trim($name);

        return $name === '' ? 'download.zip' : $name;
    }

    private static function cleanup(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        try {
            foreach (glob($directory . '/*') ?: [] as $file) {
                @unlink($file);
            }

            @rmdir($directory);
        } catch (Throwable $e) {
            Logger::warning('Could not clean up a zip work directory.', [
                'directory' => $directory,
                'error'     => $e->getMessage(),
            ]);
        }
    }
}
