<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use RuntimeException;

/**
 * Derivative generation via the ImageMagick CLI.
 *
 * Two safety properties are load-bearing here:
 *
 *  1. The input is always addressed as `FORMAT:path[0]`. Pinning the coder
 *     stops ImageMagick from sniffing the content and picking a dangerous
 *     delegate (MVG/MSL/ephemeral/URL), which is the root of most
 *     ImageMagick RCEs. The `[0]` scene selector also means a 900-page TIFF or
 *     an animated GIF only ever yields one frame.
 *  2. -limit flags cap memory, map, disk and threads so one hostile image
 *     cannot exhaust the box.
 */
final class ImageProcessor
{
    /** ImageMagick's name for each format key we accept. */
    private const CODERS = [
        'jpeg' => 'JPEG',
        'png'  => 'PNG',
        'gif'  => 'GIF',
        'webp' => 'WEBP',
        'avif' => 'AVIF',
        'heic' => 'HEIC',
        'tiff' => 'TIFF',
        'jxl'  => 'JXL',
        'dng'  => 'DNG',
        'cr2'  => 'CR2',
        'cr3'  => 'CR3',
        'nef'  => 'NEF',
        'arw'  => 'ARW',
        'orf'  => 'ORF',
        'rw2'  => 'RW2',
    ];

    /**
     * @return array{width:int,height:int,megapixels:float}
     */
    public static function dimensions(string $path, string $formatKey): array
    {
        $output = ProcessRunner::mustRun([
            ProcessRunner::binary('magick'),
            'identify',
            '-format', '%w %h',
            self::input($path, $formatKey),
        ], 120);

        $parts = preg_split('/\s+/', trim($output)) ?: [];

        $width  = (int) ($parts[0] ?? 0);
        $height = (int) ($parts[1] ?? 0);

        if ($width <= 0 || $height <= 0) {
            throw new RuntimeException('Could not determine image dimensions.');
        }

        return [
            'width'      => $width,
            'height'     => $height,
            'megapixels' => round($width * $height / 1_000_000, 2),
        ];
    }

    /**
     * Reject decompression bombs before any resize work is attempted.
     */
    public static function assertWithinLimits(string $path, string $formatKey): array
    {
        $dimensions = self::dimensions($path, $formatKey);
        $maximum    = (int) Config::get('media.max_megapixels', 400);

        if ($dimensions['megapixels'] > $maximum) {
            throw new RuntimeException(sprintf(
                'Image is %.1f megapixels, above the %d MP limit.',
                $dimensions['megapixels'],
                $maximum,
            ));
        }

        return $dimensions;
    }

    /**
     * Build one derivative. Returns null when the source is smaller than the
     * target and the format matches, so we never upscale or store a pointless
     * copy.
     *
     * @param  array{name:string,width:int,formats:list<string>,square:bool,quality:int} $spec
     * @return array{path:string,width:int,height:int,size:int,format:string}|null
     */
    public static function derive(
        string $sourcePath,
        string $formatKey,
        array $spec,
        string $targetFormat,
        string $outputDirectory,
        array $sourceDimensions,
    ): ?array {
        $targetEdge = (int) $spec['width'];
        $square     = (bool) ($spec['square'] ?? false);
        $quality    = (int) ($spec['quality'] ?? 82);

        $longestEdge = max($sourceDimensions['width'], $sourceDimensions['height']);

        /*
         * Skip sizes above the source resolution — the resize only shrinks, so
         * a larger target would just duplicate the source.
         *
         * Two exceptions: the square thumbnail, which the grid always needs,
         * and any size marked `always`. `small` is marked so, because it is
         * the smallest aspect-preserving rendition — without it a sub-800px
         * photo would have only the square crop available, and every
         * aspect-correct tile would have to crop that again.
         */
        $exempt = $square || ! empty($spec['always']);

        if (! $exempt && $longestEdge <= $targetEdge && $targetEdge > 400) {
            return null;
        }

        if (! is_dir($outputDirectory) && ! @mkdir($outputDirectory, 0775, true) && ! is_dir($outputDirectory)) {
            throw new RuntimeException("Cannot create output directory: {$outputDirectory}");
        }

        $outputPath = $outputDirectory . DIRECTORY_SEPARATOR
            . $spec['name'] . '.' . $targetFormat;

        $command = array_merge(
            [ProcessRunner::binary('magick')],
            self::limitFlags(),
            [self::input($sourcePath, $formatKey)],
            // Honour the EXIF orientation flag, then strip it so viewers do not
            // rotate a second time.
            ['-auto-orient'],
            self::resizeFlags($targetEdge, $square),
            // Drop every metadata profile from derivatives: GPS coordinates
            // must not leak through a public thumbnail.
            ['-strip'],
            ['-colorspace', 'sRGB'],
            ['-interlace', $targetFormat === 'jpeg' ? 'JPEG' : 'none'],
            self::qualityFlags($targetFormat, $quality),
            [strtoupper($targetFormat) . ':' . $outputPath],
        );

        ProcessRunner::mustRun($command);

        if (! is_file($outputPath)) {
            throw new RuntimeException("ImageMagick produced no output for {$spec['name']}.{$targetFormat}");
        }

        $actual = self::dimensions($outputPath, $targetFormat);

        return [
            'path'   => $outputPath,
            'width'  => $actual['width'],
            'height' => $actual['height'],
            'size'   => (int) filesize($outputPath),
            'format' => $targetFormat,
        ];
    }

