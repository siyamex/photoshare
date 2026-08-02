<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use RuntimeException;

/**
 * DigitalOcean Spaces via the S3 API.
 *
 * Spaces differs from real S3 in two ways that matter here: it requires
 * path-style addressing off (virtual-hosted works), and it ignores most
 * S3 features beyond the core object operations.
 */
final class SpacesStorage implements Storage
{
    private readonly S3Client $client;

    private readonly string $bucket;

    public function __construct()
    {
        $config = (array) Config::get('storage.spaces', []);

        foreach (['key', 'secret', 'bucket', 'endpoint', 'region'] as $required) {
            if ((string) ($config[$required] ?? '') === '') {
                throw new RuntimeException(
                    "DigitalOcean Spaces is not configured: DO_SPACES_" . strtoupper($required) . ' is empty.'
                );
            }
        }

        $this->bucket = (string) $config['bucket'];

        $this->client = new S3Client([
            'version'                 => 'latest',
            'region'                  => (string) $config['region'],
            'endpoint'                => (string) $config['endpoint'],
            'use_path_style_endpoint' => false,
            'credentials'             => [
                'key'    => (string) $config['key'],
                'secret' => (string) $config['secret'],
            ],
            'http'                    => ['timeout' => 120, 'connect_timeout' => 10],
            'retries'                 => 3,
        ]);
    }

    public function put(string $key, string $contents, string $mime, bool $public = false): void
    {
        $this->call(fn (): mixed => $this->client->putObject([
            'Bucket'       => $this->bucket,
            'Key'          => $this->normalise($key),
            'Body'         => $contents,
            'ContentType'  => $mime,
            'ACL'          => $public ? 'public-read' : 'private',
            'CacheControl' => $public ? 'public, max-age=31536000, immutable' : 'private, no-store',
        ]), "put {$key}");
    }

    public function putFile(string $key, string $localPath, string $mime, bool $public = false): void
    {
        if (! is_file($localPath)) {
            throw new RuntimeException("Source file missing: {$localPath}");
        }

        $handle = fopen($localPath, 'rb');

        if ($handle === false) {
            throw new RuntimeException("Cannot open {$localPath}");
        }

        try {
            // ObjectUploader switches to multipart automatically for large
            // originals, which is what makes 2 GB RAW files viable.
            $uploader = new \Aws\S3\ObjectUploader(
                $this->client,
                $this->bucket,
                $this->normalise($key),
                $handle,
                $public ? 'public-read' : 'private',
                [
                    'params' => [
                        'ContentType'  => $mime,
                        'CacheControl' => $public ? 'public, max-age=31536000, immutable' : 'private, no-store',
                    ],
                ],
            );

            $this->call(static fn (): mixed => $uploader->upload(), "putFile {$key}");
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    public function getToFile(string $key, string $localPath): bool
    {
        $directory = dirname($localPath);

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Cannot create directory: {$directory}");
        }

        try {
            $this->client->getObject([
                'Bucket' => $this->bucket,
                'Key'    => $this->normalise($key),
                'SaveAs' => $localPath,
            ]);

            return true;
        } catch (AwsException $e) {
            if (in_array($e->getAwsErrorCode(), ['NoSuchKey', 'NotFound'], true)) {
                return false;
            }

            throw new RuntimeException("Spaces getToFile {$key} failed: " . $e->getAwsErrorMessage(), 0, $e);
        }
    }

    public function get(string $key): ?string
    {
        try {
            $result = $this->client->getObject([
                'Bucket' => $this->bucket,
                'Key'    => $this->normalise($key),
            ]);

            return (string) $result['Body'];
        } catch (AwsException $e) {
            if (in_array($e->getAwsErrorCode(), ['NoSuchKey', 'NotFound'], true)) {
                return null;
            }

            throw new RuntimeException("Spaces get {$key} failed: " . $e->getAwsErrorMessage(), 0, $e);
        }
    }

    public function exists(string $key): bool
    {
        return $this->client->doesObjectExistV2($this->bucket, $this->normalise($key));
    }

    public function delete(string $key): void
    {
        $this->call(fn (): mixed => $this->client->deleteObject([
            'Bucket' => $this->bucket,
            'Key'    => $this->normalise($key),
        ]), "delete {$key}");
    }

    public function deletePrefix(string $prefix): int
    {
        $deleted   = 0;
        $paginator = $this->client->getPaginator('ListObjectsV2', [
            'Bucket' => $this->bucket,
            'Prefix' => $this->normalise($prefix),
        ]);

        foreach ($paginator as $page) {
            $objects = [];

            foreach ($page['Contents'] ?? [] as $object) {
                $objects[] = ['Key' => $object['Key']];
            }

            if ($objects === []) {
                continue;
            }

            // deleteObjects caps at 1000 keys per call, which matches the
            // paginator's default page size.
            $this->client->deleteObjects([
                'Bucket' => $this->bucket,
                'Delete' => ['Objects' => $objects, 'Quiet' => true],
            ]);

            $deleted += count($objects);
        }

        return $deleted;
    }

    public function size(string $key): ?int
    {
        try {
            $result = $this->client->headObject([
                'Bucket' => $this->bucket,
                'Key'    => $this->normalise($key),
            ]);

            return (int) $result['ContentLength'];
        } catch (AwsException) {
            return null;
        }
    }

    public function url(string $key): string
    {
        $cdn = (string) Config::get('storage.spaces.cdn_url', '');
        $key = $this->normalise($key);

        if ($cdn !== '') {
            return $cdn . '/' . $key;
        }

        $endpoint = rtrim((string) Config::get('storage.spaces.endpoint'), '/');
        $host     = (string) parse_url($endpoint, PHP_URL_HOST);

        return 'https://' . $this->bucket . '.' . $host . '/' . $key;
    }

    public function signedUrl(string $key, ?int $ttl = null): string
    {
        $ttl = $ttl ?? (int) Config::get('storage.signed_url_ttl', 900);

        $command = $this->client->getCommand('GetObject', [
            'Bucket' => $this->bucket,
            'Key'    => $this->normalise($key),
        ]);

        return (string) $this->client->createPresignedRequest($command, '+' . $ttl . ' seconds')->getUri();
    }

    private function normalise(string $key): string
    {
        $key = str_replace('\\', '/', ltrim($key, '/'));

        if ($key === '' || str_contains($key, '..')) {
            throw new RuntimeException("Unsafe storage key: {$key}");
        }

        return $key;
    }

    /** Wrap AWS exceptions so callers see one consistent failure type. */
    private function call(callable $operation, string $context): mixed
    {
        try {
            return $operation();
        } catch (AwsException $e) {
            throw new RuntimeException(
                "Spaces {$context} failed: " . ($e->getAwsErrorMessage() ?? $e->getMessage()),
                0,
                $e,
            );
        }
    }
}
