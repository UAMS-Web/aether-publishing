<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Publishing\Tests;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Blink;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Path;
use Statamic\Facades\Site;
use Statamic\Facades\Stache;
use Statamic\Support\Str;
use UAMSWeb\Aether\Publishing\Listeners\SyncEntryPublishedStatus;

/**
 * Base class for tests that save real entries.
 *
 * Entries persist to a throwaway Stache and blueprints to a throwaway directory per worker, so a
 * test never writes content or blueprints anywhere a later test or a host would read them. The
 * `EntrySaving` listener is registered here, because the service provider does not register it
 * yet (UAMS-Web/aether-publishing#15); that ticket moves the registration into the provider and
 * removes it from here.
 */
abstract class StacheIsolatedTestCase extends TestCase
{
    /**
     * The throwaway directory the Stache is pointed at.
     */
    protected string $fakeStacheDirectory;

    /**
     * The throwaway directory blueprints are saved to.
     */
    protected string $fakeBlueprintDirectory;

    private string $originalBlueprintDirectory;

    /**
     * Point the Stache and the blueprints at throwaway directories and register the listener.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // Keep the Stache's cache in memory, so no run reads another's
        config([
            'cache.stores.stache_isolated' => ['driver' => 'array', 'serialize' => true],
            'statamic.stache.cache_store' => 'stache_isolated',
            'statamic.stache.watcher' => false,
            'statamic.stache.lock.enabled' => false,
        ]);

        // Point the Stache at a directory of this worker's own, so nothing is written to the repository
        $this->fakeStacheDirectory = storage_path('framework/testing/stache/'.uniqid('', true).'/dev-null');
        File::deleteDirectory($this->fakeStacheDirectory);
        File::ensureDirectoryExists(\dirname($this->fakeStacheDirectory));

        // Move each store under the throwaway directory; Statamic's own test case roots them under `tests/__fixtures__`
        Stache::stores()->each(function ($store): void {
            $relative = Str::after(Path::tidy($store->directory()), '/__fixtures__/');
            $store->directory($this->fakeStacheDirectory.'/'.$relative);
        });

        // Save blueprints to a directory of this worker's own
        $this->originalBlueprintDirectory = Blueprint::directory();
        $this->fakeBlueprintDirectory = storage_path('framework/testing/blueprints/'.uniqid('', true));
        File::deleteDirectory($this->fakeBlueprintDirectory);
        Blueprint::setDirectory($this->fakeBlueprintDirectory);

        // Give localization tests the sites the host defines for them
        Site::setSites([
            'default' => ['name' => 'Default', 'url' => '/', 'locale' => 'en_US', 'lang' => 'en_US'],
            'health' => ['name' => 'Health', 'url' => '/health/', 'locale' => 'en_US', 'lang' => 'en_US'],
            'health_nicu' => ['name' => 'NICU', 'url' => '/health/nicu/', 'locale' => 'en_US', 'lang' => 'en_US'],
        ]);

        Stache::clear();
        Blink::flush();

        // Reconcile `published` on save, as the host's listener list does
        // Drop the origin Blink cached for an entry before each save, so a localization saved by its
        // origin's save reads the origin as saved. Without it the lookup returns the copy cached before
        // the origin changed (UAMS-Web/aether-publishing#18). Registered first, so it runs before the listener.
        Event::listen(EntrySaving::class, function (EntrySaving $event): void {
            $id = $event->entry instanceof Entry ? $event->entry->id() : null;

            if (\is_string($id)) {
                Blink::forget('origin-Entry-'.$id);
            }
        });

        Event::listen(EntrySaving::class, SyncEntryPublishedStatus::class);
    }

    /**
     * Remove the throwaway directories and restore the blueprint directory.
     */
    protected function tearDown(): void
    {
        File::deleteDirectory($this->fakeStacheDirectory);

        Blueprint::setDirectory($this->originalBlueprintDirectory);
        File::deleteDirectory($this->fakeBlueprintDirectory);

        Stache::clear();

        parent::tearDown();
    }
}
