<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Publishing\Tests\Feature;

use Illuminate\Http\Request;
use Statamic\Http\Middleware\StacheLock;
use Statamic\StaticCaching\Middleware\Cache;
use Tests\TestCase;
use UAMSWeb\Aether\Publishing\Http\Middleware\MarkProtectedEntryUncacheable;
use UAMSWeb\Aether\Publishing\Http\Middleware\ProtectEntry;

/**
 * Host-bound: a frontend route of a real Statamic host runs the access gate ahead of
 * Statamic's own middleware and the marker inside its static cache.
 *
 * The HTTP kernel of a real install builds the `statamic.web` group, so only a host run
 * shows the order a request meets. See `docs/DEVELOPMENT.md` for the host.
 *
 * @command  php artisan test vendor/uams-web/aether-publishing/tests/Feature/HostOrdersAccessGateTest.php
 */
final class HostOrdersAccessGateTest extends TestCase
{
    public function test_a_frontend_route_runs_the_gate_ahead_of_statamic_and_the_marker_inside_the_cache(): void
    {
        // Resolve the middleware a frontend URL runs, in order
        $router = $this->app->make('router');
        $route = $router->getRoutes()->match(Request::create('/gate-order-probe'));
        $middleware = array_values(array_filter($router->gatherRouteMiddleware($route), is_string(...)));

        $gate = array_search(ProtectEntry::class, $middleware, true);
        $first = array_search(StacheLock::class, $middleware, true);
        $cache = array_search(Cache::class, $middleware, true);
        $marker = array_search(MarkProtectedEntryUncacheable::class, $middleware, true);

        // Expect all four present, the gate first and the marker behind the cache
        $this->assertIsInt($gate);
        $this->assertIsInt($first);
        $this->assertIsInt($cache);
        $this->assertIsInt($marker);
        $this->assertLessThan($first, $gate);
        $this->assertGreaterThan($cache, $marker);
    }
}
