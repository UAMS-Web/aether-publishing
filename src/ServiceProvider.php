<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Publishing;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use Statamic\Entries\Entry;
use Statamic\Events\EntryBlueprintFound;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Collection;
use Statamic\Http\Middleware\StacheLock;
use Statamic\Providers\AddonServiceProvider;
use Statamic\Statamic;
use UAMSWeb\Aether\Publishing\Http\Middleware\MarkProtectedEntryUncacheable;
use UAMSWeb\Aether\Publishing\Http\Middleware\ProtectEntry;
use UAMSWeb\Aether\Publishing\Jobs\ApplyScheduledPublishing;
use UAMSWeb\Aether\Publishing\Listeners\AddScheduleStatusField;
use UAMSWeb\Aether\Publishing\Listeners\RevertPublisherOnlyChanges;
use UAMSWeb\Aether\Publishing\Support\Entries\EntryAccess;
use UAMSWeb\Aether\Publishing\Support\Entries\ScheduleStatus;

/**
 * Service provider for the add-on.
 *
 * The host application discovers it through `extra.laravel.providers` in
 * `composer.json`. It registers the publishing listener and the entry access gate,
 * schedules the job that applies scheduled publishing, and merges and publishes the
 * `scheduled_publishing` configuration.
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
     * Register the listeners and merge the configuration before Statamic boots the add-on.
     *
     * The listener that puts back a schedule a non-publisher changed, and the one that adds the
     * Schedule field, are named in `$listen` here, and only here: {@see autoloadFilesFromFolder()} switches Statamic's discovery of
     * `src/Listeners` off, so the registration is explicit and happens once. The configuration keeps the
     * `scheduled_publishing` name it has in the site, so Statamic's own merge of `config/<handle>.php`
     * is not used, and the merge happens here because the schedule reads it before `bootAddon()` runs.
     */
    public function register(): void
    {
        $this->listen = [
            EntrySaving::class => [RevertPublisherOnlyChanges::class],
            EntryBlueprintFound::class => [AddScheduleStatusField::class],
        ];

        $this->mergeConfigFrom(__DIR__.'/../config/scheduled_publishing.php', 'scheduled_publishing');

        // One per request, so a menu that asks about many entries resolves the suppliers once
        $this->app->scoped(EntryAccess::class);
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

        // Describe each scheduled entry's schedule in the Control Panel
        $this->bootScheduleStatus();

        // Gate every frontend request
        $this->bootAccessGate();
    }

    /**
     * Compute the Schedule field's value on every scheduled collection.
     *
     * Every provider has run `register()` by now, which is where a collection is registered.
     */
    private function bootScheduleStatus(): void
    {
        $status = new ScheduleStatus;

        foreach ($this->app->make(ScheduledPublishingCollections::class)->all() as $collection) {
            Collection::computed(
                $collection,
                AddScheduleStatusField::FIELD,
                fn (Entry $entry, mixed $_stored): ?string => $status->describe($entry),
            );
        }
    }

    /**
     * Put the entry access gate on the `statamic.web` group.
     *
     * The gate goes ahead of Statamic's own middleware, so it refuses or prompts before the
     * static cache could serve a stored copy, and after anything the host put at the front of
     * the group, such as its redirects. `$middlewareGroups` can only append, which would put
     * the gate behind the cache, so the group is rewritten here. The marker goes at the end,
     * inside the cache, where it can set the headers the cache reads before it stores a page.
     */
    private function bootAccessGate(): void
    {
        $router = $this->app->make(Router::class);
        $group = array_values(Arr::wrap($router->getMiddlewareGroups()['statamic.web'] ?? []));

        // Leave a gate that is already in place where it is
        // Equivalent: the group holds class names, so a loose match finds the same entries
        // @pest-mutate-ignore: TrueToFalse
        if (! \in_array(ProtectEntry::class, $group, true)) {
            // Statamic's first middleware; without it the gate goes to the front
            $position = array_search(StacheLock::class, $group, true);
            array_splice($group, $position === false ? 0 : $position, 0, ProtectEntry::class);
            $router->middlewareGroup('statamic.web', $group);
        }

        $router->pushMiddlewareToGroup('statamic.web', MarkProtectedEntryUncacheable::class);

        // Resolving the kernel here would itself overwrite the router, so only an already
        // resolved one, as in an HTTP request, is changed
        if ($this->app->resolved(HttpKernel::class)) {
            $this->keepGateThroughKernelSync($router, $this->app->make(HttpKernel::class));
        }
    }

    /**
     * Copy the router's groups into the HTTP kernel when the kernel owns `statamic.web`.
     *
     * A host that appends to the group in `bootstrap/app.php` makes the kernel own it, and any
     * later change to a kernel group copies the kernel's groups over the router's. Without this
     * the next such change would drop the gate, and an editors-only entry would be served.
     */
    private function keepGateThroughKernelSync(Router $router, HttpKernel $kernel): void
    {
        if (! $kernel instanceof Kernel || ! \array_key_exists('statamic.web', $kernel->getMiddlewareGroups())) {
            return;
        }

        // Read the router before either setter runs, because each one overwrites it
        $routerGroups = $router->getMiddlewareGroups();
        $priority = $router->middlewarePriority;
        $groups = [];

        foreach ($kernel->getMiddlewareGroups() as $name => $middleware) {
            $groups[$name] = $routerGroups[$name] ?? $middleware;
        }

        $kernel->setMiddlewareGroups($groups);
        $kernel->setMiddlewarePriority($priority);
    }

    /**
     * List the classes Statamic would discover in a folder of the add-on, except listeners.
     *
     * Statamic registers every class in `src/Listeners` that has a `handle()` method. This add-on
     * names its listeners in `$listen` instead, so the host's own registration of the same class
     * cannot be mistaken for the add-on's, and another listener added to the folder is not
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
