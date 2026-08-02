<?php

declare(strict_types=1);

namespace App\Queue\Jobs;

use App\Core\Config;
use App\Models\Photo;
use App\Queue\Job;
use App\Services\ExifExtractor;
use App\Services\ImageProcessor;
use App\Services\ProcessRunner;
use App\Services\StorageFactory;
use App\Services\VideoProcessor;
use App\Support\Logger;
use RuntimeException;
use Throwable;

/**
 * The whole post-upload pipeline for one item:
 *
 *   fetch original -> validate -> extract metadata -> build derivatives
 *   -> upload derivatives -> mark ready
 *
 * Everything happens in a per-job temp directory that is always cleaned up,
 * including on failure.
 */
final class ProcessMedia extends Job
{
    public static function queue(): string
    {
        return 'media';
    }

    public function handle(array $payload): void
    {
        $photoId = (int) ($payload['photo_id'] ?? 0);

        if ($photoId <= 0) {
            throw new RuntimeException('ProcessMedia requires a photo_id.');
        }

        $photo = Photo::find($photoId);

        if ($photo === null) {
            // Deleted between enqueue and execution: nothing to do.
            Logger::info('ProcessMedia skipped; photo no longer exists.', ['photo_id' => $photoId]);

            return;
        }

        if ($photo['status'] === 'ready') {
            return;
        }

        Photo::update($photoId, ['status' => 'processing', 'processing_error' => null]);

        $workDirectory = storage_path('tmp/job-' . $photoId . '-' . bin2hex(random_bytes(4)));

        if (! @mkdir($workDirectory, 0775, true) && ! is_dir($workDirectory)) {
            throw new RuntimeException("Cannot create work directory: {$workDirectory}");
        }

        try {
            $storage  = StorageFactory::make();
            $extension = pathinfo((string) $photo['storage_key'], PATHINFO_EXTENSION);
            $localOriginal = $workDirectory . DIRECTORY_SEPARATOR . 'original.' . $extension;

            if (! $storage->getToFile((string) $photo['storage_key'], $localOriginal)) {
                throw new RuntimeException('Original object is missing from storage: ' . $photo['storage_key']);
            }

            match ((string) $photo['kind']) {
                'video'        => $this->processVideo($photo, $localOriginal, $workDirectory),
                'image', 'raw' => $this->processImage($photo, $localOriginal, $workDirectory),
                default        => throw new RuntimeException('Unknown media kind: ' . $photo['kind']),
            };

            Photo::update($photoId, [
                'status'           => 'ready',
                'processed_at'     => gmdate('Y-m-d H:i:s'),
                'processing_error' => null,
            ]);

            Logger::info('Media processed.', [
                'photo_id' => $photoId,
                'kind'     => $photo['kind'],
                'format'   => $photo['format'],
            ]);
        } finally {
            self::removeDirectory($workDirectory);
        }
    }

