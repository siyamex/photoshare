<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\StorageFactory;
use Throwable;

/**
 * Health endpoints for a load balancer and for humans.
 *
 * /healthz  — liveness. Must be cheap and must NOT touch the database, or a
 *             brief database blip makes the balancer kill healthy containers.
 * /readyz   — readiness. Checks the dependencies the app cannot serve without,
 *             so a container is only sent traffic once it can actually work.
 */
final class HealthController
{
    public function live(Request $request): Response
    {
        return Response::json(['status' => 'ok', 'time' => gmdate('c')])
            ->header('Cache-Control', 'no-store');
    }

    public function ready(Request $request): Response
    {
        $checks  = [];
        $healthy = true;

        // Database — the app is useless without it.
        try {
            $checks['database'] = [
                'ok'     => true,
                'server' => (string) Database::instance()->scalar('SELECT VERSION()'),
            ];
        } catch (Throwable $e) {
            $healthy            = false;
            $checks['database'] = ['ok' => false, 'error' => $e->getMessage()];
        }

        // Schema — an un-migrated container must not take traffic.
        try {
            $applied = (int) Database::instance()->scalar('SELECT COUNT(*) FROM migrations');
            $checks['migrations'] = ['ok' => $applied > 0, 'applied' => $applied];
            $healthy = $healthy && $applied > 0;
        } catch (Throwable $e) {
            $healthy              = false;
            $checks['migrations'] = ['ok' => false, 'error' => 'migrations table missing'];
        }

        // Object storage — writable, since every upload depends on it.
        try {
            $storage = StorageFactory::make();
            $probe   = 'health/ready-' . bin2hex(random_bytes(6)) . '.txt';

            $storage->put($probe, 'ok', 'text/plain', false);
            $exists = $storage->exists($probe);
            $storage->delete($probe);

            $checks['storage'] = ['ok' => $exists, 'driver' => (string) Config::get('storage.driver')];
            $healthy = $healthy && $exists;
        } catch (Throwable $e) {
            $healthy           = false;
            $checks['storage'] = ['ok' => false, 'error' => $e->getMessage()];
        }

        return Response::json([
            'status' => $healthy ? 'ready' : 'degraded',
            'checks' => $checks,
        ], $healthy ? 200 : 503)->header('Cache-Control', 'no-store');
    }
}
