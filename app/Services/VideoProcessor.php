<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use RuntimeException;

/**
 * Video probing, poster frames and H.264 previews via ffmpeg/ffprobe.
 */
final class VideoProcessor
{
    /**
     * @return array{width:int,height:int,duration:float,rotation:int,codec:string,created_at:?string}
     */
    public static function probe(string $path): array
    {
        $output = ProcessRunner::mustRun([
            ProcessRunner::binary('ffprobe'),
            '-v', 'error',
            '-select_streams', 'v:0',
            '-show_entries', 'stream=width,height,duration,codec_name:stream_side_data=rotation:stream_tags=rotate:format=duration,tags',
            '-of', 'json',
            $path,
        ], 60);

        $probe = json_decode($output, true);

        if (! is_array($probe)) {
            throw new RuntimeException('ffprobe returned unreadable output.');
        }

        $stream = $probe['streams'][0] ?? [];
        $format = $probe['format'] ?? [];

        $width  = (int) ($stream['width'] ?? 0);
        $height = (int) ($stream['height'] ?? 0);

        if ($width <= 0 || $height <= 0) {
            throw new RuntimeException('The file has no decodable video stream.');
        }

        $duration = (float) ($stream['duration'] ?? ($format['duration'] ?? 0));
        $maximum  = (int) Config::get('media.video.max_duration', 3600);

        if ($duration > $maximum) {
            throw new RuntimeException(sprintf(
                'Video is %d seconds long, above the %d second limit.',
                (int) $duration,
                $maximum,
            ));
        }

        $rotation = self::rotation($stream);

        // A 90/270 degree rotation means the display dimensions are swapped
        // relative to the coded ones.
        if (in_array(abs($rotation), [90, 270], true)) {
            [$width, $height] = [$height, $width];
        }

        return [
            'width'      => $width,
            'height'     => $height,
            'duration'   => round($duration, 3),
            'rotation'   => $rotation,
            'codec'      => (string) ($stream['codec_name'] ?? 'unknown'),
            'created_at' => self::creationTime($format['tags'] ?? []),
        ];
    }

    /**
     * Extract a poster frame as a JPEG. Falls back to the first frame if the
     * requested offset is past the end of a very short clip.
     */
    public static function poster(string $path, string $outputPath, float $duration): string
    {
        $offset = (string) Config::get('media.video.poster_at', '00:00:01');

        if ($duration > 0 && $duration < 2.0) {
            $offset = '00:00:00';
        }

        $command = [
            ProcessRunner::binary('ffmpeg'),
            '-hide_banner',
            '-loglevel', 'error',
            // -ss before -i seeks by keyframe, which is fast on large files.
            '-ss', $offset,
            '-i', $path,
            '-frames:v', '1',
            // Apply the container rotation matrix to the extracted frame.
            '-vf', 'scale=trunc(iw/2)*2:trunc(ih/2)*2',
            '-q:v', '2',
            '-y',
            $outputPath,
        ];

        ProcessRunner::mustRun($command);

        if (! is_file($outputPath) || filesize($outputPath) === 0) {
            throw new RuntimeException('ffmpeg could not extract a poster frame.');
        }

        return $outputPath;
    }

    /**
     * Web-playable H.264/AAC preview, height-capped and faststart-muxed so it
     * begins playing before the whole file arrives.
     */
    public static function preview(string $path, string $outputPath): array
    {
        $height = (int) Config::get('media.video.preview_height', 720);
        $crf    = (int) Config::get('media.video.preview_crf', 26);

        ProcessRunner::mustRun([
            ProcessRunner::binary('ffmpeg'),
            '-hide_banner',
            '-loglevel', 'error',
            '-i', $path,
            // -2 keeps the width even and preserves the aspect ratio; the
            // min() guard prevents upscaling a portrait phone clip.
            '-vf', "scale=-2:'min({$height},ih)'",
            '-c:v', 'libx264',
            '-preset', 'veryfast',
            '-crf', (string) $crf,
            '-pix_fmt', 'yuv420p',
            '-c:a', 'aac',
            '-b:a', '128k',
            '-movflags', '+faststart',
            '-y',
            $outputPath,
        ], (int) Config::get('media.process_timeout', 300) * 4);

        if (! is_file($outputPath) || filesize($outputPath) === 0) {
            throw new RuntimeException('ffmpeg produced no preview output.');
        }

        $probe = self::probe($outputPath);

        return [
            'path'   => $outputPath,
            'width'  => $probe['width'],
            'height' => $probe['height'],
            'size'   => (int) filesize($outputPath),
        ];
    }

    /** Rotation can live in side data or a legacy stream tag. */
    private static function rotation(array $stream): int
    {
        foreach ($stream['side_data_list'] ?? [] as $sideData) {
            if (isset($sideData['rotation'])) {
                return (int) $sideData['rotation'];
            }
        }

        $tag = $stream['tags']['rotate'] ?? null;

        return $tag === null ? 0 : (int) $tag;
    }

    private static function creationTime(array $tags): ?string
    {
        $value = $tags['creation_time'] ?? null;

        if (! is_string($value) || $value === '') {
            return null;
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? null : gmdate('Y-m-d H:i:s', $timestamp);
    }
}
