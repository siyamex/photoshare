<?php

declare(strict_types=1);

namespace App\Http\Middleware;

final class RequireSystemManage extends RequirePermission
{
    protected function permission(): string
    {
        return 'system.manage';
    }
}
