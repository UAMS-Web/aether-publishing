<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Publishing;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Arr;
use Statamic\Events\EntrySaving;
use Statamic\Providers\AddonServiceProvider;
use Statamic\Statamic;
use UAMSWeb\Aether\Publishing\Jobs\ApplyScheduledPublishing;
use UAMSWeb\Aether\Publishing\Listeners\SyncEntryPublishedStatus;

/**
 * Service provider for the add-on.
 *
 * The host application discovers it through `extra.laravel.providers` in
 * `composer.json`. It registers the publishing listener, schedules the job that
 * applies scheduled publishing, and merges and publishes the `scheduled_publishing`
 * configuration.
 */
class ServiceProvider extends AddonServiceProvider
{
    /**
     * The Vite build of the Control Panel assets. `input` and `publicDirectory`
     * must match `vite.config.js`; the built files are committed under
     * `resources/dist`.
     *
     * @var array{input: list<string>, publicDirectory: string}
     */
    // A property default holds no executable line, so coverage reports each item as uncovered
    // although tests/Unit/ViteBuildTest.php pins the whole array against vite.config.js.
    // The one marker below removes all four item mutants, for that one reason.
    // check-mutate-ignore-breadth reports a marker that removes more than one, so it is recorded
    // in tests/mutate-ignore-breadth.baseline.json; remove that entry when the marker goes.
    // @pest-mutate-ignore: RemoveArrayItem
    protected $vite = [
        'input' => [
            'resources/js/cp.js',
            'resources/css/cp.css',
        ],
        'publicDirectory' => 'resources/dist',
    ];

    /**
     * The listener that keeps `published` in step with `status_and_visibility`.
     *
     * Registered here, and only here: {@see autoloadFilesFromFolder()} switches Statamic's discovery
     * of `src/Listeners` off, so the registration is explicit and happens once.
     *
     * @var array<class-string, list<class-string>>
     */
    protected $listen = [
        EntrySaving::class => [SyncEntryPublishedStatus::class],
    ];

    /**
     * Whether Statamic merges `config/<handle>.php`; off, because the configuration keeps the
     * `scheduled_publishing` name it has in the site and is merged in `register()`.
     *
     * @var bool
     */
    protected $config = false;

    /**
     * Merge the configuration before Statamic boots the add-on, so the schedule reads it.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/scheduled_publishing.php', 'scheduled_publishing');
    }

    /**
     * Boot the add-on once Statamic has booted.
     */
    public function bootAddon(): void
    {
        // Publish the configuration under the tag the README names
        $this->publishes([
            __DIR__.'/../config/scheduled_publishing.php' => config_path('scheduled_publishing.php'),
        ], 'aether-publishing-config');
    }

    /**
     * List the classes Statamic would discover in a folder of the add-on, except listeners.
     *
     * Statamic registers every class in `src/Listeners` that has a `handle()` method. This add-on
     * names its listener in `$listen` instead, so the host's own registration of the same class
     * cannot be mistaken for the add-on's, and a second listener added to the folder is not
     * registered by accident.
     *
     * @param  string  $folder  The folder under the add-on's `src`.
     * @param  class-string|null  $requiredClass  The class a discovered class must extend.
     * @return array<mixed> The class names to register.
     */
    protected function autoloadFilesFromFolder($folder, $requiredClass = null): array
    {
        // Leave listeners to `$listen`
        if ($folder === 'Listeners') {
            return [];
        }

        return Arr::wrap(parent::autoloadFilesFromFolder($folder, $requiredClass));
    }

    /**
     * Schedule the job that applies scheduled publishing.
     *
     * The cron expression is read in the zone the Control Panel shows the schedule fields in.
     */
    protected function schedule(Schedule $schedule): void
    {
        // An environment can carry the code without the schedule
        if (! config()->boolean('scheduled_publishing.schedule.enabled')) {
            return;
        }

        $schedule->job(new ApplyScheduledPublishing)
            ->cron(config()->string('scheduled_publishing.schedule.cron'))
            ->timezone(Statamic::displayTimezone());
    }
}
