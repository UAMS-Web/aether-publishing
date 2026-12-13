<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Contracts\Auth\User;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\User as UserFacade;
use UAMSWeb\Aether\Publishing\Listeners\RevertScheduleFromNonPublisher;

/**
 * Who may set, change and clear `publish_at` and `unpublish_at` (UAMS-Web/uams-statamic-archive#2552).
 *
 * @command  vendor/bin/pest tests/Integration/Publishing/RevertScheduleFromNonPublisherTest.php
 */
uses(MockeryPHPUnitIntegration::class);

covers(RevertScheduleFromNonPublisher::class);

beforeEach(function (): void {
    // Record (don't serialize) queued EntrySaved listeners.
    Queue::fake();
    Collection::make('schedule_probe')->save();
});

/**
 * Fake the signed-in user with the given permissions.
 *
 * @param  list<string>  $permissions
 */
function scheduleActingAs(array $permissions = [], bool $super = false): void
{
    $user = Mockery::mock(User::class);
    $user->shouldReceive('isSuper')->andReturn($super);
    $user->shouldReceive('id')->andReturn('actor');
    $user->shouldReceive('hasPermission')->andReturnUsing(fn (string $p): bool => in_array($p, $permissions, true));
    UserFacade::shouldReceive('current')->andReturn($user);
}

/**
 * Persist an entry holding the given data, saved by nobody.
 *
 * @param  array<string, mixed>  $data
 */
function scheduleStoredEntry(string $slug, array $data = []): Entry
{
    /** @var Entry $entry */
    $entry = EntryFacade::make();
    $entry->collection('schedule_probe');
    $entry->slug($slug);
    $entry->data($data + ['title' => 'Probe '.$slug]);
    $entry->saveQuietly();
    $entry->syncOriginal();

    return $entry;
}

it('puts back a schedule changed by a user who cannot publish', function (string $field): void {
    $entry = scheduleStoredEntry('change-'.$field, [$field => '2026-07-01 09:00']);
    scheduleActingAs();

    $entry->set($field, '2026-06-01 09:00');
    $entry->save();

    expect($entry->get($field))->toBe('2026-07-01 09:00');
})->with(['publish_at', 'unpublish_at']);

it('removes a schedule a user who cannot publish adds', function (string $field): void {
    $entry = scheduleStoredEntry('add-'.$field);
    scheduleActingAs();

    $entry->set($field, '2026-06-01 09:00');
    $entry->save();

    expect($entry->has($field))->toBeFalse();
})->with(['publish_at', 'unpublish_at']);

it('lets a user who cannot publish withdraw a scheduled publish, but not a scheduled unpublish', function (): void {
    $entry = scheduleStoredEntry('withdraw', ['publish_at' => '2026-07-01 09:00', 'unpublish_at' => '2026-08-01 09:00']);
    scheduleActingAs();

    $entry->remove('publish_at');
    $entry->remove('unpublish_at');
    $entry->save();

    expect($entry->has('publish_at'))->toBeFalse()
        ->and($entry->get('unpublish_at'))->toBe('2026-08-01 09:00');
});

it('keeps a schedule set by someone who may publish', function (array $permissions, bool $super): void {
    /** @var list<string> $permissions */
    $entry = scheduleStoredEntry('allowed');
    scheduleActingAs($permissions, $super);

    $entry->set('publish_at', '2026-06-01 09:00');
    $entry->save();

    expect($entry->get('publish_at'))->toBe('2026-06-01 09:00');
})->with([
    'a publisher' => [['publish schedule_probe entries'], false],
    'a super user' => [[], true],
]);

it('keeps a schedule saved with no user, as an import saves', function (): void {
    $entry = scheduleStoredEntry('import');
    UserFacade::shouldReceive('current')->andReturn(null);

    $entry->set('publish_at', '2026-06-01 09:00');
    $entry->save();

    expect($entry->get('publish_at'))->toBe('2026-06-01 09:00');
});

it('leaves a schedule on an entry with no collection to withhold permission by', function (): void {
    scheduleActingAs();
    $entry = Mockery::mock(Entry::class);
    $entry->shouldReceive('get')->with('publish_at')->andReturn('2026-06-01 09:00');
    $entry->shouldReceive('get')->with('unpublish_at')->andReturn(null);
    $entry->shouldReceive('getOriginal')->andReturn(null);
    $entry->shouldReceive('collection')->andReturn(null);
    $entry->shouldNotReceive('remove', 'set');

    (new RevertScheduleFromNonPublisher)->handle(new EntrySaving(mustBe(Entry::class, $entry, 'the entry double')));
});
