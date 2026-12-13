<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Publishing\Tests\Feature;

use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Statamic\Contracts\Auth\User;
use Statamic\Entries\Entry as EntryModel;
use Statamic\Facades\Blink;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Path;
use Statamic\Facades\Stache;
use Statamic\Facades\User as UserFacade;
use Tests\TestCase;
use UAMSWeb\Aether\Publishing\Jobs\ApplyScheduledPublishing;

/**
 * The publishing workflow the add-on's provider wires, exercised in a host.
 *
 * The host boots the add-on through `extra.laravel.providers`, so nothing here registers the
 * listener or the schedule by hand: a save in each collection that takes part must reach the
 * listener the provider registered, and the host's scheduler must carry the job. Entries and
 * blueprints go to throwaway directories, so a run writes nothing the host reads later.
 *
 * @covers \UAMSWeb\Aether\Publishing\ServiceProvider
 *
 * @command  php artisan test vendor/uams-web/aether-publishing/tests/Feature/HostAppliesPublishingWorkflowTest.php
 */
final class HostAppliesPublishingWorkflowTest extends TestCase
{
    /**
     * The collections that take part, each with the blueprint handle its entries use.
     *
     * @var array<string, string>
     */
    private const array COLLECTIONS = ['people' => 'person', 'pages' => 'basic_page'];

    private string $fakeStacheDirectory;

    private string $fakeBlueprintDirectory;

    private string $originalBlueprintDirectory;

    /**
     * Point the Stache and the blueprints at throwaway directories and create the collections.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // Record (don't serialize) queued EntrySaved listeners
        Queue::fake();

        config([
            'cache.stores.stache_isolated' => ['driver' => 'array', 'serialize' => true],
            'statamic.stache.cache_store' => 'stache_isolated',
            'statamic.stache.watcher' => false,
            'statamic.stache.lock.enabled' => false,
        ]);

        // Root every store under a directory of this run's own
        $this->fakeStacheDirectory = Path::tidy(storage_path('framework/testing/stache/'.uniqid('', true)));
        File::ensureDirectoryExists($this->fakeStacheDirectory);

        Stache::stores()->each(function ($store): void {
            $store->directory($this->fakeStacheDirectory.'/'.Path::makeRelative($store->directory()));
        });

        $this->originalBlueprintDirectory = Blueprint::directory();
        $this->fakeBlueprintDirectory = storage_path('framework/testing/blueprints/'.uniqid('', true));
        Blueprint::setDirectory($this->fakeBlueprintDirectory);

        Stache::clear();
        Blink::flush();

        foreach (self::COLLECTIONS as $handle => $blueprintHandle) {
            // Undated, as the collections that take part are
            Collection::make($handle)->save();

            /** @var \Statamic\Fields\Blueprint $blueprint */
            $blueprint = Blueprint::makeFromFields([
                'title' => ['type' => 'text'],
                'publish_at' => ['type' => 'date', 'time_enabled' => true, 'localizable' => false],
            ]);
            $blueprint->setHandle($blueprintHandle);
            $blueprint->setNamespace('collections.'.$handle);
            $blueprint->save();
        }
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

    /**
     * The listener the provider registered runs on a save in each collection that takes part.
     */
    public function test_a_save_in_each_collection_reaches_the_listener(): void
    {
        // Someone who may not publish anything, so the listener puts their schedule back
        $user = Mockery::mock(User::class);
        $user->shouldReceive('isSuper')->andReturn(false);
        $user->shouldReceive('hasPermission')->andReturn(false);
        $user->shouldReceive('id')->andReturn('non-publisher');
        UserFacade::shouldReceive('current')->andReturn($user);

        foreach (self::COLLECTIONS as $collection => $blueprintHandle) {
            /** @var EntryModel $entry */
            $entry = Entry::make();
            $entry->collection($collection);
            $entry->blueprint($blueprintHandle);
            $entry->slug($collection.'-scheduled');
            $entry->data(['title' => ucfirst($collection), 'publish_at' => '2030-01-01 09:00']);
            $entry->save();

            $this->assertNull($entry->get('publish_at'), $collection);
        }
    }

    /**
     * The host's scheduler carries the job once, on the configured cron.
     */
    public function test_the_host_schedules_the_job(): void
    {
        // Find the job among the host's scheduled events
        $events = array_values(array_filter(
            app(Schedule::class)->events(),
            fn (ScheduledEvent $event): bool => $event->description === ApplyScheduledPublishing::class,
        ));

        // Expect one event, on the cron the merged config names
        $this->assertCount(1, $events);
        $this->assertSame(config('scheduled_publishing.schedule.cron'), $events[0]->expression);
    }
}
