<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

class HttpException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        string $message = '',
        public readonly array $errors = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message !== '' ? $message : self::defaultMessage($status), $status);
    }

    public static function badRequest(string $message = '', array $errors = []): self
    {
        return new self(400, $message, $errors);
    }

    public static function unauthorized(string $message = ''): self
    {
        return new self(401, $message);
    }

    public static function forbidden(string $message = ''): self
    {
        return new self(403, $message);
    }

    public static function notFound(string $message = ''): self
    {
        return new self(404, $message);
    }

    public static function conflict(string $message = ''): self
    {
        return new self(409, $message);
    }

    public static function payloadTooLarge(string $message = ''): self
    {
        return new self(413, $message);
    }

    public static function unprocessable(string $message = '', array $errors = []): self
    {
        return new self(422, $message, $errors);
    }

    public static function tooManyRequests(string $message = '', int $retryAfter = 60): self
    {
        return new self(429, $message, [], ['Retry-After' => (string) $retryAfter]);
    }

    private static function defaultMessage(int $status): string
    {
        return match ($status) {
            400     => 'Bad request.',
            401     => 'Authentication required.',
            403     => 'You do not have permission to perform this action.',
            404     => 'Resource not found.',
            405     => 'Method not allowed.',
            409     => 'Conflict.',
            413     => 'Payload too large.',
            422     => 'The given data was invalid.',
            429     => 'Too many requests.',
            default => 'Server error.',
        };
    }
}
