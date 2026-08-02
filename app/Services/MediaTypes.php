<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\HttpException;

/**
 * Server-side format identification.
 *
 * The client's declared filename and Content-Type are treated as hints only.
 * The authoritative answer comes from magic bytes, because that is what
 * ImageMagick and ffmpeg will actually act on.
 */
final class MediaTypes
{
    /**
     * @return array{key:string,decoder:string,kind:string,mime:string,extension:string}
     */
    public static function sniff(string $path, string $clientFilename): array
    {
        if (! is_file($path)) {
            throw new \RuntimeException("Cannot sniff missing file: {$path}");
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new \RuntimeException("Cannot read {$path}");
        }

        $header = (string) fread($handle, 512);
        fclose($handle);

        $detected = self::fromMagicBytes($header, $path);

        // RAW containers are all TIFF-derived, so magic bytes alone cannot tell
        // a CR2 from an NEF. The extension disambiguates within that family only.
        if ($detected === 'tiff' || $detected === null) {
            $extension = strtolower(pathinfo($clientFilename, PATHINFO_EXTENSION));
            $byExt     = self::formatKeyForExtension($extension);

            if ($byExt !== null) {
                $decoder = (string) Config::get("media.formats.{$byExt}.decoder", 'image');

                if ($decoder === 'raw' || $detected === null) {
                    $detected = $byExt;
                }
            }
        }

        if ($detected === null) {
            throw HttpException::unprocessable(
                'That file type is not supported. Accepted: JPEG, PNG, GIF, WebP, AVIF, HEIC, TIFF, JXL, '
                . 'RAW (DNG/CR2/CR3/NEF/ARW/ORF/RW2), MP4 and MOV.'
            );
        }

        $format = (array) Config::get("media.formats.{$detected}", []);

        if ($format === []) {
            throw HttpException::unprocessable("Unsupported format: {$detected}");
        }

        $decoder = (string) ($format['decoder'] ?? 'image');

        return [
            'key'       => $detected,
            'decoder'   => $decoder,
            'kind'      => match ($decoder) {
                'video' => 'video',
                'raw'   => 'raw',
                default => 'image',
            },
            'mime'      => (string) (($format['mime'] ?? ['application/octet-stream'])[0]),
            'extension' => (string) (($format['ext'] ?? [$detected])[0]),
        ];
    }

    /** @return string|null config key from config/media.php formats */
    private static function fromMagicBytes(string $header, string $path): ?string
    {
        // JPEG
        if (str_starts_with($header, "\xFF\xD8\xFF")) {
            return 'jpeg';
        }

        // PNG
        if (str_starts_with($header, "\x89PNG\x0D\x0A\x1A\x0A")) {
            return 'png';
        }

        // GIF
        if (str_starts_with($header, 'GIF87a') || str_starts_with($header, 'GIF89a')) {
            return 'gif';
        }

        // RIFF....WEBP
        if (str_starts_with($header, 'RIFF') && substr($header, 8, 4) === 'WEBP') {
            return 'webp';
        }

        // JPEG XL: bare codestream, or the ISOBMFF-boxed variant.
        if (str_starts_with($header, "\xFF\x0A") || str_starts_with($header, "\x00\x00\x00\x0CJXL \x0D\x0A\x87\x0A")) {
            return 'jxl';
        }

        // ISO-BMFF family: HEIC, AVIF, MP4 and MOV all start with an ftyp box,
        // and only the brand tells them apart.
        if (substr($header, 4, 4) === 'ftyp') {
            $brand = strtolower(substr($header, 8, 4));

            // The compatible-brand list matters: iPhone HEICs use 'heic'/'heix'
            // but AVIF sequences can also advertise 'avis'.
            $brands = strtolower(substr($header, 8, 40));

            if (in_array($brand, ['heic', 'heix', 'hevc', 'hevx', 'mif1', 'msf1', 'heim', 'heis'], true)) {
                return str_contains($brands, 'avif') ? 'avif' : 'heic';
            }

            if (in_array($brand, ['avif', 'avis'], true)) {
                return 'avif';
            }

            if (in_array($brand, ['qt  ', 'qt'], true)) {
                return 'mov';
            }

            if (in_array($brand, ['isom', 'iso2', 'mp41', 'mp42', 'mp4v', 'avc1', 'dash', 'm4v ', 'm4a '], true)) {
                return 'mp4';
            }

            // Unknown ISO-BMFF brand: let ffprobe decide rather than guessing.
            return self::probeContainer($path);
        }

        // TIFF, and every TIFF-derived RAW container.
        if (str_starts_with($header, "II\x2A\x00") || str_starts_with($header, "MM\x00\x2A")) {
            return 'tiff';
        }

        // Big TIFF / some RAW variants
        if (str_starts_with($header, "II\x2B\x00") || str_starts_with($header, "MM\x00\x2B")) {
            return 'tiff';
        }

        // Fuji RAF, Canon CR3 wrapped differently, Panasonic RW2 quirks.
        if (str_starts_with($header, 'FUJIFILMCCD-RAW')) {
            return null; // not in the accepted set
        }

        return null;
    }

    private static function formatKeyForExtension(string $extension): ?string
    {
        foreach ((array) Config::get('media.formats', []) as $key => $format) {
            if (in_array($extension, (array) ($format['ext'] ?? []), true)) {
                return (string) $key;
            }
        }

        return null;
    }

    /** Ask ffprobe what an ambiguous ISO-BMFF container really is. */
    private static function probeContainer(string $path): ?string
    {
        try {
            $output = ProcessRunner::run([
                ProcessRunner::binary('ffprobe'),
                '-v', 'error',
                '-show_entries', 'format=format_name',
                '-of', 'default=nw=1:nk=1',
                $path,
            ], 20);

            if ($output['code'] !== 0) {
                return null;
            }

            $formats = strtolower(trim($output['stdout']));

            if (str_contains($formats, 'mov') || str_contains($formats, 'mp4')) {
                return str_contains($formats, 'mov') ? 'mov' : 'mp4';
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /** Detect whether a binary is runnable, returning its first version line. */
    public static function probeBinary(string $binary): ?string
    {
        try {
            $result = ProcessRunner::run([$binary, '-version'], 15);

            if ($result['code'] !== 0 && $result['stdout'] === '') {
                return null;
            }

            $firstLine = strtok($result['stdout'] !== '' ? $result['stdout'] : $result['stderr'], "\r\n");

            return $firstLine === false ? null : trim($firstLine);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Extension whitelist for the client-side file picker. */
    public static function acceptAttribute(): string
    {
        $parts = [];

        foreach ((array) Config::get('media.formats', []) as $format) {
            foreach ((array) ($format['ext'] ?? []) as $extension) {
                $parts[] = '.' . $extension;
            }
        }

        return implode(',', array_unique($parts));
    }
}
