<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Contracts\Auth\User;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\User as UserFacade;
use UAMSWeb\Aether\Publishing\Listeners\RevertPublisherOnlyChanges;

/**
 * Who may set, change and clear `publish_at` and `unpublish_at` (UAMS-Web/uams-statamic-archive#2552),
 * and who may turn `editors_only` off.
 *
 * @command  vendor/bin/pest tests/Integration/Publishing/RevertPublisherOnlyChangesTest.php
 */
uses(MockeryPHPUnitIntegration::class);

covers(RevertPublisherOnlyChanges::class);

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

    // Statamic's entry policy passes the current user back through the facade
    UserFacade::shouldReceive('fromUser')->andReturnArg(0);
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
    $entry->shouldReceive('origin')->andReturn(null);
    $entry->shouldReceive('value')->with('editors_only')->andReturn(null);
    $entry->shouldReceive('collection')->andReturn(null);
    $entry->shouldNotReceive('remove', 'set');

    (new RevertPublisherOnlyChanges)->handle(new EntrySaving(mustBe(Entry::class, $entry, 'the entry double')));
});

it('keeps editors_only on when someone who cannot publish turns it off', function (mixed $off): void {
    $entry = scheduleStoredEntry('restricted', ['editors_only' => true]);
    scheduleActingAs();

    $entry->set('editors_only', $off);
    $entry->save();

    expect($entry->get('editors_only'))->toBeTrue();
})->with(['off' => false, 'cleared' => null]);

it('lets someone who cannot publish turn editors_only on', function (): void {
    $entry = scheduleStoredEntry('hiding', ['editors_only' => false]);
    scheduleActingAs();

    $entry->set('editors_only', true);
    $entry->save();

    expect($entry->get('editors_only'))->toBeTrue();
});

it('lets a publisher turn editors_only off', function (): void {
    $entry = scheduleStoredEntry('released', ['editors_only' => true]);
    scheduleActingAs(['publish schedule_probe entries']);

    $entry->set('editors_only', false);
    $entry->save();

    expect($entry->get('editors_only'))->toBeFalse();
});

it("removes a localization's own switch that would lift its origin's restriction", function (): void {
    $origin = scheduleStoredEntry('localized', ['editors_only' => true]);

    /** @var Statamic\Entries\Collection $collection */
    $collection = $origin->collection();
    $collection->sites(['default', 'health']);
    $collection->save();

    /** @var Entry $localization */
    $localization = $origin->makeLocalization('health');
    $localization->saveQuietly();
    $localization->syncOriginal();
    scheduleActingAs();

    $localization->set('editors_only', false);
    $localization->save();

    expect($localization->has('editors_only'))->toBeFalse();
});

it('leaves the switch alone on an entry that was not restricted', function (): void {
    $entry = scheduleStoredEntry('never-restricted');
    scheduleActingAs();

    $entry->set('editors_only', false);
    $entry->save();

    expect($entry->has('editors_only'))->toBeTrue()
        ->and($entry->get('editors_only'))->toBeFalse();
});

/**
 * Persist an entry whose blueprint has an author field, written by the given user.
 *
 * @param  array<string, mixed>  $data
 */
function scheduleAuthoredEntry(string $slug, string $author, array $data = []): Entry
{
    $blueprint = Blueprint::makeFromFields(['author' => ['type' => 'users', 'max_items' => 1]]);
    $blueprint->setHandle('schedule_probe');
    $blueprint->setNamespace('collections.schedule_probe');
    $blueprint->save();

    return scheduleStoredEntry($slug, $data + ['author' => $author]);
}

it("puts back a schedule added to another author's entry by someone who may publish only their own", function (): void {
    $entry = scheduleAuthoredEntry('theirs', 'someone-else');
    scheduleActingAs(['publish schedule_probe entries']);

    $entry->set('publish_at', '2026-06-01 09:00');
    $entry->save();

    expect($entry->has('publish_at'))->toBeFalse();
});

it("keeps another author's entry restricted when someone who may publish only their own lifts it", function (): void {
    $entry = scheduleAuthoredEntry('theirs-restricted', 'someone-else', ['editors_only' => true]);
    scheduleActingAs(['publish schedule_probe entries']);

    $entry->set('editors_only', false);
    $entry->save();

    expect($entry->get('editors_only'))->toBeTrue();
});

it('judges by the stored author, so naming yourself in the same save changes nothing', function (): void {
    $entry = scheduleAuthoredEntry('taken', 'someone-else', ['editors_only' => true]);
    scheduleActingAs(['publish schedule_probe entries']);

    $entry->set('author', 'actor');
    $entry->set('editors_only', false);
    $entry->save();

    // The author change is Statamic's to allow; only the restriction comes back
    expect($entry->get('editors_only'))->toBeTrue()
        ->and($entry->get('author'))->toBe('actor');
});

it("lets someone who may publish other authors' entries schedule another author's", function (): void {
    $entry = scheduleAuthoredEntry('delegated', 'someone-else');
    scheduleActingAs(['publish other authors schedule_probe entries']);

    $entry->set('publish_at', '2026-06-01 09:00');
    $entry->save();

    expect($entry->get('publish_at'))->toBe('2026-06-01 09:00');
});

it('lets an author who may publish their own entries schedule one', function (): void {
    $entry = scheduleAuthoredEntry('mine', 'actor');
    scheduleActingAs(['publish schedule_probe entries']);

    $entry->set('publish_at', '2026-06-01 09:00');
    $entry->save();

    expect($entry->get('publish_at'))->toBe('2026-06-01 09:00');
});

it('judges a new entry by the author it is created with', function (): void {
    scheduleAuthoredEntry('seed', 'actor');
    scheduleActingAs(['publish schedule_probe entries']);

    /** @var Entry $entry */
    $entry = EntryFacade::make();
    $entry->collection('schedule_probe');
    $entry->slug('fresh');
    $entry->data(['title' => 'Fresh', 'author' => 'actor', 'publish_at' => '2026-06-01 09:00']);
    $entry->save();

    expect($entry->get('publish_at'))->toBe('2026-06-01 09:00');
});

it("judges a localization with an emptied author as having none, not its origin's", function (): void {
    $origin = scheduleAuthoredEntry('emptied', 'actor');

    /** @var Statamic\Entries\Collection $collection */
    $collection = $origin->collection();
    $collection->sites(['default', 'health']);
    $collection->save();

    /** @var Entry $localization */
    $localization = $origin->makeLocalization('health');
    $localization->set('author', null);
    $localization->saveQuietly();
    $localization->syncOriginal();
    scheduleActingAs(['publish schedule_probe entries']);

    $localization->set('publish_at', '2026-06-01 09:00');
    $localization->save();

    expect($localization->has('publish_at'))->toBeFalse();
});

it('judges an entry stored with no author as having none, whatever this save names', function (): void {
    scheduleAuthoredEntry('seed-unowned', 'actor');
    $entry = scheduleStoredEntry('unowned', ['editors_only' => true]);
    scheduleActingAs(['publish schedule_probe entries']);

    $entry->set('author', 'actor');
    $entry->set('editors_only', false);
    $entry->save();

    expect($entry->get('editors_only'))->toBeTrue();
});
