<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;

/**
 * Fixed-window limiter backed by the rate_limits table.
 *
 * The counter is incremented with an atomic upsert so concurrent requests
 * cannot both read the same pre-increment value and slip past the ceiling.
 * When Redis lands, only bucketHit() needs to change.
 */
abstract class RateLimitMiddleware implements Middleware
{
    abstract protected function limitName(): string;

    public function handle(Request $request, callable $next): Response
    {
        $name   = $this->limitName();
        $limit  = (array) Config::get('app.rate_limits.' . $name, ['max' => 60, 'window' => 60]);
        $max    = (int) ($limit['max'] ?? 60);
        $window = (int) ($limit['window'] ?? 60);

        // Authenticated callers are limited per-account, guests per-IP.
        $identity = $request->userId() !== null ? 'u' . $request->userId() : 'ip' . $request->ip;
        $bucket   = $name . ':' . $identity . ':' . intdiv(time(), $window);

        [$hits, $expiresAt] = $this->bucketHit($bucket, $window);

        $remaining = max(0, $max - $hits);

        if ($hits > $max) {
            $retryAfter = max(1, $expiresAt - time());

            throw HttpException::tooManyRequests(
                'Too many requests. Please slow down and try again shortly.',
                $retryAfter,
            );
        }

        $response = $next($request);

        return $response
            ->header('X-RateLimit-Limit', (string) $max)
            ->header('X-RateLimit-Remaining', (string) $remaining);
    }

    /** @return array{0:int,1:int} hits so far, and the window's expiry timestamp */
    private function bucketHit(string $bucket, int $window): array
    {
        $db      = Database::instance();
        $expires = (intdiv(time(), $window) + 1) * $window;

        $db->statement(
            'INSERT INTO rate_limits (bucket, hits, expires_at)
             VALUES (:bucket, 1, :expires_at)
             ON DUPLICATE KEY UPDATE hits = hits + 1',
            ['bucket' => $bucket, 'expires_at' => gmdate('Y-m-d H:i:s', $expires)],
        );

        $hits = (int) $db->scalar('SELECT hits FROM rate_limits WHERE bucket = :bucket', ['bucket' => $bucket]);

        // Sweep expired buckets occasionally rather than on every request.
        if (random_int(1, 200) === 1) {
            $db->statement('DELETE FROM rate_limits WHERE expires_at < :now', ['now' => gmdate('Y-m-d H:i:s')]);
        }

        return [$hits, $expires];
    }
}
