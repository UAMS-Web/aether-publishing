<?php

declare(strict_types=1);

use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ViewErrorBag;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Facades\Data;
use Statamic\Structures\Page;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use UAMSWeb\Aether\Publishing\Http\Middleware\ProtectEntry;

/**
 * Regression tests for {@see ProtectEntry}.
 *
 * The middleware gates entry access two ways (UAMS-Web/uams-statamic-archive#223): a `private` status (404 for
 * anyone who cannot publish the collection) and `password_protected`. It previously
 * read the entry only from the route `entry` parameter, which the data-driven
 * frontend catch-all (parameter `segments`) never sets, so a protected entry
 * served at its canonical permalink fell straight through unprotected. These tests
 * pin that URL-resolution fallback, the private/publish-permission gate, and the
 * unaffected pass-through cases. The multisite origin-fallback (`value()` vs
 * `get()`) is covered end-to-end by {@see ProtectEntryLocalizationTest}.
 *
 * They also pin the two responses the static cache must never store (the
 * `X-Statamic-Private` / `X-Statamic-Protected` headers on every gated response).
 * The per-client, per-entry cap on password submissions is in
 * {@see ProtectEntryPasswordTest}.
 *
 * @command  vendor/bin/pest tests/Integration/Gate/ProtectEntryTest.php
 */
uses(MockeryPHPUnitIntegration::class);

beforeEach(function (): void {
    // The `password_prompt` Blade view references `$errors`, normally shared
    // by the web group's ShareErrorsFromSession middleware. Share an empty
    // bag so the view renders when the middleware short-circuits to it.
    View::share('errors', new ViewErrorBag);
});

it('gates a protected entry resolved from the request url', function (): void {
    $entry = protectEntryFakeEntry(protected: true);

    // The catch-all route binds `segments`, never `entry`.
    $request = protectEntryRequestWithoutEntryParameter('http://localhost/2024/01/01/secret');

    Data::shouldReceive('findByRequestUrl')
        ->once()
        ->with('http://localhost/2024/01/01/secret')
        ->andReturn($entry);

    $nextCalled = false;
    $response = protectEntryMiddleware()->handle($request, function () use (&$nextCalled): ResponseFactory|Response {
        $nextCalled = true;

        return response('PROTECTED BODY');
    });

    expect($nextCalled)->toBeFalse('Protected content must not be served before unlock.');
    expect($response->getStatusCode())->toBe(200);

    $body = $response->getContent();
    $body = is_string($body) ? $body : '';

    expect($body)->toContain('Password Required');
    expect($body)->not->toContain('PROTECTED BODY');
});

it('unwraps a protected page wrapper and gates it', function (): void {
    $entry = protectEntryFakeEntry(protected: true);

    $page = Mockery::mock(Page::class);
    $page->shouldReceive('entry')->andReturn($entry);

    $request = protectEntryRequestWithoutEntryParameter('http://localhost/about-uams');

    Data::shouldReceive('findByRequestUrl')->andReturn($page);

    $nextCalled = false;
    $response = protectEntryMiddleware()->handle($request, function () use (&$nextCalled): ResponseFactory|Response {
        $nextCalled = true;

        return response('PROTECTED BODY');
    });

    expect($nextCalled)->toBeFalse();

    $body = $response->getContent();
    $body = is_string($body) ? $body : '';

    expect($body)->toContain('Password Required');
});

it('serves protected content when the session records an unlock', function (): void {
    $entry = protectEntryFakeEntry(protected: true, id: 'entry-123');
    $request = protectEntryRequestWithoutEntryParameter('http://localhost/2024/01/01/secret');

    Data::shouldReceive('findByRequestUrl')->andReturn($entry);
    Session::put('entry_password_verified_entry-123', true);

    $nextCalled = false;
    $response = protectEntryMiddleware()->handle($request, function () use (&$nextCalled): ResponseFactory|Response {
        $nextCalled = true;

        return response('PROTECTED BODY');
    });

    expect($nextCalled)->toBeTrue();

    $body = $response->getContent();
    $body = is_string($body) ? $body : '';

    expect($body)->toContain('PROTECTED BODY');
});

it('flags the session and redirects on a correct password post', function (): void {
    $entry = protectEntryFakeEntry(protected: true, id: 'entry-123', password: 'audit-secret-pw');

    $request = Request::create('http://localhost/2024/01/01/secret', 'POST', ['password' => 'audit-secret-pw']);
    protectEntryBindRouteWithoutEntryParameter($request);

    Data::shouldReceive('findByRequestUrl')->andReturn($entry);

    $response = protectEntryMiddleware()->handle($request, fn (): ResponseFactory|Response => response('PROTECTED BODY'));

    expect($response)->toBeInstanceOf(RedirectResponse::class);
    /** @var RedirectResponse $response */
    expect($response->getTargetUrl())->toBe('http://localhost/2024/01/01/secret');
    expect(Session::get('entry_password_verified_entry-123'))->toBeTrue();
});

