<?php

declare(strict_types=1);

namespace App\Core;

use App\Http\Middleware\Middleware;

/**
 * Route table with {param} placeholders and a per-route middleware pipeline.
 */
final class Router
{
    /** @var list<array{method:string,regex:string,params:list<string>,handler:mixed,middleware:list<string>}> */
    private array $routes = [];

    /** @var list<string> middleware applied to every route registered inside group() */
    private array $groupMiddleware = [];

    private string $groupPrefix = '';

    public function get(string $path, mixed $handler, array $middleware = []): void
    {
        $this->add('GET', $path, $handler, $middleware);
    }

    public function post(string $path, mixed $handler, array $middleware = []): void
    {
        $this->add('POST', $path, $handler, $middleware);
    }

    public function put(string $path, mixed $handler, array $middleware = []): void
    {
        $this->add('PUT', $path, $handler, $middleware);
    }

    public function patch(string $path, mixed $handler, array $middleware = []): void
    {
        $this->add('PATCH', $path, $handler, $middleware);
    }

    public function delete(string $path, mixed $handler, array $middleware = []): void
    {
        $this->add('DELETE', $path, $handler, $middleware);
    }

    /** Register many routes under a shared prefix and middleware stack. */
    public function group(string $prefix, array $middleware, callable $callback): void
    {
        $previousPrefix     = $this->groupPrefix;
        $previousMiddleware = $this->groupMiddleware;

        $this->groupPrefix     = $previousPrefix . '/' . trim($prefix, '/');
        $this->groupMiddleware = array_merge($previousMiddleware, $middleware);

        $callback($this);

        $this->groupPrefix     = $previousPrefix;
        $this->groupMiddleware = $previousMiddleware;
    }

    private function add(string $method, string $path, mixed $handler, array $middleware): void
    {
        $full = rtrim($this->groupPrefix, '/') . '/' . trim($path, '/');
        $full = '/' . trim($full, '/');

        $params = [];
        $regex  = preg_replace_callback(
            '/\{([A-Za-z_][A-Za-z0-9_]*)(?::(int|slug|uuid))?\}/',
            static function (array $m) use (&$params): string {
                $params[] = $m[1];

                return match ($m[2] ?? '') {
                    'int'   => '(\d+)',
                    'slug'  => '([A-Za-z0-9_-]+)',
                    'uuid'  => '([0-9a-fA-F-]{36})',
                    default => '([^/]+)',
                };
            },
            $full,
        );

        $this->routes[] = [
            'method'     => $method,
            'regex'      => '#^' . $regex . '$#',
            'params'     => $params,
            'handler'    => $handler,
            'middleware' => array_merge($this->groupMiddleware, $middleware),
        ];
    }

    public function dispatch(Request $request): Response
    {
        $pathMatched = false;

        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $request->path, $matches) !== 1) {
                continue;
            }

            $pathMatched = true;

            if ($route['method'] !== $request->method) {
                continue;
            }

            array_shift($matches);
            foreach ($route['params'] as $index => $name) {
                $request->setAttribute($name, $matches[$index] ?? null);
            }

            return $this->runPipeline($request, $route['middleware'], $route['handler']);
        }

        // A matching path with the wrong verb is a 405, not a 404.
        throw new HttpException($pathMatched ? 405 : 404);
    }

    /**
     * Build the middleware chain inside-out so each layer can short-circuit
     * by returning a Response without calling $next.
     */
    private function runPipeline(Request $request, array $middleware, mixed $handler): Response
    {
        $core = function (Request $request) use ($handler): Response {
            return $this->callHandler($handler, $request);
        };

        foreach (array_reverse($middleware) as $class) {
            $next = $core;
            $core = static function (Request $request) use ($class, $next): Response {
                /** @var Middleware $instance */
                $instance = new $class();

                return $instance->handle($request, $next);
            };
        }

        return $core($request);
    }

    private function callHandler(mixed $handler, Request $request): Response
    {
        if (is_callable($handler)) {
            $result = $handler($request);
        } elseif (is_array($handler) && count($handler) === 2) {
            [$class, $method] = $handler;
            $result           = (new $class())->{$method}($request);
        } elseif (is_string($handler) && str_contains($handler, '@')) {
            [$class, $method] = explode('@', $handler, 2);
            $result           = (new $class())->{$method}($request);
        } else {
            throw new HttpException(500, 'Route handler is not callable.');
        }

        if ($result instanceof Response) {
            return $result;
        }

        // Controllers may return raw arrays for convenience.
        return is_array($result) ? Response::json($result) : Response::make((string) $result);
    }
}
