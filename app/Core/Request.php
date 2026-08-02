<?php

declare(strict_types=1);

namespace App\Core;

final class Request
{
    private array $attributes = [];

    private ?array $jsonCache = null;

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array $body,
        public readonly array $files,
        public readonly array $headers,
        public readonly array $cookies,
        public readonly string $ip,
        public readonly string $userAgent,
    ) {
    }

    public static function capture(): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        // Allow method override for HTML forms that can only POST.
        $override = $_POST['_method'] ?? ($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ?? null);
        if ($method === 'POST' && is_string($override) && $override !== '') {
            $candidate = strtoupper($override);
            if (in_array($candidate, ['PUT', 'PATCH', 'DELETE'], true)) {
                $method = $candidate;
            }
        }

        return new self(
            method: $method,
            path: self::resolvePath(),
            query: $_GET,
            body: $_POST,
            files: $_FILES,
            headers: self::normaliseHeaders(),
            cookies: $_COOKIE,
            ip: self::resolveIp(),
            userAgent: substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 512),
        );
    }

    /**
     * Route path with the deployment prefix removed.
     *
     * XAMPP serves this project from a subdirectory, so REQUEST_URI looks like
     * /photoshare/public/login while routes are registered as /login. The
     * prefix is derived from SCRIPT_NAME rather than hardcoded, so the same
     * code works unchanged when a vhost points DocumentRoot straight at
     * public/ (where the prefix is empty).
     */
    private static function resolvePath(): string
    {
        $uri  = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');

        $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        $basePath   = rtrim(dirname($scriptName), '/');

        if ($basePath !== '' && $basePath !== '.' && str_starts_with($path, $basePath)) {
            $path = substr($path, strlen($basePath));
        }

        // Supports PATH_INFO style requests: /index.php/photos
        if (str_starts_with($path, '/index.php')) {
            $path = substr($path, strlen('/index.php'));
        }

        $path = '/' . trim($path, '/');

        return $path === '//' ? '/' : $path;
    }

    /** @return array<string,string> lower-cased header name => value */
    private static function normaliseHeaders(): array
    {
        $headers = [];

        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name           = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = (string) $value;
            }
        }

        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $server => $name) {
            if (isset($_SERVER[$server])) {
                $headers[$name] = (string) $_SERVER[$server];
            }
        }

        return $headers;
    }

    /**
     * Trusted-proxy aware client IP. We only honour X-Forwarded-For when the
     * immediate peer is a configured trusted proxy, otherwise a client can
     * spoof its own address and defeat rate limiting.
     */
    private static function resolveIp(): string
    {
        $remote  = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        $trusted = Config::get('app.trusted_proxies', []);

        if ($trusted !== [] && in_array($remote, (array) $trusted, true)) {
            $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
            foreach (explode(',', (string) $forwarded) as $candidate) {
                $candidate = trim($candidate);
                if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                    return $candidate;
                }
            }
        }

        return $remote;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function bearerToken(): ?string
    {
        $header = $this->header('authorization', '');

        if ($header !== null && preg_match('/^Bearer\s+(.+)$/i', trim($header), $matches) === 1) {
            return trim($matches[1]);
        }

        return null;
    }

    public function isJson(): bool
    {
        return str_contains(strtolower($this->header('content-type', '') ?? ''), 'application/json');
    }

    /** Parsed JSON body, cached. Returns [] for non-JSON or malformed payloads. */
    public function json(): array
    {
        if ($this->jsonCache !== null) {
            return $this->jsonCache;
        }

        if (! $this->isJson()) {
            return $this->jsonCache = [];
        }

        $raw     = file_get_contents('php://input') ?: '';
        $decoded = json_decode($raw, true);

        return $this->jsonCache = is_array($decoded) ? $decoded : [];
    }

    /** Merged input: JSON body, then form body, then query string. */
    public function all(): array
    {
        return array_merge($this->query, $this->body, $this->json());
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->all()[$key] ?? $default;
    }

    public function string(string $key, string $default = ''): string
    {
        $value = $this->input($key, $default);

        return is_scalar($value) ? trim((string) $value) : $default;
    }

    public function int(string $key, int $default = 0): int
    {
        $value = $this->input($key);

        return is_numeric($value) ? (int) $value : $default;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->input($key);

        if ($value === null) {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->all());
    }

    public function wantsJson(): bool
    {
        return $this->isJson()
            || str_starts_with($this->path, '/api/')
            || str_contains(strtolower($this->header('accept', '') ?? ''), 'application/json');
    }

    public function setAttribute(string $key, mixed $value): void
    {
        $this->attributes[$key] = $value;
    }

    public function attribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    /** The authenticated user row, set by AuthMiddleware. */
    public function user(): ?array
    {
        $user = $this->attribute('user');

        return is_array($user) ? $user : null;
    }

    public function userId(): ?int
    {
        $user = $this->user();

        return $user === null ? null : (int) $user['id'];
    }
}
