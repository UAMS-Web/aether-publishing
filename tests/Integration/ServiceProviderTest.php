<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event as Events;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Addon;
use Statamic\Http\Middleware\StacheLock;
use Statamic\Statamic;
use Statamic\StaticCaching\Middleware\Cache;
use UAMSWeb\Aether\Publishing\Http\Middleware\MarkProtectedEntryUncacheable;
use UAMSWeb\Aether\Publishing\Http\Middleware\ProtectEntry;
use UAMSWeb\Aether\Publishing\Jobs\ApplyScheduledPublishing;
use UAMSWeb\Aether\Publishing\Listeners\RevertScheduleFromNonPublisher;
use UAMSWeb\Aether\Publishing\ServiceProvider;
use UAMSWeb\Aether\Publishing\Tags\CanViewPrivateEntry;

/**
 * The add-on boots inside a minimal Statamic.
 *
 * @command  vendor/bin/pest tests/Integration/ServiceProviderTest.php
 */

/**
 * The `statamic.web` group as the router holds it.
 *
 * @return list<mixed>
 */
function frontendGroup(): array
{
    return array_values(Arr::wrap(app(Router::class)->getMiddlewareGroups()['statamic.web'] ?? []));
}

/**
 * The add-on's booted provider.
 */
function bootedPublishingProvider(): ServiceProvider
{
    return mustBe(ServiceProvider::class, app()->getProvider(ServiceProvider::class), 'the add-on provider');
}
it('is discovered by Statamic as an add-on', function (): void {
    // Expect the add-on among those Statamic booted
    expect(Addon::all()->map->package()->all())->toContain('uams-web/aether-publishing');
});

it('publishes its config file under the tag the README names', function (): void {
    // Read the paths published under the config tag
    $paths = ServiceProvider::pathsToPublish(null, 'aether-publishing-config');

    // Expect the package config to publish to the app's config directory
    expect(array_map(realpath(...), array_keys($paths)))->toBe([realpath(__DIR__.'/../../config/scheduled_publishing.php')])
        ->and(array_values($paths))->toBe([config_path('scheduled_publishing.php')]);
});

it('merges its config under the name the site uses, with the keys unchanged', function (): void {
    // Read the merged config
    $config = config('scheduled_publishing');

    // Expect the two keys the site reads, and their defaults
    expect($config)->toBe(['schedule' => ['enabled' => true, 'cron' => '*/15 * * * *']]);
});

it('registers the publishing listener on EntrySaving exactly once', function (): void {
    // Count the registered listeners that resolve to the publishing listener
    $count = count(array_filter(
        Arr::wrap(Events::getRawListeners()[EntrySaving::class] ?? []),
        fn (mixed $listener): bool => $listener === RevertScheduleFromNonPublisher::class,
    ));

    // Expect it registered, and not twice
    expect($count)->toBe(1);
});

it('schedules the job on the configured cron in the Control Panel time zone', function (): void {
    // Find the job among the scheduled events
    $events = collect(app(Schedule::class)->events())
        ->filter(fn (Event $event): bool => $event->description === ApplyScheduledPublishing::class);

    // Expect one event, on the default cron, in the display time zone
    expect($events)->toHaveCount(1);

    $event = $events->sole();
    expect($event->expression)->toBe('*/15 * * * *');
    expect($event->timezone)->toBe(Statamic::displayTimezone());
});

it('schedules nothing while the schedule is disabled', function (): void {
    // Switch the schedule off and ask the provider to schedule onto a fresh schedule
    config(['scheduled_publishing.schedule.enabled' => false]);
    $schedule = new Schedule;
    (fn () => $this->schedule($schedule))->call(new ServiceProvider(app()));

    // Expect no event
    expect($schedule->events())->toBe([]);
});

it('schedules the job on the cron the config names', function (): void {
    // Name another cron and ask the provider to schedule onto a fresh schedule
    config(['scheduled_publishing.schedule.cron' => '0 6 * * *']);
    $schedule = new Schedule;
    (fn () => $this->schedule($schedule))->call(new ServiceProvider(app()));

    // Expect the one event on that cron
    expect($schedule->events())->toHaveCount(1);
    expect($schedule->events()[0]->expression)->toBe('0 6 * * *');
});

it('leaves the discovery of listeners off and the discovery of other folders on', function (): void {
    // Forget what the booted provider discovered, then ask a fresh provider about two folders
    app()->instance('statamic.autoloaded-addon-classes', collect());
    $provider = new ServiceProvider(app());
    $discover = fn (string $folder): array => (fn (): array => $this->autoloadFilesFromFolder($folder))->call($provider);

    // Expect no listener, and the job class the `Jobs` folder holds
    expect($discover('Listeners'))->toBe([])
        ->and($discover('Jobs'))->toBe([ApplyScheduledPublishing::class]);
});

