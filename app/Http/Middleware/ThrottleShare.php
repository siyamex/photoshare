<?php

declare(strict_types=1);

namespace App\Http\Middleware;

final class ThrottleShare extends RateLimitMiddleware
{
    protected function limitName(): string
    {
        return 'share';
    }
}
