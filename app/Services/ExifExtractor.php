<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Logger;
use Throwable;

/**
 * EXIF extraction with two backends: PHP's ext-exif for JPEG/TIFF, and
 * ImageMagick's identify for everything else (HEIC, RAW, AVIF), whose metadata
 * ext-exif cannot read.
 *
 * @phpstan-type ExifData array{
 *     taken_at:?string, camera_make:?string, camera_model:?string, lens_model:?string,
 *     iso:?int, exposure_time:?string, f_number:?float, focal_length:?float,
 *     flash:?string, white_balance:?string, orientation:?int,
 *     gps_latitude:?float, gps_longitude:?float, gps_altitude:?float, raw:array
 * }
 */
final class ExifExtractor
{
    public static function extract(string $path, string $decoder): array
    {
        $data = self::blank();

        try {
            $native = $decoder === 'image' ? self::fromNativeExif($path) : null;

            if ($native !== null && $native !== []) {
                $data = array_merge($data, $native);
            }

            // RAW and HEIC need ImageMagick; it also fills gaps left by ext-exif.
            if ($decoder === 'raw' || $data['camera_model'] === null || $data['taken_at'] === null) {
                $magick = self::fromMagick($path);

                foreach ($magick as $key => $value) {
                    if ($value !== null && ($data[$key] ?? null) === null) {
                        $data[$key] = $value;
                    }
                }
            }
        } catch (Throwable $e) {
            // Missing or corrupt metadata must never fail an upload.
            Logger::debug('EXIF extraction failed', ['path' => basename($path), 'error' => $e->getMessage()]);
        }

        return $data;
    }

    private static function blank(): array
    {
        return [
            'taken_at'      => null,
            'camera_make'   => null,
            'camera_model'  => null,
            'lens_model'    => null,
            'iso'           => null,
            'exposure_time' => null,
            'f_number'      => null,
            'focal_length'  => null,
            'flash'         => null,
            'white_balance' => null,
            'orientation'   => null,
            'gps_latitude'  => null,
            'gps_longitude' => null,
            'gps_altitude'  => null,
            'raw'           => [],
        ];
    }

    private static function fromNativeExif(string $path): ?array
    {
        if (! function_exists('exif_read_data')) {
            return null;
        }

        // Suppressed: exif_read_data emits warnings for images with no EXIF
        // segment at all, which is normal for PNG and WebP.
        $exif = @exif_read_data($path, null, true);

        if ($exif === false) {
            return null;
        }

        $ifd0 = $exif['IFD0'] ?? [];
        $sub  = $exif['EXIF'] ?? [];
        $gps  = $exif['GPS'] ?? [];

        $result = [
            'camera_make'   => self::clean($ifd0['Make'] ?? null, 64),
            'camera_model'  => self::clean($ifd0['Model'] ?? null, 96),
            'lens_model'    => self::clean($sub['UndefinedTag:0xA434'] ?? ($sub['LensModel'] ?? null), 128),
            'orientation'   => isset($ifd0['Orientation']) ? (int) $ifd0['Orientation'] : null,
            'iso'           => self::firstInt($sub['ISOSpeedRatings'] ?? ($sub['PhotographicSensitivity'] ?? null)),
            'exposure_time' => self::clean($sub['ExposureTime'] ?? null, 24),
            'f_number'      => self::rationalToFloat($sub['FNumber'] ?? null),
            'focal_length'  => self::rationalToFloat($sub['FocalLength'] ?? null),
            'flash'         => isset($sub['Flash']) ? self::describeFlash((int) $sub['Flash']) : null,
            'white_balance' => isset($sub['WhiteBalance'])
                ? ((int) $sub['WhiteBalance'] === 0 ? 'Auto' : 'Manual')
                : null,
            'taken_at'      => self::parseDate(
                $sub['DateTimeOriginal'] ?? ($sub['DateTimeDigitized'] ?? ($ifd0['DateTime'] ?? null))
            ),
            'raw'           => self::flatten($exif),
        ];

        if ($gps !== []) {
            $result['gps_latitude']  = self::gpsToDecimal($gps['GPSLatitude'] ?? null, $gps['GPSLatitudeRef'] ?? null);
            $result['gps_longitude'] = self::gpsToDecimal($gps['GPSLongitude'] ?? null, $gps['GPSLongitudeRef'] ?? null);
            $result['gps_altitude']  = self::altitude($gps);
        }

        return $result;
    }

