<?php

declare(strict_types=1);

namespace App\Http\Middleware;

final class ThrottleApi extends RateLimitMiddleware
{
    protected function limitName(): string
    {
        return 'api';
    }
}
