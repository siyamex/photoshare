<?php

declare(strict_types=1);

namespace App\Http\Middleware;

final class RequireAuditView extends RequirePermission
{
    protected function permission(): string
    {
        return 'audit.view';
    }
}
