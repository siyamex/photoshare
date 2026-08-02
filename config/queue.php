<?php

declare(strict_types=1);

return [
    /*
     * 'database' uses the `jobs` table with SELECT ... FOR UPDATE SKIP LOCKED
     * so multiple workers can share a queue safely. Redis is not installed on
     * this box; when it is, add a 'redis' driver here — the Queue interface is
     * already narrow enough that only Queue::pop/push change.
     */
    'driver' => env('QUEUE_DRIVER', 'database'),

    'queues' => ['media', 'default'],

    // Attempts before a job is moved to failed_jobs.
    'max_attempts' => (int) env('QUEUE_MAX_ATTEMPTS', 3),

    // Seconds a reserved job may run before another worker may reclaim it.
    'visibility_timeout' => (int) env('QUEUE_VISIBILITY_TIMEOUT', 900),

    // Exponential backoff base in seconds: delay = base * 2^(attempts-1).
    'retry_backoff' => (int) env('QUEUE_RETRY_BACKOFF', 30),

    // Worker sleeps this long when the queue is empty.
    'sleep' => (int) env('QUEUE_SLEEP', 2),

    // Worker restarts itself after this many jobs to bound memory growth.
    'max_jobs_per_worker' => (int) env('QUEUE_MAX_JOBS', 250),
];