    /**
     * Average colour of the image, used as the grid placeholder before the
     * thumbnail loads.
     */
    public static function dominantColor(string $path, string $formatKey): ?string
    {
        try {
            $output = ProcessRunner::mustRun(array_merge(
                [ProcessRunner::binary('magick')],
                self::limitFlags(),
                [self::input($path, $formatKey)],
                ['-resize', '1x1!', '-depth', '8', '-format', '%[hex:p{0,0}]', 'info:'],
            ), 60);

            $hex = strtoupper(trim($output));

            // %[hex:...] can return RGBA; keep the RGB triplet.
            if (preg_match('/^([0-9A-F]{6})/', $hex, $m) === 1) {
                return '#' . $m[1];
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /**
     * A JPEG rendition of a RAW or HEIC original, so the rest of the ladder
     * decodes once instead of re-running libraw for every size.
     */
    public static function normaliseToJpeg(string $sourcePath, string $formatKey, string $outputPath): string
    {
        ProcessRunner::mustRun(array_merge(
            [ProcessRunner::binary('magick')],
            self::limitFlags(),
            [self::input($sourcePath, $formatKey)],
            ['-auto-orient', '-colorspace', 'sRGB', '-quality', '96'],
            ['JPEG:' . $outputPath],
        ));

        if (! is_file($outputPath)) {
            throw new RuntimeException('Failed to normalise the original to JPEG.');
        }

        return $outputPath;
    }

    /**
     * Pin the decoder and take only the first scene. Never let ImageMagick
     * infer the format from the file contents.
     */
    private static function input(string $path, string $formatKey): string
    {
        $coder = self::CODERS[strtolower($formatKey)] ?? null;

        if ($coder === null) {
            throw new RuntimeException("No ImageMagick coder mapped for '{$formatKey}'.");
        }

        return $coder . ':' . $path . '[0]';
    }

    /** @return list<string> */
    private static function limitFlags(): array
    {
        $limits = (array) Config::get('media.limits', []);

        return [
            '-limit', 'memory', (string) ($limits['memory'] ?? '512MiB'),
            '-limit', 'map',    (string) ($limits['map'] ?? '1GiB'),
            '-limit', 'disk',   (string) ($limits['disk'] ?? '4GiB'),
            '-limit', 'thread', (string) ($limits['thread'] ?? 2),
        ];
    }

    /** @return list<string> */
    private static function resizeFlags(int $edge, bool $square): array
    {
        if ($square) {
            // Centre-crop to a square: fill the box, then trim the overflow.
            return [
                '-resize', $edge . 'x' . $edge . '^',
                '-gravity', 'center',
                '-extent', $edge . 'x' . $edge,
            ];
        }

        // '>' means "only shrink", so a small source is never upscaled.
        return ['-resize', $edge . 'x' . $edge . '>'];
    }

    /** @return list<string> */
    private static function qualityFlags(string $format, int $quality): array
    {
        return match ($format) {
            'webp' => ['-quality', (string) $quality, '-define', 'webp:method=4'],
            'avif' => ['-quality', (string) $quality, '-define', 'heic:speed=6'],
            'jpeg' => ['-quality', (string) $quality, '-sampling-factor', '4:2:0'],
            'png'  => ['-define', 'png:compression-level=9'],
            default => ['-quality', (string) $quality],
        };
    }
}
