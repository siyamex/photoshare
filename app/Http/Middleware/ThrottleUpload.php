<?php

declare(strict_types=1);

namespace App\Http\Middleware;

final class ThrottleUpload extends RateLimitMiddleware
{
    protected function limitName(): string
    {
        return 'upload';
    }
}
