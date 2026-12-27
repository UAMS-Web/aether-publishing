<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\View;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use UAMSWeb\Aether\Publishing\Http\Middleware\ProtectEntry;
use UAMSWeb\Aether\Publishing\Support\Entries\Restriction;

/**
 * End-to-end coverage that the cache-skip headers {@see ProtectEntry} sets reach
 * the response Statamic's static cache inspects, through the frontend route and,
 * for the refused private entry, through Laravel's exception rendering.
 *
 * The mock-based ProtectEntryTest reads the headers off the exception the
 * middleware throws; this drives a real request at a real entry so a handler that
 * dropped `abort()`'s headers, or a middleware order that rendered the 404 before
 * the gate, would show here.
 *
 * @covers \UAMSWeb\Aether\Publishing\Http\Middleware\ProtectEntry
 *
 * @command  vendor/bin/pest tests/Integration/Gate/ProtectEntryStaticCacheHeadersTest.php
 */
beforeEach(function (): void {
    Queue::fake();

    // The 404 template queries these collections; empty ones let it render in the
    // isolated Stache, as the page-builder render guard seeds them.
    foreach (['pages', 'posts', 'people', 'knowledge_bases'] as $handle) {
        Collection::make($handle)->save();
    }

    /** @var Statamic\Entries\Collection $collection */
    $collection = Collection::make('cache_probe');
    $collection->sites(['default']);
    $collection->routes('{slug}');
    $collection->save();
});

/**
 * Persist a published entry at `/{slug}` of the given site, with the given gate fields.
 *
 * @param  array<string, mixed>  $data
 */
function cacheProbeEntry(string $slug, array $data, string $site = 'default'): void
{
    /** @var Entry $entry */
    $entry = EntryFacade::make();
    $entry->collection('cache_probe');
    $entry->id('cache-probe-'.$slug);
    $entry->slug($slug);
    $entry->locale($site);
    $entry->published(true);
    $entry->data(['title' => 'Probe '.$slug] + $data);
    $entry->saveQuietly();
}

it('sends the private header with the 404 a guest gets for a private entry', function (): void {
    cacheProbeEntry('private-probe', ['editors_only' => true]);

    $response = $this->get('/private-probe');

    $response->assertNotFound();
    $response->assertHeader('X-Statamic-Private', 'true');
});

it('sends the protected header with the password prompt', function (): void {
    cacheProbeEntry('locked-probe', ['password_protected' => true]);

    $response = $this->get('/locked-probe');

    $response->assertOk();
    $response->assertHeader('X-Statamic-Protected', 'true');
    $response->assertSee('Password Required');
});

/**
 * Give the probe collection an English site at `/` and a Spanish one at `/health/`.
 *
 * Two languages, so a page that named the default site's language on every site would fail.
 */
function cacheProbeSites(): void
{
    // Without multisite, Statamic keeps every collection on the default site alone
    config(['statamic.editions.pro' => true, 'statamic.system.multisite' => true]);

    Site::setSites([
        'default' => ['name' => 'Default', 'url' => '/', 'locale' => 'en_US'],
        'health' => ['name' => 'Health', 'url' => '/health/', 'locale' => 'es_US'],
    ]);

    /** @var Statamic\Entries\Collection $collection */
    $collection = Collection::findByHandle('cache_probe');
    $collection->sites(['default', 'health']);
    $collection->save();
}

it('names the language of the site the shipped password prompt is shown on', function (string $site, string $url, string $language): void {
    cacheProbeSites();
    cacheProbeEntry('language-probe', ['password_protected' => true], $site);

    $this->get($url)
        ->assertOk()
        ->assertSee('Password Required')
        ->assertSee('<html lang="'.$language.'">', false);
})->with([
    'en_US' => ['default', '/language-probe', 'en'],
    'es_US' => ['health', '/health/language-probe', 'es'],
]);

it('names the language of the site the shipped restricted page is shown on', function (string $site, string $url, string $language): void {
    cacheProbeSites();
    cacheProbeEntry('language-probe', [], $site);
    supplyRestrictions(['cache-probe-language-probe' => new Restriction]);

    $this->get($url)
        ->assertForbidden()
        ->assertSee('Restricted Content')
        ->assertSee('<html lang="'.$language.'">', false);
})->with([
    'en_US' => ['default', '/language-probe', 'en'],
    'es_US' => ['health', '/health/language-probe', 'es'],
]);

it("shows the host's password prompt view when the host has one", function (): void {
    cacheProbeEntry('own-view-probe', ['password_protected' => true]);

    File::ensureDirectoryExists($this->fakeStacheDirectory.'/views');
    File::put($this->fakeStacheDirectory.'/views/password_prompt.blade.php', 'THE HOST PROMPT');
    View::addLocation($this->fakeStacheDirectory.'/views');

    $this->get('/own-view-probe')->assertOk()->assertSee('THE HOST PROMPT')->assertDontSee('Password Required');
});
