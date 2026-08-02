<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Http\Middleware\Middleware;
use PHPUnit\Framework\TestCase;

/** Records that it ran, then delegates. */
final class SpyMiddleware implements Middleware
{
    public static array $calls = [];

    public function handle(Request $request, callable $next): Response
    {
        self::$calls[] = 'spy';

        return $next($request);
    }
}

/** Short-circuits without calling $next. */
final class BlockingMiddleware implements Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        return Response::json(['blocked' => true], 403);
    }
}

final class RouterTest extends TestCase
{
    protected function setUp(): void
    {
        SpyMiddleware::$calls = [];
    }

    private function request(string $method, string $path): Request
    {
        return new Request(
            method: $method,
            path: $path,
            query: [],
            body: [],
            files: [],
            headers: ['accept' => 'application/json'],
            cookies: [],
            ip: '127.0.0.1',
            userAgent: 'phpunit',
        );
    }

    public function test_it_dispatches_a_static_route(): void
    {
        $router = new Router();
        $router->get('/photos', static fn (): Response => Response::json(['ok' => true]));

        $response = $router->dispatch($this->request('GET', '/photos'));

        self::assertSame(200, $response->getStatus());
        self::assertSame('{"ok":true}', $response->getBody());
    }

    public function test_it_binds_path_parameters_as_request_attributes(): void
    {
        $router = new Router();
        $router->get('/photos/{publicId}', static fn (Request $r): Response
            => Response::json(['id' => $r->attribute('publicId')]));

        $response = $router->dispatch($this->request('GET', '/photos/abc-123'));

        self::assertSame('{"id":"abc-123"}', $response->getBody());
    }

    public function test_int_constraint_only_matches_digits(): void
    {
        $router = new Router();
        $router->get('/albums/{id:int}', static fn (Request $r): Response
            => Response::json(['id' => $r->attribute('id')]));

        self::assertSame('{"id":"7"}', $router->dispatch($this->request('GET', '/albums/7'))->getBody());

        $this->expectException(HttpException::class);
        $router->dispatch($this->request('GET', '/albums/seven'));
    }

    public function test_unknown_path_is_404(): void
    {
        $router = new Router();
        $router->get('/photos', static fn (): Response => Response::json([]));

        try {
            $router->dispatch($this->request('GET', '/nope'));
            self::fail('expected a 404');
        } catch (HttpException $e) {
            self::assertSame(404, $e->status);
        }
    }

    public function test_known_path_with_wrong_verb_is_405(): void
    {
        $router = new Router();
        $router->get('/photos', static fn (): Response => Response::json([]));

        try {
            $router->dispatch($this->request('DELETE', '/photos'));
            self::fail('expected a 405');
        } catch (HttpException $e) {
            self::assertSame(405, $e->status, 'a matching path with the wrong method is 405, not 404');
        }
    }

    public function test_first_registered_route_wins_so_literals_can_precede_placeholders(): void
    {
        // This ordering is what keeps /photos/stats from being swallowed by
        // /photos/{publicId} in routes/api.php.
        $router = new Router();
        $router->get('/photos/stats', static fn (): Response => Response::json(['route' => 'stats']));
        $router->get('/photos/{publicId}', static fn (): Response => Response::json(['route' => 'show']));

        self::assertSame('{"route":"stats"}', $router->dispatch($this->request('GET', '/photos/stats'))->getBody());
        self::assertSame('{"route":"show"}', $router->dispatch($this->request('GET', '/photos/xyz'))->getBody());
    }

    public function test_group_applies_prefix_and_middleware(): void
    {
        $router = new Router();
        $router->group('/api', [SpyMiddleware::class], static function (Router $router): void {
            $router->get('/me', static fn (): Response => Response::json(['ok' => true]));
        });

        $response = $router->dispatch($this->request('GET', '/api/me'));

        self::assertSame(200, $response->getStatus());
        self::assertSame(['spy'], SpyMiddleware::$calls);
    }

    public function test_nested_groups_accumulate_middleware(): void
    {
        $router = new Router();
        $router->group('/api', [SpyMiddleware::class], static function (Router $router): void {
            $router->group('/auth', [SpyMiddleware::class], static function (Router $router): void {
                $router->post('/login', static fn (): Response => Response::json([]));
            });
        });

        $router->dispatch($this->request('POST', '/api/auth/login'));

        self::assertCount(2, SpyMiddleware::$calls, 'outer and inner middleware both run');
    }

    public function test_group_middleware_does_not_leak_to_later_routes(): void
    {
        $router = new Router();
        $router->group('/api', [SpyMiddleware::class], static function (Router $router): void {
            $router->get('/inside', static fn (): Response => Response::json([]));
        });
        $router->get('/outside', static fn (): Response => Response::json([]));

        $router->dispatch($this->request('GET', '/outside'));

        self::assertSame([], SpyMiddleware::$calls);
    }

    public function test_middleware_can_short_circuit(): void
    {
        $router = new Router();
        $reached = false;

        $router->get('/guarded', static function () use (&$reached): Response {
            $reached = true;

            return Response::json(['ok' => true]);
        }, [BlockingMiddleware::class]);

        $response = $router->dispatch($this->request('GET', '/guarded'));

        self::assertSame(403, $response->getStatus());
        self::assertFalse($reached, 'the handler must not run when middleware short-circuits');
    }

    public function test_array_return_from_handler_becomes_json(): void
    {
        $router = new Router();
        $router->get('/raw', static fn (): array => ['shorthand' => true]);

        $response = $router->dispatch($this->request('GET', '/raw'));

        self::assertSame('{"shorthand":true}', $response->getBody());
    }
}
