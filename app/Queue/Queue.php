<?php

declare(strict_types=1);

namespace App\Queue;

use App\Core\Database;
use InvalidArgumentException;

final class Queue
{
    /**
     * Enqueue a job.
     *
     * @param class-string<Job>    $jobClass
     * @param array<string,mixed>  $payload
     * @param int                  $delay seconds before the job becomes available
     */
    public static function push(string $jobClass, array $payload = [], int $delay = 0): int
    {
        if (! is_subclass_of($jobClass, Job::class)) {
            throw new InvalidArgumentException("{$jobClass} is not a Job.");
        }

        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($encoded === false) {
            throw new InvalidArgumentException('Job payload is not JSON-encodable.');
        }

        return Database::instance()->insert('jobs', [
            'queue'        => $jobClass::queue(),
            'job'          => $jobClass,
            'payload'      => $encoded,
            'attempts'     => 0,
            'available_at' => gmdate('Y-m-d H:i:s', time() + max(0, $delay)),
            'created_at'   => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /** @return array{pending:int,reserved:int,failed:int} */
    public static function stats(): array
    {
        $db = Database::instance();

        return [
            'pending'  => (int) $db->scalar('SELECT COUNT(*) FROM jobs WHERE reserved_at IS NULL'),
            'reserved' => (int) $db->scalar('SELECT COUNT(*) FROM jobs WHERE reserved_at IS NOT NULL'),
            'failed'   => (int) $db->scalar('SELECT COUNT(*) FROM failed_jobs'),
        ];
    }
}
