<?php

declare(strict_types=1);

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Events\ResponsePrepared;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ViewErrorBag;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Entries\Entry;
use Statamic\Facades\Data;
use Statamic\StaticCaching\Cachers\ApplicationCacher;
use Statamic\StaticCaching\Middleware\Cache as StaticCacheMiddleware;
use Statamic\StaticCaching\NoCache\Session as NoCacheSession;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use UAMSWeb\Aether\Publishing\Http\Middleware\MarkProtectedEntryUncacheable;
use UAMSWeb\Aether\Publishing\Http\Middleware\ProtectEntry;
use UAMSWeb\Aether\Publishing\ServiceProvider;
use UAMSWeb\Aether\Publishing\Support\Entries\PrivateEntryAccess;

// cspell:ignore Cachers (Statamic's `Statamic\StaticCaching\Cachers` namespace)

/**
 * A private or unlocked password-protected entry is never stored by Statamic's static cache (UAMS-Web/uams-statamic#1929).
 *
 * {@see ProtectEntry} gates the request in front of Statamic's cache middleware and records
 * what it let through; {@see MarkProtectedEntryUncacheable} runs inside the cache and turns
 * that record into the headers the cache reads before it stores a page. The order on a
 * frontend route is pinned, and the store decision is driven through Statamic's real cache
 * middleware, in the route's order, around a cacher that counts the pages it is asked to store.
 *
 * @command  vendor/bin/pest tests/Integration/Gate/MarkProtectedEntryUncacheableTest.php
 */
uses(MockeryPHPUnitIntegration::class);

covers(MarkProtectedEntryUncacheable::class, ServiceProvider::class, ProtectEntry::class);

beforeEach(function (): void {
    config(['cache.default' => 'array']);

    // The `password_prompt` view reads `$errors`, which the web group shares in a real request
    View::share('errors', new ViewErrorBag);
});

/**
 * Serve the URL as an entry with the given gate fields, viewed by someone the private gate admits or refuses.
 */
function protectedCacheEntry(string $id, ?string $status, bool $protected, bool $canViewPrivate): void
{
    $entry = Mockery::mock(Entry::class);
    $entry->shouldReceive('value')->with('editors_only')->andReturn($status === 'private');
    $entry->shouldReceive('value')->with('password_protected')->andReturn($protected);
    $entry->shouldReceive('id')->andReturn($id);

    Data::shouldReceive('findByRequestUrl')->andReturn($entry);

    $access = Mockery::mock(PrivateEntryAccess::class)->makePartial();
    $access->shouldReceive('canView')->andReturn($canViewPrivate);
    app()->instance(PrivateEntryAccess::class, $access);
}

/**
 * Run a GET through the frontend order: the gate, then Statamic's cache, then the marker, then the page.
 */
function protectedCacheRun(StaticCacheMiddleware $staticCache, string $url): SymfonyResponse
{
    $request = Request::create($url);

    return app(ProtectEntry::class)->handle(
        $request,
        function (Request $gated) use ($staticCache): SymfonyResponse {
            $response = $staticCache->handle(
                $gated,
                fn (Request $outer): SymfonyResponse => (new MarkProtectedEntryUncacheable)->handle(
                    $outer,
                    fn (): Response => new Response('<html><body>ENTRY BODY</body></html>')
                )
            );

            if (! $response instanceof SymfonyResponse) {
                throw new RuntimeException('The static cache middleware did not return an HTTP response.');
            }

            return $response;
        }
    );
}

/**
 * How many pages Statamic's cache middleware stores for one request through the frontend order.
 */
function protectedCacheStoredCount(string $url): int
{
    $stored = 0;
    $cacher = new class(Cache::store(), ['base_url' => 'http://localhost'], function () use (&$stored): void {
        $stored++;
    }) extends ApplicationCacher
    {
        /**
         * @param  array<string, string>  $config
         * @param  Closure(): void  $onStore
         */
        public function __construct(Repository $cache, array $config, private readonly Closure $onStore)
        {
            parent::__construct($cache, $config);
        }

        public function cachePage(Request $request, $content): void
        {
            ($this->onStore)();
        }
    };

    protectedCacheRun(new StaticCacheMiddleware($cacher, app(NoCacheSession::class)), $url);

    return $stored;
}

