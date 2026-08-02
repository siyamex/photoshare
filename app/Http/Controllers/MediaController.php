<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Config;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\LocalStorage;

/**
 * Serves objects for the local storage driver behind an HMAC-signed URL.
 * On the Spaces driver this route is unused — presigned S3 URLs go straight
 * to DigitalOcean and never touch PHP.
 */
final class MediaController
{
    public function show(Request $request): Response
    {
        if ((string) Config::get('storage.driver') !== 'local') {
            throw HttpException::notFound();
        }

        $key       = $request->string('key');
        $expires   = $request->int('expires');
        $signature = $request->string('signature');

        if ($key === '' || $expires === 0 || $signature === '') {
            throw HttpException::badRequest('Missing signed URL parameters.');
        }

        if (! LocalStorage::verifySignature($key, $expires, $signature)) {
            throw HttpException::forbidden('This link is invalid or has expired.');
        }

        $storage = new LocalStorage();
        $path    = $storage->absolutePath($key);

        if (! is_file($path)) {
            throw HttpException::notFound('Object not found.');
        }

        // Force a download rather than inline rendering: originals are
        // untrusted bytes and must never be interpreted by the browser.
        $filename = basename($key);

        $this->stream($path, $filename);

        // stream() exits; this keeps the return type honest.
        return Response::noContent();
    }

    /**
     * Send the file with Range support so video seeking works, using
     * chunked reads to keep memory flat regardless of file size.
     */
    private function stream(string $path, string $filename): void
    {
        $size   = (int) filesize($path);
        $start  = 0;
        $end    = $size - 1;
        $status = 200;

        $range = $_SERVER['HTTP_RANGE'] ?? '';

        if (is_string($range) && preg_match('/^bytes=(\d*)-(\d*)$/', $range, $m) === 1) {
            $requestedStart = $m[1] === '' ? null : (int) $m[1];
            $requestedEnd   = $m[2] === '' ? null : (int) $m[2];

            if ($requestedStart === null && $requestedEnd !== null) {
                // Suffix range: the last N bytes.
                $start = max(0, $size - $requestedEnd);
            } else {
                $start = $requestedStart ?? 0;
                $end   = $requestedEnd ?? ($size - 1);
            }

            if ($start > $end || $start >= $size) {
                header('HTTP/1.1 416 Range Not Satisfiable');
                header('Content-Range: bytes */' . $size);
                exit;
            }

            $end    = min($end, $size - 1);
            $status = 206;
        }

        $length = $end - $start + 1;

        http_response_code($status);
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', $filename) . '"');
        header('Content-Length: ' . $length);
        header('Accept-Ranges: bytes');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=0, no-store');

        if ($status === 206) {
            header(sprintf('Content-Range: bytes %d-%d/%d', $start, $end, $size));
        }

        // Discard any buffered view output so the binary body is not corrupted.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new \RuntimeException('Cannot open the object for reading.');
        }

        fseek($handle, $start);

        $remaining = $length;

        while ($remaining > 0 && ! feof($handle)) {
            $buffer = fread($handle, (int) min(262144, $remaining));

            if ($buffer === false || $buffer === '') {
                break;
            }

            echo $buffer;
            $remaining -= strlen($buffer);

            flush();

            // Stop burning CPU if the client hung up mid-download.
            if (connection_aborted() === 1) {
                break;
            }
        }

        fclose($handle);
        exit;
    }
}
