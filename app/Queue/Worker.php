<?php

declare(strict_types=1);

namespace App\Queue;

use App\Core\Config;
use App\Core\Database;
use App\Support\Logger;
use Throwable;

final class Worker
{
    private bool $shouldStop = false;

    private int $processed = 0;

    /** @param list<string> $queues in priority order */
    public function __construct(private readonly array $queues)
    {
        Logger::useChannel('worker');
        $this->listenForSignals();
    }

    public function run(bool $once = false): int
    {
        $sleep    = (int) Config::get('queue.sleep', 2);
        $maxJobs  = (int) Config::get('queue.max_jobs_per_worker', 250);

        $consecutiveFailures = 0;

        while (! $this->shouldStop) {
            /*
             * Infrastructure faults (database restarted, connection dropped)
             * must not kill a worker that is meant to run for weeks. Back off
             * and keep trying; Database::run() already reconnects on its own,
             * so this only catches the case where the server is genuinely down.
             */
            try {
                $this->releaseTimedOutJobs();
                $job = $this->claim();

                $consecutiveFailures = 0;
            } catch (Throwable $e) {
                $consecutiveFailures++;

                Logger::error('Worker could not reach the queue; backing off.', [
                    'error'    => $e->getMessage(),
                    'attempts' => $consecutiveFailures,
                ]);

                if ($once) {
                    return 1;
                }

                Database::instance()->disconnect();

                // 5s, 10s, 20s … capped at a minute.
                sleep((int) min(60, 5 * 2 ** min($consecutiveFailures - 1, 4)));

                continue;
            }

            if ($job === null) {
                if ($once) {
                    return 0;
                }

                sleep($sleep);

                continue;
            }

            $this->process($job);
            $this->processed++;

            if ($once) {
                return 0;
            }

            // Recycle the process periodically: long-lived PHP workers
            // accumulate memory, and a fresh process also picks up new code.
            if ($maxJobs > 0 && $this->processed >= $maxJobs) {
                Logger::info('Worker reached its job ceiling; exiting for a clean restart.', [
                    'processed' => $this->processed,
                ]);

                return 0;
            }
        }

        Logger::info('Worker stopped.', ['processed' => $this->processed]);

        return 0;
    }

    /**
     * Atomically take ownership of one job.
     *
     * SKIP LOCKED is used when the server supports it (MariaDB 10.6+ / MySQL 8).
     * On older servers — including the MariaDB 10.4 that ships with XAMPP — we
     * fall back to a compare-and-swap: pick a candidate, then claim it with a
     * conditional UPDATE and check the affected row count. If another worker
     * won the race the UPDATE matches nothing and we try the next candidate.
     *
     * @return array<string,mixed>|null
     */
    private function claim(): ?array
    {
        $db  = Database::instance();
        $now = gmdate('Y-m-d H:i:s');

        // Placeholders for the queue-priority IN clause.
        $placeholders = [];
        $bindings     = ['now' => $now];

        foreach (array_values($this->queues) as $index => $queue) {
            $placeholders[]          = ':queue' . $index;
            $bindings['queue' . $index] = $queue;
        }

        if ($placeholders === []) {
            return null;
        }

        $inClause = implode(', ', $placeholders);

        if ($this->supportsSkipLocked()) {
            return $db->transaction(function (Database $db) use ($inClause, $bindings, $now): ?array {
                $row = $db->selectOne(
                    "SELECT * FROM jobs
                     WHERE queue IN ({$inClause})
                       AND reserved_at IS NULL
                       AND available_at <= :now
                     ORDER BY id ASC
                     LIMIT 1
                     FOR UPDATE SKIP LOCKED",
                    $bindings,
                );

                if ($row === null) {
                    return null;
                }

                $db->statement(
                    'UPDATE jobs SET reserved_at = :now, attempts = attempts + 1 WHERE id = :id',
                    ['now' => $now, 'id' => (int) $row['id']],
                );

                $row['attempts'] = (int) $row['attempts'] + 1;

                return $row;
            });
        }

        // Compare-and-swap path. Ten attempts is ample: each loss means another
        // worker took that specific row, so we simply move down the list.
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $candidates = $db->select(
                "SELECT id, attempts FROM jobs
                 WHERE queue IN ({$inClause})
                   AND reserved_at IS NULL
                   AND available_at <= :now
                 ORDER BY id ASC
                 LIMIT 5",
                $bindings,
            );

            if ($candidates === []) {
                return null;
            }

            foreach ($candidates as $candidate) {
                $claimed = $db->statement(
                    'UPDATE jobs
                     SET reserved_at = :now, attempts = attempts + 1
                     WHERE id = :id AND reserved_at IS NULL',
                    ['now' => $now, 'id' => (int) $candidate['id']],
                );

                if ($claimed === 1) {
                    return $db->selectOne('SELECT * FROM jobs WHERE id = :id', ['id' => (int) $candidate['id']]);
                }
            }
        }

