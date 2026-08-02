<?php

declare(strict_types=1);

return [
    /*
     * Absolute binary paths. These are deliberately NOT resolved from PATH:
     * on Windows, `convert` resolves to C:\Windows\system32\convert.exe (the
     * NTFS filesystem converter), which would be catastrophic to invoke.
     * Always point at ImageMagick's `magick` driver explicitly.
     */
    'bin' => [
        'magick'  => (string) env('MAGICK_BIN', 'C:\\Program Files\\ImageMagick-7.1.2-Q16-HDRI\\magick.exe'),
        'ffmpeg'  => (string) env('FFMPEG_BIN', 'ffmpeg'),
        'ffprobe' => (string) env('FFPROBE_BIN', 'ffprobe'),
    ],

    // Wall-clock ceiling per external process, in seconds.
    'process_timeout' => (int) env('MEDIA_PROCESS_TIMEOUT', 300),

    // Guard against decompression bombs: refuse images above this pixel count.
    'max_megapixels' => (int) env('MEDIA_MAX_MEGAPIXELS', 400),

    // ImageMagick resource ceilings, passed as -limit flags.
    'limits' => [
        'memory' => env('MAGICK_MEMORY_LIMIT', '512MiB'),
        'map'    => env('MAGICK_MAP_LIMIT', '1GiB'),
        'disk'   => env('MAGICK_DISK_LIMIT', '4GiB'),
        'thread' => (int) env('MAGICK_THREAD_LIMIT', 2),
    ],

    /*
     * Derivative ladder. `width` is the long-edge bound — portrait images are
     * bounded by height instead, so nothing is ever upscaled or cropped except
     * the square thumbnail.
     */
    'derivatives' => [
        ['name' => 'thumb',  'width' => 400,  'formats' => ['webp', 'jpeg'], 'square' => true,  'quality' => 76],
        /*
         * `always` forces this size even when the source is smaller than the
         * target (the resize only ever shrinks, so it becomes a same-size
         * copy). Without it a small photo ends up with nothing but the square
         * `thumb` crop, and the grid — whose tiles match the photo's real
         * aspect — has no choice but to crop that square a second time, which
         * looks like the picture has been zoomed in.
         */
        ['name' => 'small',  'width' => 800,  'formats' => ['webp', 'jpeg'], 'square' => false, 'quality' => 80, 'always' => true],
        ['name' => 'medium', 'width' => 1600, 'formats' => ['webp', 'jpeg'], 'square' => false, 'quality' => 82],
        // AVIF encodes ~10x slower than WebP, so it is reserved for the size
        // that dominates bandwidth in the lightbox.
        ['name' => 'large',  'width' => 2560, 'formats' => ['avif', 'webp'],  'square' => false, 'quality' => 50],
    ],

    'video' => [
        // Poster frame offset, and the ladder for transcoded previews.
        'poster_at'      => env('VIDEO_POSTER_AT', '00:00:01'),
        'preview_height' => (int) env('VIDEO_PREVIEW_HEIGHT', 720),
        'preview_crf'    => (int) env('VIDEO_PREVIEW_CRF', 26),
        'max_duration'   => (int) env('VIDEO_MAX_DURATION', 3600),
    ],

    /*
     * Accepted uploads. `decoder` selects the processing path:
     *   image  - ImageMagick reads it directly
     *   raw    - ImageMagick via libraw (slow; needs the delegate)
     *   video  - ffmpeg
     * The MIME list is what we accept from the client, but the real decision is
     * made server-side from magic bytes in MediaTypes::sniff().
     */
    'formats' => [
        'jpeg' => ['ext' => ['jpg', 'jpeg', 'jpe'], 'mime' => ['image/jpeg'],       'decoder' => 'image'],
        'png'  => ['ext' => ['png'],                'mime' => ['image/png'],        'decoder' => 'image'],
        'gif'  => ['ext' => ['gif'],                'mime' => ['image/gif'],        'decoder' => 'image'],
        'webp' => ['ext' => ['webp'],               'mime' => ['image/webp'],       'decoder' => 'image'],
        'avif' => ['ext' => ['avif'],               'mime' => ['image/avif'],       'decoder' => 'image'],
        'heic' => ['ext' => ['heic', 'heif'],       'mime' => ['image/heic', 'image/heif'], 'decoder' => 'image'],
        'tiff' => ['ext' => ['tif', 'tiff'],        'mime' => ['image/tiff'],       'decoder' => 'image'],
        'jxl'  => ['ext' => ['jxl'],                'mime' => ['image/jxl'],        'decoder' => 'image'],
        'dng'  => ['ext' => ['dng'],                'mime' => ['image/x-adobe-dng'], 'decoder' => 'raw'],
        'cr2'  => ['ext' => ['cr2'],                'mime' => ['image/x-canon-cr2'], 'decoder' => 'raw'],
        'cr3'  => ['ext' => ['cr3'],                'mime' => ['image/x-canon-cr3'], 'decoder' => 'raw'],
        'nef'  => ['ext' => ['nef'],                'mime' => ['image/x-nikon-nef'], 'decoder' => 'raw'],
        'arw'  => ['ext' => ['arw'],                'mime' => ['image/x-sony-arw'],  'decoder' => 'raw'],
        'orf'  => ['ext' => ['orf'],                'mime' => ['image/x-olympus-orf'], 'decoder' => 'raw'],
        'rw2'  => ['ext' => ['rw2'],                'mime' => ['image/x-panasonic-rw2'], 'decoder' => 'raw'],
        'mp4'  => ['ext' => ['mp4', 'm4v'],         'mime' => ['video/mp4'],        'decoder' => 'video'],
        'mov'  => ['ext' => ['mov'],                'mime' => ['video/quicktime'],  'decoder' => 'video'],
    ],

    'max_upload_bytes' => (int) env('MAX_UPLOAD_BYTES', 2 * 1024 ** 3),
];
