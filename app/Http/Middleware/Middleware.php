<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Request;
use App\Core\Response;

interface Middleware
{
    /**
     * Return a Response to short-circuit, or call $next($request) to continue.
     *
     * @param callable(Request):Response $next
     */
    public function handle(Request $request, callable $next): Response;
}
