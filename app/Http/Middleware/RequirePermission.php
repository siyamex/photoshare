<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Models\User;

/**
 * Permission gate. Concrete subclasses name the permission so routes can list
 * them declaratively; Gate::allows() covers the imperative cases.
 */
abstract class RequirePermission implements Middleware
{
    abstract protected function permission(): string;

    public function handle(Request $request, callable $next): Response
    {
        $userId = $request->userId();

        if ($userId === null) {
            throw HttpException::unauthorized('Authentication required.');
        }

        if (! Gate::allows($userId, $this->permission())) {
            throw HttpException::forbidden('You do not have permission to perform this action.');
        }

        return $next($request);
    }
}
