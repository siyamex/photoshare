<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Database;
use App\Core\Request;
use App\Support\Logger;
use Throwable;

final class Audit
{
    /**
     * Append-only audit trail. Writes are best-effort: an audit failure must
     * never roll back or block the action the user actually asked for, but it
     * always lands in the application log.
     */
    public static function record(
        ?int $userId,
        string $action,
        ?string $subjectType = null,
        ?int $subjectId = null,
        array $meta = [],
        ?Request $request = null,
    ): void {
        try {
            Database::instance()->insert('audit_logs', [
                'user_id'      => $userId,
                'action'       => $action,
                'subject_type' => $subjectType,
                'subject_id'   => $subjectId,
                'meta'         => $meta === [] ? null : json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'ip'           => $request?->ip,
                'user_agent'   => $request?->userAgent,
                'created_at'   => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            Logger::error('Audit write failed', [
                'action'  => $action,
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]);
        }
    }
}