it('passes an unprotected entry straight through', function (): void {
    $entry = protectEntryFakeEntry(protected: false);
    $request = protectEntryRequestWithoutEntryParameter('http://localhost/about');

    Data::shouldReceive('findByRequestUrl')->andReturn($entry);

    $nextCalled = false;
    $response = protectEntryMiddleware()->handle($request, function () use (&$nextCalled): ResponseFactory|Response {
        $nextCalled = true;

        return response('PUBLIC BODY');
    });

    expect($nextCalled)->toBeTrue();

    $body = $response->getContent();
    $body = is_string($body) ? $body : '';

    expect($body)->toContain('PUBLIC BODY');
});

it('passes a non-entry url through without gating', function (): void {
    $request = protectEntryRequestWithoutEntryParameter('http://localhost/blog');

    Data::shouldReceive('findByRequestUrl')->andReturn(null);

    $nextCalled = false;
    protectEntryMiddleware()->handle($request, function () use (&$nextCalled): ResponseFactory|Response {
        $nextCalled = true;

        return response('PUBLIC BODY');
    });

    expect($nextCalled)->toBeTrue();
});

it('404s a private entry for a guest', function (): void {
    $entry = protectEntryFakeEntry(protected: false, status: 'private');
    $request = protectEntryRequestWithoutEntryParameter('http://localhost/secret-page');

    Data::shouldReceive('findByRequestUrl')->andReturn($entry);
    protectEntryActingAs(super: null);

    expect(fn (): Symfony\Component\HttpFoundation\Response => protectEntryMiddleware()->handle($request, fn (): ResponseFactory|Response => response('PRIVATE BODY')))
        ->toThrow(NotFoundHttpException::class);
});

it('404s a private entry for a logged-in user without collection rights', function (): void {
    $entry = protectEntryFakeEntry(protected: false, status: 'private', collectionHandle: 'posts');
    $request = protectEntryRequestWithoutEntryParameter('http://localhost/secret-page');

    Data::shouldReceive('findByRequestUrl')->andReturn($entry);
    protectEntryActingAs(super: false, permissions: ['edit pages entries']); // rights on a different collection

    expect(fn (): Symfony\Component\HttpFoundation\Response => protectEntryMiddleware()->handle($request, fn (): ResponseFactory|Response => response('PRIVATE BODY')))
        ->toThrow(NotFoundHttpException::class);
});

it('serves a private entry to a super user', function (): void {
    $entry = protectEntryFakeEntry(protected: false, status: 'private');
    $request = protectEntryRequestWithoutEntryParameter('http://localhost/secret-page');

    Data::shouldReceive('findByRequestUrl')->andReturn($entry);
    protectEntryActingAs(super: true);

    $nextCalled = false;
    $response = protectEntryMiddleware()->handle($request, function () use (&$nextCalled): ResponseFactory|Response {
        $nextCalled = true;

        return response('PRIVATE BODY');
    });

    expect($nextCalled)->toBeTrue();
    $body = $response->getContent();
    expect(is_string($body) ? $body : '')->toContain('PRIVATE BODY');
});

it('serves a private entry to an editor who can publish the collection', function (): void {
    $entry = protectEntryFakeEntry(protected: false, status: 'private', collectionHandle: 'posts');
    $request = protectEntryRequestWithoutEntryParameter('http://localhost/secret-page');

    Data::shouldReceive('findByRequestUrl')->andReturn($entry);
    protectEntryActingAs(super: false, permissions: ['publish posts entries']);

    $nextCalled = false;
    protectEntryMiddleware()->handle($request, function () use (&$nextCalled): ResponseFactory|Response {
        $nextCalled = true;

        return response('PRIVATE BODY');
    });

    expect($nextCalled)->toBeTrue();
});

it('404s a private entry for a contributor who can edit but not publish the collection', function (): void {
    // The `contributor` role holds view/edit (to author drafts) but no publish, so
    // it must not read others' private entries: private is admins/editors only (UAMS-Web/uams-statamic-archive#223).
    $entry = protectEntryFakeEntry(protected: false, status: 'private', collectionHandle: 'posts');
    $request = protectEntryRequestWithoutEntryParameter('http://localhost/secret-page');

    Data::shouldReceive('findByRequestUrl')->andReturn($entry);
    protectEntryActingAs(super: false, permissions: ['view posts entries', 'edit posts entries']);

    expect(fn (): Symfony\Component\HttpFoundation\Response => protectEntryMiddleware()->handle($request, fn (): ResponseFactory|Response => response('PRIVATE BODY')))
        ->toThrow(NotFoundHttpException::class);
});