    private function processImage(array $photo, string $localOriginal, string $workDirectory): void
    {
        $photoId   = (int) $photo['id'];
        $userId    = (int) $photo['user_id'];
        $publicId  = (string) $photo['public_id'];
        $formatKey = (string) $photo['format'];
        $isRaw     = (string) $photo['kind'] === 'raw';

        // Refuse decompression bombs before doing any real work.
        $dimensions = ImageProcessor::assertWithinLimits($localOriginal, $formatKey);

        $exif = ExifExtractor::extract($localOriginal, $isRaw ? 'raw' : 'image');

        /*
         * RAW and HEIC are expensive to decode, so decode once into a
         * high-quality JPEG and build the whole ladder from that instead of
         * re-running libraw or libheif for every size.
         */
        $sourcePath   = $localOriginal;
        $sourceFormat = $formatKey;

        if ($isRaw || $formatKey === 'heic' || $formatKey === 'jxl') {
            $normalised   = $workDirectory . DIRECTORY_SEPARATOR . 'normalised.jpg';
            $sourcePath   = ImageProcessor::normaliseToJpeg($localOriginal, $formatKey, $normalised);
            $sourceFormat = 'jpeg';
            $dimensions   = ImageProcessor::dimensions($sourcePath, 'jpeg');
        }

        $color   = ImageProcessor::dominantColor($sourcePath, $sourceFormat);
        $storage = StorageFactory::make();
        $built   = 0;

        foreach ((array) Config::get('media.derivatives', []) as $spec) {
            foreach ((array) $spec['formats'] as $targetFormat) {
                try {
                    $result = ImageProcessor::derive(
                        $sourcePath,
                        $sourceFormat,
                        $spec,
                        $targetFormat,
                        $workDirectory . DIRECTORY_SEPARATOR . $targetFormat,
                        $dimensions,
                    );
                } catch (Throwable $e) {
                    // One optional format failing (AVIF is the usual suspect)
                    // must not sink the whole photo.
                    if ($spec['name'] === 'thumb') {
                        throw $e;
                    }

                    Logger::warning('Derivative failed; continuing.', [
                        'photo_id' => $photoId,
                        'name'     => $spec['name'],
                        'format'   => $targetFormat,
                        'error'    => $e->getMessage(),
                    ]);

                    continue;
                }

                if ($result === null) {
                    continue;
                }

                $key = StorageFactory::derivativeKey($userId, $publicId, (string) $spec['name'], $targetFormat);

                $storage->putFile($key, $result['path'], self::mimeForFormat($targetFormat), true);

                Photo::addDerivative($photoId, [
                    'name'        => (string) $spec['name'],
                    'format'      => $targetFormat,
                    'storage_key' => $key,
                    'width'       => $result['width'],
                    'height'      => $result['height'],
                    'size_bytes'  => $result['size'],
                ]);

                $built++;
            }
        }

        if ($built === 0) {
            throw new RuntimeException('No derivatives could be generated for this image.');
        }

        Photo::update($photoId, array_filter([
            'width'          => $dimensions['width'],
            'height'         => $dimensions['height'],
            'dominant_color' => $color,
            'orientation'    => $exif['orientation'],
            'taken_at'       => $exif['taken_at'],
            'camera_make'    => $exif['camera_make'],
            'camera_model'   => $exif['camera_model'],
            'lens_model'     => $exif['lens_model'],
            'iso'            => $exif['iso'],
            'exposure_time'  => $exif['exposure_time'],
            'f_number'       => $exif['f_number'],
            'focal_length'   => $exif['focal_length'],
            'flash'          => $exif['flash'],
            'white_balance'  => $exif['white_balance'],
            'gps_latitude'   => $exif['gps_latitude'],
            'gps_longitude'  => $exif['gps_longitude'],
            'gps_altitude'   => $exif['gps_altitude'],
            'exif_raw'       => $exif['raw'] === []
                ? null
                : json_encode($exif['raw'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ], static fn (mixed $value): bool => $value !== null));
    }

    private function processVideo(array $photo, string $localOriginal, string $workDirectory): void
    {
        $photoId  = (int) $photo['id'];
        $userId   = (int) $photo['user_id'];
        $publicId = (string) $photo['public_id'];
        $storage  = StorageFactory::make();

        $probe = VideoProcessor::probe($localOriginal);

        // Poster frame, then the square thumbnail and preview sizes are derived
        // from it exactly like a still image.
        $posterPath = VideoProcessor::poster(
            $localOriginal,
            $workDirectory . DIRECTORY_SEPARATOR . 'poster.jpg',
            $probe['duration'],
        );

        $posterDimensions = ImageProcessor::dimensions($posterPath, 'jpeg');
        $built            = 0;

        foreach ((array) Config::get('media.derivatives', []) as $spec) {
            // Videos only need the grid thumbnail and one mid-size still.
            if (! in_array((string) $spec['name'], ['thumb', 'medium'], true)) {
                continue;
            }

            foreach ((array) $spec['formats'] as $targetFormat) {
                if (! in_array($targetFormat, ['webp', 'jpeg'], true)) {
                    continue;
                }

                $result = ImageProcessor::derive(
                    $posterPath,
                    'jpeg',
                    $spec,
                    $targetFormat,
                    $workDirectory . DIRECTORY_SEPARATOR . 'poster-' . $targetFormat,
                    $posterDimensions,
                );

                if ($result === null) {
                    continue;
                }

                $key = StorageFactory::derivativeKey($userId, $publicId, (string) $spec['name'], $targetFormat);
                $storage->putFile($key, $result['path'], self::mimeForFormat($targetFormat), true);

                Photo::addDerivative($photoId, [
                    'name'        => (string) $spec['name'],
                    'format'      => $targetFormat,
                    'storage_key' => $key,
                    'width'       => $result['width'],
                    'height'      => $result['height'],
                    'size_bytes'  => $result['size'],
                ]);

                $built++;
            }
        }

        if ($built === 0) {
            throw new RuntimeException('Could not generate a poster thumbnail for this video.');
        }

        // Transcode a web-playable preview unless the source is already
        // conservative H.264 at or below the target height.
        $needsPreview = $probe['codec'] !== 'h264' || $probe['height'] > (int) Config::get('media.video.preview_height', 720);

        if ($needsPreview) {
            try {
                $preview = VideoProcessor::preview(
                    $localOriginal,
                    $workDirectory . DIRECTORY_SEPARATOR . 'preview.mp4',
                );

                $key = sprintf('users/%d/videos/%s_preview.mp4', $userId, $publicId);
                $storage->putFile($key, $preview['path'], 'video/mp4', true);

                Photo::addDerivative($photoId, [
                    'name'        => 'preview',
                    'format'      => 'mp4',
                    'storage_key' => $key,
                    'width'       => $preview['width'],
                    'height'      => $preview['height'],
                    'size_bytes'  => $preview['size'],
                ]);
            } catch (Throwable $e) {
                // The still thumbnail already exists, so the item is viewable;
                // a missing preview just means the player uses the original.
                Logger::warning('Video preview transcode failed; keeping the original for playback.', [
                    'photo_id' => $photoId,
                    'error'    => $e->getMessage(),
                ]);
            }
        }

        Photo::update($photoId, array_filter([
            'width'            => $probe['width'],
            'height'           => $probe['height'],
            'duration_seconds' => $probe['duration'],
            'taken_at'         => $probe['created_at'],
            'dominant_color'   => ImageProcessor::dominantColor($posterPath, 'jpeg'),
        ], static fn (mixed $value): bool => $value !== null));
    }

    /** Leave a readable reason on the photo so the UI can stop spinning. */
    public function failed(array $payload, Throwable $exception): void
    {
        $photoId = (int) ($payload['photo_id'] ?? 0);

        if ($photoId > 0) {
            Photo::markFailed($photoId, $exception->getMessage());
        }
    }

    private static function mimeForFormat(string $format): string
    {
        return match ($format) {
            'webp' => 'image/webp',
            'avif' => 'image/avif',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'mp4'  => 'video/mp4',
            default => 'application/octet-stream',
        };
    }

    private static function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($directory);
    }
}
