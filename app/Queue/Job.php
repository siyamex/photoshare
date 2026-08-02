<?php

declare(strict_types=1);

namespace App\Queue;

abstract class Job
{
    /**
     * Do the work. Throwing schedules a retry until max_attempts is reached,
     * after which the job moves to failed_jobs.
     *
     * @param array<string,mixed> $payload
     */
    abstract public function handle(array $payload): void;

    /** Which queue this job belongs on. */
    public static function queue(): string
    {
        return 'default';
    }

    /**
     * Called once the final attempt has failed, so the job can mark its
     * subject as broken rather than leaving it stuck in 'processing'.
     *
     * @param array<string,mixed> $payload
     */
    public function failed(array $payload, \Throwable $exception): void
    {
    }
}