it('uses the route entry parameter without the url fallback', function (): void {
    $entry = protectEntryFakeEntry(protected: true);

    $route = Mockery::mock(Route::class);
    $route->shouldReceive('parameter')->with('entry')->andReturn($entry);
    $request = Request::create('http://localhost/entries/secret');
    $request->setRouteResolver(fn () => $route);

    Data::shouldReceive('findByRequestUrl')->never();

    $nextCalled = false;
    $response = protectEntryMiddleware()->handle($request, function () use (&$nextCalled): ResponseFactory|Response {
        $nextCalled = true;

        return response('PROTECTED BODY');
    });

    expect($nextCalled)->toBeFalse();

    $body = $response->getContent();
    $body = is_string($body) ? $body : '';

    expect($body)->toContain('Password Required');
});

it('marks a private entry served to a privileged user as uncacheable', function (): void {
    // The static cache keys on the URL alone and runs before this middleware, so
    // an unmarked 200 for a super user would be stored and served to guests.
    $entry = protectEntryFakeEntry(protected: false, status: 'private');
    $request = protectEntryRequestWithoutEntryParameter('http://localhost/secret-page');

    Data::shouldReceive('findByRequestUrl')->andReturn($entry);
    protectEntryActingAs(super: true);

    $response = protectEntryMiddleware()->handle($request, fn (): ResponseFactory|Response => response('PRIVATE BODY'));

    expect($response->headers->get('X-Statamic-Private'))->toBe('true');
    expect($response->headers->has('X-Statamic-Protected'))->toBeFalse();
});

it('leaves an unprotected entry response without the cache-skip headers', function (): void {
    $entry = protectEntryFakeEntry(protected: false, status: 'published');
    $request = protectEntryRequestWithoutEntryParameter('http://localhost/about');

    Data::shouldReceive('findByRequestUrl')->andReturn($entry);

    $response = protectEntryMiddleware()->handle($request, fn (): ResponseFactory|Response => response('PUBLIC BODY'));

    expect($response->headers->has('X-Statamic-Private'))->toBeFalse();
    expect($response->headers->has('X-Statamic-Protected'))->toBeFalse();
});

it('carries the private header on the 404 so a half-measure cache cannot pin it', function (): void {
    $entry = protectEntryFakeEntry(protected: false, status: 'private');
    $request = protectEntryRequestWithoutEntryParameter('http://localhost/secret-page');

    Data::shouldReceive('findByRequestUrl')->andReturn($entry);
    protectEntryActingAs(super: null);

    try {
        protectEntryMiddleware()->handle($request, fn (): ResponseFactory|Response => response('PRIVATE BODY'));
    } catch (NotFoundHttpException $notFoundHttpException) {
        expect($notFoundHttpException->getHeaders())->toHaveKey('X-Statamic-Private');
        expect($notFoundHttpException->getHeaders()['X-Statamic-Private'])->toBe('true');

        return;
    }

    throw new RuntimeException('The private entry was served to a guest.');
});

it('marks the password prompt as uncacheable', function (): void {
    $entry = protectEntryFakeEntry(protected: true);
    $request = protectEntryRequestWithoutEntryParameter('http://localhost/2024/01/01/secret');

    Data::shouldReceive('findByRequestUrl')->andReturn($entry);

    $response = protectEntryMiddleware()->handle($request, fn (): ResponseFactory|Response => response('PROTECTED BODY'));

    expect($response->headers->get('X-Statamic-Protected'))->toBe('true');
    expect($response->headers->has('X-Statamic-Private'))->toBeFalse();
});

it('marks unlocked protected content as uncacheable', function (): void {
    // One visitor's unlock must not warm a cache every later visitor reads.
    $entry = protectEntryFakeEntry(protected: true, id: 'entry-unlocked');
    $request = protectEntryRequestWithoutEntryParameter('http://localhost/2024/01/01/secret');

    Data::shouldReceive('findByRequestUrl')->andReturn($entry);
    Session::put('entry_password_verified_entry-unlocked', true);

    $response = protectEntryMiddleware()->handle($request, fn (): ResponseFactory|Response => response('PROTECTED BODY'));

    expect($response->headers->get('X-Statamic-Protected'))->toBe('true');
    expect($response->headers->has('X-Statamic-Private'))->toBeFalse();
});

it('marks a private, password-protected entry with both headers once unlocked', function (): void {
    $entry = protectEntryFakeEntry(protected: true, id: 'entry-both', status: 'private');
    $request = protectEntryRequestWithoutEntryParameter('http://localhost/secret-page');

    Data::shouldReceive('findByRequestUrl')->andReturn($entry);
    protectEntryActingAs(super: true);
    Session::put('entry_password_verified_entry-both', true);

    $response = protectEntryMiddleware()->handle($request, fn (): ResponseFactory|Response => response('PRIVATE PROTECTED BODY'));

    expect($response->headers->get('X-Statamic-Private'))->toBe('true');
    expect($response->headers->get('X-Statamic-Protected'))->toBe('true');
});