        return null;
    }

    private ?bool $skipLocked = null;

    private function supportsSkipLocked(): bool
    {
        if ($this->skipLocked !== null) {
            return $this->skipLocked;
        }

        $version = strtolower((string) Database::instance()->scalar('SELECT VERSION()'));

        if (str_contains($version, 'mariadb')) {
            // MariaDB gained SKIP LOCKED in 10.6.
            preg_match('/^(\d+)\.(\d+)/', $version, $m);
            $major = (int) ($m[1] ?? 0);
            $minor = (int) ($m[2] ?? 0);

            return $this->skipLocked = ($major > 10 || ($major === 10 && $minor >= 6));
        }

        // MySQL gained it in 8.0.
        preg_match('/^(\d+)/', $version, $m);

        return $this->skipLocked = ((int) ($m[1] ?? 0) >= 8);
    }

    /**
     * Reclaim jobs whose worker died mid-flight. Without this, a killed worker
     * would leave its job reserved forever.
     */
    private function releaseTimedOutJobs(): void
    {
        $timeout = (int) Config::get('queue.visibility_timeout', 900);

        $released = Database::instance()->statement(
            'UPDATE jobs SET reserved_at = NULL
             WHERE reserved_at IS NOT NULL AND reserved_at < :cutoff',
            ['cutoff' => gmdate('Y-m-d H:i:s', time() - $timeout)],
        );

        if ($released > 0) {
            Logger::warning('Released timed-out jobs back to the queue.', ['count' => $released]);
        }
    }

    /** @param array<string,mixed> $row */
    private function process(array $row): void
    {
        $db       = Database::instance();
        $jobClass = (string) $row['job'];
        $payload  = json_decode((string) $row['payload'], true);
        $payload  = is_array($payload) ? $payload : [];
        $attempts = (int) $row['attempts'];
        $started  = microtime(true);

        if (! class_exists($jobClass) || ! is_subclass_of($jobClass, Job::class)) {
            $this->fail($row, new \RuntimeException("Job class {$jobClass} is not resolvable."));

            return;
        }

        try {
            /** @var Job $job */
            $job = new $jobClass();
            $job->handle($payload);

            $db->delete('jobs', ['id' => (int) $row['id']]);

            Logger::info('Job completed.', [
                'job'      => $jobClass,
                'id'       => (int) $row['id'],
                'attempts' => $attempts,
                'ms'       => (int) round((microtime(true) - $started) * 1000),
            ]);
        } catch (Throwable $e) {
            $maxAttempts = (int) Config::get('queue.max_attempts', 3);

            if ($attempts >= $maxAttempts) {
                $this->fail($row, $e);

                return;
            }

            // Exponential backoff so a transient failure (Spaces hiccup, lock
            // contention) is not retried into the ground.
            $backoff = (int) Config::get('queue.retry_backoff', 30) * (2 ** ($attempts - 1));

            $db->update('jobs', [
                'reserved_at'  => null,
                'available_at' => gmdate('Y-m-d H:i:s', time() + $backoff),
            ], ['id' => (int) $row['id']]);

            Logger::warning('Job failed; scheduled a retry.', [
                'job'        => $jobClass,
                'id'         => (int) $row['id'],
                'attempts'   => $attempts,
                'retry_in_s' => $backoff,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    /** @param array<string,mixed> $row */
    private function fail(array $row, Throwable $exception): void
    {
        $db      = Database::instance();
        $payload = json_decode((string) $row['payload'], true);
        $payload = is_array($payload) ? $payload : [];

        $db->insert('failed_jobs', [
            'queue'     => $row['queue'],
            'job'       => $row['job'],
            'payload'   => $row['payload'],
            'exception' => $exception::class . ': ' . $exception->getMessage() . "\n"
                . $exception->getTraceAsString(),
            'attempts'  => (int) $row['attempts'],
            'failed_at' => gmdate('Y-m-d H:i:s'),
        ]);

        $db->delete('jobs', ['id' => (int) $row['id']]);

        // Give the job a chance to mark its subject as failed so the UI does
        // not show a permanent spinner.
        try {
            $jobClass = (string) $row['job'];

            if (class_exists($jobClass) && is_subclass_of($jobClass, Job::class)) {
                (new $jobClass())->failed($payload, $exception);
            }
        } catch (Throwable $e) {
            Logger::error('Job failure handler itself threw.', [
                'job'   => $row['job'],
                'error' => $e->getMessage(),
            ]);
        }

        Logger::error('Job permanently failed.', [
            'job'      => $row['job'],
            'id'       => (int) $row['id'],
            'attempts' => (int) $row['attempts'],
            'error'    => $exception->getMessage(),
        ]);
    }

    /**
     * Graceful shutdown so a Ctrl-C finishes the current job instead of
     * abandoning a half-uploaded derivative set.
     */
    private function listenForSignals(): void
    {
        if (! function_exists('pcntl_signal')) {
            // Windows has no pcntl; sapi_windows_set_ctrl_handler covers Ctrl-C.
            if (function_exists('sapi_windows_set_ctrl_handler')) {
                sapi_windows_set_ctrl_handler(function (int $event): void {
                    Logger::info('Shutdown signal received; finishing the current job.');
                    $this->shouldStop = true;
                });
            }

            return;
        }

        pcntl_async_signals(true);

        foreach ([SIGTERM, SIGINT] as $signal) {
            pcntl_signal($signal, function () : void {
                Logger::info('Shutdown signal received; finishing the current job.');
                $this->shouldStop = true;
            });
        }
    }
}
