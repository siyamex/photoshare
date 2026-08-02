<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Audit;
use App\Core\Config;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Http\Middleware\Gate;
use App\Services\MediaTypes;
use App\Services\UploadService;
use RuntimeException;

final class UploadController
{
    private readonly UploadService $uploads;

    public function __construct()
    {
        $this->uploads = new UploadService();
    }

    /** What the client needs to know before it starts. */
    public function config(Request $request): Response
    {
        $user = $this->user($request);

        $perFile = (int) ($user['max_upload_bytes'] ?? 0);
        $perFile = $perFile > 0 ? $perFile : (int) Config::get('media.max_upload_bytes');

        return Response::json([
            'chunk_size'        => (int) Config::get('storage.chunks.max_chunk_size'),
            'max_file_bytes'    => $perFile,
            'accept'            => MediaTypes::acceptAttribute(),
            'php_upload_max'    => self::iniBytes('upload_max_filesize'),
            'php_post_max'      => self::iniBytes('post_max_size'),
        ]);
    }

    public function init(Request $request): Response
    {
        $user = $this->user($request);
        Gate::authorize((int) $user['id'], 'photo.upload');

        $data = Validator::make($request->all())->validate([
            'filename'   => 'required|string|max:255',
            'size'       => 'required|int|min:1',
            'chunk_size' => 'int|min:262144',
            'checksum'   => 'string|regex:/^[a-f0-9]{64}$/i',
            'album_id'   => 'int|min:1',
        ]);

        $result = $this->uploads->init(
            $user,
            (string) $data['filename'],
            (int) $data['size'],
            (int) ($data['chunk_size'] ?? 0),
            isset($data['checksum']) ? strtolower((string) $data['checksum']) : null,
            isset($data['album_id']) ? (int) $data['album_id'] : null,
        );

        return Response::json($result, ($result['duplicate'] ?? false) ? 200 : 201);
    }

    /**
     * Receive one chunk. Accepts either a multipart field named `chunk` or a
     * raw request body, so simple clients can just PUT bytes.
     */
    public function chunk(Request $request): Response
    {
        $user     = $this->user($request);
        $uploadId = (string) $request->attribute('uploadId', '');
        $index    = (int) $request->attribute('index', -1);

        if ($index < 0) {
            throw HttpException::unprocessable('A chunk index is required.');
        }

        $temporary = $this->receiveBody($request);

        try {
            $result = $this->uploads->storeChunk($user, $uploadId, $index, $temporary);
        } catch (\Throwable $e) {
            if (is_file($temporary)) {
                @unlink($temporary);
            }

            throw $e;
        }

        return Response::json($result);
    }

    public function status(Request $request): Response
    {
        return Response::json(
            $this->uploads->status($this->user($request), (string) $request->attribute('uploadId', ''))
        );
    }

    public function complete(Request $request): Response
    {
        $user     = $this->user($request);
        $uploadId = (string) $request->attribute('uploadId', '');

        $result = $this->uploads->complete($user, $uploadId);

        if (isset($result['photo']['id'])) {
            Audit::record(
                (int) $user['id'],
                'photo.uploaded',
                'photo',
                (int) $result['photo']['id'],
                ['filename' => $result['photo']['filename'] ?? null],
                $request,
            );
        }

        return Response::json($result, 201);
    }

    public function abort(Request $request): Response
    {
        $this->uploads->abort($this->user($request), (string) $request->attribute('uploadId', ''));

        return Response::noContent();
    }

    /**
     * Move the incoming bytes to a temp file.
     *
     * Multipart uploads arrive as a PHP temp file we can rename; raw-body
     * uploads are streamed from php://input so a 8 MB chunk never has to sit
     * in memory as a string.
     */
    private function receiveBody(Request $request): string
    {
        $directory = storage_path('tmp');

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException('Cannot create the temp directory.');
        }

        $temporary = $directory . DIRECTORY_SEPARATOR . 'chunk-' . bin2hex(random_bytes(8)) . '.part';

        $file = $request->files['chunk'] ?? null;

        if (is_array($file)) {
            $this->assertUploadOk((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE));

            if (! is_uploaded_file((string) $file['tmp_name'])) {
                throw HttpException::badRequest('Malformed upload.');
            }

            if (! move_uploaded_file((string) $file['tmp_name'], $temporary)) {
                throw new RuntimeException('Failed to move the uploaded chunk.');
            }

            return $temporary;
        }

        $input = fopen('php://input', 'rb');

        if ($input === false) {
            throw HttpException::badRequest('No chunk data was received.');
        }

        $output = fopen($temporary, 'wb');

        if ($output === false) {
            fclose($input);

            throw new RuntimeException('Cannot open the temp file for writing.');
        }

        $maxChunk = (int) Config::get('storage.chunks.max_chunk_size', 8 * 1024 * 1024);
        $written  = 0;

        try {
            while (! feof($input)) {
                $buffer = fread($input, 262144);

                if ($buffer === false || $buffer === '') {
                    break;
                }

                $written += strlen($buffer);

                // Hard stop so a client cannot stream unbounded data at us.
                if ($written > $maxChunk) {
                    throw HttpException::payloadTooLarge(
                        'Chunk exceeds the maximum chunk size of ' . UploadService::humanBytes($maxChunk) . '.'
                    );
                }

                if (fwrite($output, $buffer) === false) {
                    throw new RuntimeException('Failed writing the chunk to disk.');
                }
            }
        } catch (\Throwable $e) {
            fclose($input);
            fclose($output);
            @unlink($temporary);

            throw $e;
        }

        fclose($input);
        fclose($output);

        if ($written === 0) {
            @unlink($temporary);

            throw HttpException::badRequest('No chunk data was received.');
        }

        return $temporary;
    }

    private function assertUploadOk(int $error): void
    {
        if ($error === UPLOAD_ERR_OK) {
            return;
        }

        throw match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => HttpException::payloadTooLarge(
                'The chunk is larger than PHP will accept. Increase upload_max_filesize and post_max_size in php.ini.'
            ),
            UPLOAD_ERR_PARTIAL   => HttpException::badRequest('The chunk was only partially uploaded; please retry.'),
            UPLOAD_ERR_NO_FILE   => HttpException::badRequest('No chunk was uploaded.'),
            UPLOAD_ERR_NO_TMP_DIR => new RuntimeException('PHP has no temp directory configured.'),
            UPLOAD_ERR_CANT_WRITE => new RuntimeException('PHP could not write the upload to disk.'),
            default              => new RuntimeException("Upload failed with error code {$error}."),
        };
    }

    private function user(Request $request): array
    {
        $user = $request->user();

        if ($user === null) {
            throw HttpException::unauthorized();
        }

        return $user;
    }

    /** Convert a php.ini shorthand size such as '2M' to bytes. */
    private static function iniBytes(string $directive): int
    {
        $value = trim((string) ini_get($directive));

        if ($value === '') {
            return 0;
        }

        $unit   = strtolower(substr($value, -1));
        $number = (int) $value;

        return match ($unit) {
            'g'     => $number * 1024 ** 3,
            'm'     => $number * 1024 ** 2,
            'k'     => $number * 1024,
            default => $number,
        };
    }
}