/**
 * Store a page for the URL the way a real request does.
 *
 * `ApplicationCacher::cachePage()` only registers a `ResponsePrepared` listener; the page is
 * written when that event fires for the response, so the event is dispatched here.
 */
function protectedCacheSeed(ApplicationCacher $cacher, string $url, string $content): void
{
    $request = Request::create($url);
    $cacher->cachePage($request, $content);
    event(new ResponsePrepared($request, new Response($content)));
}

it('runs the gate in front of the static cache middleware and the marker inside it on a frontend route', function (): void {
    $route = app('router')->getRoutes()->match(Request::create('/protected-cache-probe'));
    $middleware = array_values(array_filter(
        app('router')->gatherRouteMiddleware($route),
        is_string(...)
    ));

    $gate = array_search(ProtectEntry::class, $middleware, true);
    $cache = array_search(StaticCacheMiddleware::class, $middleware, true);
    $marker = array_search(MarkProtectedEntryUncacheable::class, $middleware, true);

    expect($gate)->toBeInt()
        ->and($cache)->toBeInt()
        ->and($marker)->toBeInt()
        ->and($gate < $cache)->toBeTrue()
        ->and($marker > $cache)->toBeTrue();
});

it("does not store an editor's view of a private entry", function (): void {
    protectedCacheEntry('private-entry', 'private', false, true);

    expect(protectedCacheStoredCount('http://localhost/private-probe'))->toBe(0);
});

it('does not store an unlocked password-protected page', function (): void {
    protectedCacheEntry('locked-entry', null, true, false);
    Session::put('entry_password_verified_locked-entry', true);

    expect(protectedCacheStoredCount('http://localhost/locked-probe'))->toBe(0);
});

it('still stores a public entry', function (): void {
    protectedCacheEntry('public-entry', 'published', false, false);

    expect(protectedCacheStoredCount('http://localhost/public-probe'))->toBe(1);
});

it('sets each header only for the gate the entry passed', function (string $id, ?string $status, bool $protected, bool $private, bool $locked): void {
    protectedCacheEntry($id, $status, $protected, true);
    Session::put('entry_password_verified_'.$id, true);

    $request = Request::create('http://localhost/marker-probe');
    $headers = null;

    app(ProtectEntry::class)->handle($request, function (Request $gated) use (&$headers): SymfonyResponse {
        $response = (new MarkProtectedEntryUncacheable)->handle($gated, fn (): Response => new Response('page'));
        $headers = $response->headers;

        return $response;
    });

    expect($headers?->has('X-Statamic-Private'))->toBe($private)
        ->and($headers?->has('X-Statamic-Protected'))->toBe($locked);
})->with([
    'private' => ['marker-private', 'private', false, true, false],
    'unlocked' => ['marker-locked', null, true, false, true],
    'public' => ['marker-public', 'published', false, false, false],
]);

it('refuses a guest a private entry under the half strategy even when a copy is stored', function (): void {
    $cacher = new ApplicationCacher(Cache::store(), ['base_url' => 'http://localhost']);
    $url = 'http://localhost/private-stored-probe';
    protectedCacheSeed($cacher, $url, 'STORED PRIVATE COPY');
    protectedCacheEntry('private-stored', 'private', false, false);

    expect($cacher->hasCachedPage(Request::create($url)))->toBeTrue();

    try {
        protectedCacheRun(new StaticCacheMiddleware($cacher, app(NoCacheSession::class)), $url);
    } catch (NotFoundHttpException $notFoundHttpException) {
        expect($notFoundHttpException->getHeaders())->toBe(['X-Statamic-Private' => 'true']);

        return;
    }

    throw new RuntimeException('A guest was served the private entry.');
});

it('prompts a guest for a password-protected page under the half strategy even when a copy is stored', function (): void {
    $cacher = new ApplicationCacher(Cache::store(), ['base_url' => 'http://localhost']);
    $url = 'http://localhost/locked-stored-probe';
    protectedCacheSeed($cacher, $url, 'STORED UNLOCKED COPY');
    protectedCacheEntry('locked-stored', null, true, false);

    expect($cacher->hasCachedPage(Request::create($url)))->toBeTrue();

    $response = protectedCacheRun(new StaticCacheMiddleware($cacher, app(NoCacheSession::class)), $url);

    expect((string) $response->getContent())->toContain('Password Required')
        ->not->toContain('STORED UNLOCKED COPY');
});
