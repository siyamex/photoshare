<?php

declare(strict_types=1);

namespace App\Http\Middleware;

final class RequireUserManage extends RequirePermission
{
    protected function permission(): string
    {
        return 'user.manage';
    }
}
