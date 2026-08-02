<?php

declare(strict_types=1);

namespace App\Core;

final class Response
{
    private array $headers = [];

    private string $body = '';

    private int $status = 200;

    /** @var list<string> */
    private array $cookies = [];

    public static function make(string $body = '', int $status = 200, array $headers = []): self
    {
        $response         = new self();
        $response->body   = $body;
        $response->status = $status;

        foreach ($headers as $name => $value) {
            $response->header($name, $value);
        }

        return $response;
    }

    public static function json(mixed $data, int $status = 200, array $headers = []): self
    {
        $encoded = json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        return self::make($encoded === false ? '{}' : $encoded, $status, $headers)
            ->header('Content-Type', 'application/json; charset=utf-8');
    }

    public static function noContent(): self
    {
        return self::make('', 204);
    }

    public static function html(string $html, int $status = 200): self
    {
        return self::make($html, $status)->header('Content-Type', 'text/html; charset=utf-8');
    }

    public static function view(string $template, array $data = [], int $status = 200): self
    {
        return self::html(View::render($template, $data), $status);
    }

    public static function redirect(string $to, int $status = 302): self
    {
        return self::make('', $status)->header('Location', $to);
    }

    public function header(string $name, string $value): self
    {
        $this->headers[$name] = $value;

        return $this;
    }

    public function status(int $status): self
    {
        $this->status = $status;

        return $this;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    /** @return array<string,string> */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function cookie(
        string $name,
        string $value,
        int $maxAge = 0,
        bool $httpOnly = true,
        string $sameSite = 'Lax',
    ): self {
        $parts = [
            rawurlencode($name) . '=' . rawurlencode($value),
            'Path=/',
            'SameSite=' . $sameSite,
        ];

        if ($maxAge > 0) {
            $parts[] = 'Max-Age=' . $maxAge;
            $parts[] = 'Expires=' . gmdate('D, d M Y H:i:s T', time() + $maxAge);
        }

        if ($httpOnly) {
            $parts[] = 'HttpOnly';
        }

        if (Config::get('app.secure_cookies', true)) {
            $parts[] = 'Secure';
        }

        $this->cookies[] = implode('; ', $parts);

        return $this;
    }

    public function forgetCookie(string $name): self
    {
        $this->cookies[] = rawurlencode($name) . '=; Path=/; Max-Age=0; HttpOnly; SameSite=Lax';

        return $this;
    }

    public function send(): void
    {
        if (! headers_sent()) {
            http_response_code($this->status);

            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value, true);
            }

            foreach ($this->cookies as $cookie) {
                header('Set-Cookie: ' . $cookie, false);
            }
        }

        if ($this->status !== 204) {
            echo $this->body;
        }
    }
}