it("puts the access gate ahead of Statamic's frontend middleware and the marker after its cache", function (): void {
    // Read the frontend group as the router holds it
    $group = frontendGroup();
    $gate = array_search(ProtectEntry::class, $group, true);
    $first = array_search(StacheLock::class, $group, true);
    $cache = array_search(Cache::class, $group, true);
    $marker = array_search(MarkProtectedEntryUncacheable::class, $group, true);

    // Expect each once, in the order the static cache depends on
    expect($gate)->toBeInt()
        ->and($first)->toBeInt()
        ->and($cache)->toBeInt()
        ->and($marker)->toBeInt()
        ->and($gate < $first)->toBeTrue()
        ->and($marker > $cache)->toBeTrue()
        ->and(array_keys($group, ProtectEntry::class, true))->toHaveCount(1);
});

it('leaves one gate where it is when the add-on boots again', function (): void {
    $before = array_search(ProtectEntry::class, frontendGroup(), true);

    bootedPublishingProvider()->bootAddon();

    $group = frontendGroup();

    expect(array_search(ProtectEntry::class, $group, true))->toBe($before)
        ->and(array_keys($group, ProtectEntry::class, true))->toHaveCount(1);
});

it("puts the gate at the front of a group that holds none of Statamic's middleware", function (): void {
    $router = app(Router::class);
    $router->middlewareGroup('statamic.web', ['host.redirects', Cache::class]);

    bootedPublishingProvider()->bootAddon();

    expect(frontendGroup())
        ->toBe([ProtectEntry::class, 'host.redirects', Cache::class, MarkProtectedEntryUncacheable::class]);
});

it('registers the tag the navigation templates read', function (): void {
    expect(app('statamic.tags')->get('can_view_private_entry'))->toBe(CanViewPrivateEntry::class);
});

it('puts the gate behind middleware a host placed ahead of Statamic', function (): void {
    $router = app(Router::class);
    $router->middlewareGroup('statamic.web', ['host.redirects', StacheLock::class, Cache::class]);

    bootedPublishingProvider()->bootAddon();

    expect(frontendGroup())
        ->toBe(['host.redirects', ProtectEntry::class, StacheLock::class, Cache::class, MarkProtectedEntryUncacheable::class]);
});

it('keeps the gate when the HTTP kernel copies its groups onto the router again', function (): void {
    // A host that appends to `statamic.web` in `bootstrap/app.php` makes the kernel own the group
    $kernel = mustBe(Kernel::class, app(HttpKernel::class), 'the HTTP kernel');
    $kernel->setMiddlewareGroups(['statamic.web' => ['host.redirects']] + $kernel->getMiddlewareGroups());

    app(Router::class)->middlewareGroup('statamic.web', ['host.redirects', StacheLock::class, Cache::class]);

    bootedPublishingProvider()->bootAddon();

    // Another package changes a kernel group after the add-on booted
    $kernel->appendMiddlewareToGroup('statamic.web', 'host.late');

    expect(frontendGroup())->toBe([
        'host.redirects', ProtectEntry::class, StacheLock::class, Cache::class, MarkProtectedEntryUncacheable::class, 'host.late',
    ]);
});

it('places the gate by position when the group has gaps in its keys', function (): void {
    // A host that filtered the group leaves keys that are not positions
    app(Router::class)->middlewareGroup('statamic.web', [3 => 'host.redirects', 7 => StacheLock::class, 9 => Cache::class]);

    bootedPublishingProvider()->bootAddon();

    expect(frontendGroup())
        ->toBe(['host.redirects', ProtectEntry::class, StacheLock::class, Cache::class, MarkProtectedEntryUncacheable::class]);
});

it('leaves the HTTP kernel alone when it does not own the frontend group', function (): void {
    $kernel = mustBe(Kernel::class, app(HttpKernel::class), 'the HTTP kernel');
    $groups = $kernel->getMiddlewareGroups();
    unset($groups['statamic.web']);
    $kernel->setMiddlewareGroups($groups);

    // Present on the router alone, so a copy into the kernel would show
    app(Router::class)->pushMiddlewareToGroup('web', 'router.only');

    bootedPublishingProvider()->bootAddon();

    expect($kernel->getMiddlewareGroups())->toBe($groups);
});

it("boots when the HTTP kernel is not Laravel's own", function (): void {
    app()->instance(HttpKernel::class, Mockery::mock(HttpKernel::class));
    app(HttpKernel::class);

    bootedPublishingProvider()->bootAddon();

    expect(frontendGroup())->toContain(ProtectEntry::class);
});

it("keeps the router's middleware priority when it copies the groups into the kernel", function (): void {
    $kernel = mustBe(Kernel::class, app(HttpKernel::class), 'the HTTP kernel');
    $kernel->setMiddlewareGroups(['statamic.web' => []] + $kernel->getMiddlewareGroups());
    app(Router::class)->middlewarePriority[] = 'router.only';

    bootedPublishingProvider()->bootAddon();

    expect(app(Router::class)->middlewarePriority)->toContain('router.only');
});