    /**
     * ImageMagick prints EXIF as `exif:Tag=value` lines, which covers HEIC and
     * RAW files that ext-exif cannot open at all.
     */
    private static function fromMagick(string $path): array
    {
        $output = ProcessRunner::run([
            ProcessRunner::binary('magick'),
            'identify',
            '-format', '%[EXIF:*]',
            $path . '[0]',
        ], 60);

        if ($output['code'] !== 0 || trim($output['stdout']) === '') {
            return [];
        }

        $tags = [];

        foreach (preg_split('/\r?\n/', $output['stdout']) ?: [] as $line) {
            if (! str_contains($line, '=')) {
                continue;
            }

            [$name, $value] = explode('=', $line, 2);
            $name           = str_ireplace('exif:', '', trim($name));

            if ($name !== '') {
                $tags[$name] = trim($value);
            }
        }

        if ($tags === []) {
            return [];
        }

        $latitude  = self::gpsStringToDecimal($tags['GPSLatitude'] ?? null, $tags['GPSLatitudeRef'] ?? null);
        $longitude = self::gpsStringToDecimal($tags['GPSLongitude'] ?? null, $tags['GPSLongitudeRef'] ?? null);

        return [
            'camera_make'   => self::clean($tags['Make'] ?? null, 64),
            'camera_model'  => self::clean($tags['Model'] ?? null, 96),
            'lens_model'    => self::clean($tags['LensModel'] ?? null, 128),
            'orientation'   => isset($tags['Orientation']) ? (int) $tags['Orientation'] : null,
            'iso'           => self::firstInt($tags['ISOSpeedRatings'] ?? ($tags['PhotographicSensitivity'] ?? null)),
            'exposure_time' => self::clean($tags['ExposureTime'] ?? null, 24),
            'f_number'      => self::rationalToFloat($tags['FNumber'] ?? null),
            'focal_length'  => self::rationalToFloat($tags['FocalLength'] ?? null),
            'flash'         => isset($tags['Flash']) ? self::describeFlash((int) $tags['Flash']) : null,
            'taken_at'      => self::parseDate($tags['DateTimeOriginal'] ?? ($tags['DateTime'] ?? null)),
            'gps_latitude'  => $latitude,
            'gps_longitude' => $longitude,
            'gps_altitude'  => self::rationalToFloat($tags['GPSAltitude'] ?? null),
            'raw'           => $tags,
        ];
    }

    private static function clean(mixed $value, int $maxLength): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        // Camera firmware routinely pads strings with NULs and trailing spaces.
        $string = trim(str_replace("\0", '', (string) $value));

        if ($string === '' || strtolower($string) === 'unknown') {
            return null;
        }

        $string = preg_replace('/[^\P{C}]+/u', '', $string) ?? $string;

        return mb_substr(trim($string), 0, $maxLength) ?: null;
    }

    private static function firstInt(mixed $value): ?int
    {
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }

        if ($value === null || ! is_numeric($value)) {
            return null;
        }

        $int = (int) $value;

        return $int > 0 ? $int : null;
    }

    /** EXIF rationals arrive as "num/den" strings. */
    private static function rationalToFloat(mixed $value): ?float
    {
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }

        if ($value === null) {
            return null;
        }

        if (is_numeric($value)) {
            return round((float) $value, 2);
        }

        if (is_string($value) && preg_match('#^\s*(-?\d+(?:\.\d+)?)\s*/\s*(-?\d+(?:\.\d+)?)\s*$#', $value, $m) === 1) {
            $denominator = (float) $m[2];

            if ($denominator === 0.0) {
                return null;
            }

            return round((float) $m[1] / $denominator, 2);
        }

        return null;
    }

    private static function parseDate(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $value = trim(str_replace("\0", '', $value));

        // EXIF uses 'Y:m:d H:i:s', which strtotime cannot parse.
        if (preg_match('/^(\d{4}):(\d{2}):(\d{2})[ T](\d{2}):(\d{2}):(\d{2})/', $value, $m) === 1) {
            [$year, $month, $day, $hour, $minute, $second] = array_map('intval', array_slice($m, 1));

            if (! checkdate($month, $day, $year) || $year < 1900) {
                return null;
            }

            return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? null : gmdate('Y-m-d H:i:s', $timestamp);
    }

    /** @param mixed $coordinate array of three EXIF rationals */
    private static function gpsToDecimal(mixed $coordinate, mixed $reference): ?float
    {
        if (! is_array($coordinate) || count($coordinate) < 3) {
            return null;
        }

        $degrees = self::rationalToFloat($coordinate[0]);
        $minutes = self::rationalToFloat($coordinate[1]);
        $seconds = self::rationalToFloat($coordinate[2]);

        if ($degrees === null || $minutes === null || $seconds === null) {
            return null;
        }

        $decimal = $degrees + ($minutes / 60) + ($seconds / 3600);

        if (is_string($reference) && in_array(strtoupper(trim($reference)), ['S', 'W'], true)) {
            $decimal = -$decimal;
        }

        return abs($decimal) > 180 ? null : round($decimal, 7);
    }

    /** ImageMagick emits GPS as "12/1, 34/1, 5678/100". */
    private static function gpsStringToDecimal(mixed $value, mixed $reference): ?float
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $parts = array_map('trim', explode(',', $value));

        if (count($parts) < 3) {
            return null;
        }

        return self::gpsToDecimal($parts, $reference);
    }

    private static function altitude(array $gps): ?float
    {
        $altitude = self::rationalToFloat($gps['GPSAltitude'] ?? null);

        if ($altitude === null) {
            return null;
        }

        // Ref 1 means below sea level.
        if ((int) ($gps['GPSAltitudeRef'] ?? 0) === 1) {
            $altitude = -$altitude;
        }

        return $altitude;
    }

    private static function describeFlash(int $flash): string
    {
        if (($flash & 0x01) === 0) {
            return 'No flash';
        }

        return ($flash & 0x18) === 0x18 ? 'Auto flash' : 'Flash fired';
    }

    /** Collapse the nested exif_read_data sections into scalar key => value. */
    private static function flatten(array $exif, string $prefix = ''): array
    {
        $flat = [];

        foreach ($exif as $key => $value) {
            if (is_array($value)) {
                // Sections nest one level; deeper arrays are rational tuples.
                if ($prefix === '' && ! array_is_list($value)) {
                    $flat += self::flatten($value, (string) $key . '.');
                }

                continue;
            }

            if (! is_scalar($value)) {
                continue;
            }

            $clean = self::clean($value, 255);

            if ($clean !== null && ! str_contains(strtolower((string) $key), 'thumbnail')) {
                $flat[$prefix . $key] = $clean;
            }
        }

        return $flat;
    }
}
