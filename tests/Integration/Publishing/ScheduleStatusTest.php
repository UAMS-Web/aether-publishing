<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Statamic\Entries\Entry;
use Statamic\Events\EntryBlueprintFound;
use Statamic\Facades\Blink;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\User;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use UAMSWeb\Aether\Publishing\Listeners\AddScheduleStatusField;
use UAMSWeb\Aether\Publishing\ScheduledPublishingCollections;
use UAMSWeb\Aether\Publishing\ServiceProvider;
use UAMSWeb\Aether\Publishing\Support\Entries\ScheduleStatus;

/**
 * The Control Panel tells a scheduled entry from an ordinary draft (UAMS-Web/uams-statamic#68).
 *
 * @covers \UAMSWeb\Aether\Publishing\Support\Entries\ScheduleStatus
 * @covers \UAMSWeb\Aether\Publishing\Listeners\AddScheduleStatusField
 *
 * @command  vendor/bin/pest tests/Integration/Publishing/ScheduleStatusTest.php
 */
beforeEach(function (): void {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-06-15 17:00:00', 'UTC'));

    // Show times in a zone other than the one they are stored in
    config(['statamic.system.display_timezone' => 'America/Chicago']);

    // Register the collection, then boot the add-on again, because a host registers before it boots
    app(ScheduledPublishingCollections::class)->register('people');
    mustBe(ServiceProvider::class, app()->getProvider(ServiceProvider::class), 'the provider')->bootAddon();

    foreach (['people', 'unscheduled'] as $collection) {
        Collection::make($collection)->save();

        /** @var Blueprint $blueprint */
        $blueprint = BlueprintFacade::make();
        $blueprint->setHandle('person');
        $blueprint->setNamespace('collections.'.$collection);
        $blueprint->setContents(['tabs' => [
            'main' => ['sections' => [['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]]],
            'publishing' => ['sections' => [['fields' => [
                ['handle' => 'publish_at', 'field' => ['type' => 'date', 'time_enabled' => true, 'localizable' => false]],
                ['handle' => 'unpublish_at', 'field' => ['type' => 'date', 'time_enabled' => true, 'localizable' => false]],
            ]]]],
        ]]);
        $blueprint->save();
    }
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * A saved entry of the scheduled collection.
 *
 * @param  bool  $published  Whether the entry's Published switch is on.
 * @param  array<string, mixed>  $schedule  `publish_at` / `unpublish_at`, as stored strings.
 */
function statusEntry(bool $published, array $schedule = [], string $slug = 'pat'): Entry
{
    /** @var Entry $entry */
    $entry = EntryFacade::make();
    $entry->collection('people');
    $entry->blueprint('person');
    $entry->id('person-'.$slug);
    $entry->slug($slug);
    $entry->published($published);
    $entry->data(array_merge(['title' => ucfirst($slug)], $schedule));
    $entry->saveQuietly();

    return $entry;
}

/**
 * A blueprint as Statamic hands it out for a request to an address.
 *
 * @param  string  $collection  The collection the blueprint belongs to.
 * @param  string  $path  The address of the request.
 * @param  string|null  $route  The name of the request's route.
 * @param  string|null  $schedule  The schedule field the blueprint has, or null for none.
 */
function statusBlueprint(string $collection, string $path, ?string $route = null, ?string $schedule = 'unpublish_at'): Blueprint
{
    $request = Request::create($path);
    $request->setRouteResolver(function () use ($path, $route): Route {
        $current = new Route('GET', $path, []);

        return $route === null ? $current : $current->name($route);
    });
    app()->instance('request', $request);

    /** @var Blueprint $blueprint */
    $blueprint = BlueprintFacade::makeFromFields(array_merge(
        ['title' => ['type' => 'text']],
        $schedule === null ? [] : [$schedule => ['type' => 'date', 'time_enabled' => true]],
    ));
    $blueprint->setHandle('person');
    $blueprint->setNamespace('collections.'.$collection);

    // Forget the saved blueprint, whose cached contents this one would otherwise read by its name
    Blink::flush();

    EntryBlueprintFound::dispatch($blueprint);

    return $blueprint;
}

it('says what the schedule will do to an entry', function (bool $published, ?string $publishAt, ?string $unpublishAt, ?string $expected): void {
    $entry = statusEntry($published, array_filter(['publish_at' => $publishAt, 'unpublish_at' => $unpublishAt]));

    expect((new ScheduleStatus)->describe($entry))->toBe($expected);
})->with([
    'a draft with no schedule' => [false, null, null, null],
    'a published entry with no schedule' => [true, null, null, null],
    'a draft to publish' => [false, '2027-01-05 14:00', null, 'Goes live Jan 5, 2027, 8:00 AM'],
    'a draft to publish, then take down' => [false, '2027-01-05 14:00', '2027-06-30 22:00', 'Goes live Jan 5, 2027, 8:00 AM. Comes down Jun 30, 2027, 5:00 PM'],
    'a published entry to take down' => [true, null, '2027-06-30 22:00', 'Comes down Jun 30, 2027, 5:00 PM'],
    'a published entry to take down, then bring back' => [true, '2027-06-30 22:00', '2027-01-05 14:00', 'Comes down Jan 5, 2027, 8:00 AM. Goes live Jun 30, 2027, 5:00 PM'],
    'a published entry with a publish time' => [true, '2027-01-05 14:00', null, null],
    'a published entry with a publish time, then to take down' => [true, '2027-01-05 14:00', '2027-06-30 22:00', 'Comes down Jun 30, 2027, 5:00 PM'],
    'a draft with an unpublish time' => [false, null, '2027-06-30 22:00', null],
    'a draft with an unpublish time before its publish time' => [false, '2027-06-30 22:00', '2027-01-05 14:00', 'Goes live Jun 30, 2027, 5:00 PM'],
    'a draft with both at one instant' => [false, '2027-01-05 14:00', '2027-01-05 14:00', null],
    'a published entry with both at one instant' => [true, '2027-01-05 14:00', '2027-01-05 14:00', 'Comes down Jan 5, 2027, 8:00 AM'],
    'a draft whose publish time has passed, waiting for the job' => [false, '2026-06-15 16:55', null, 'Goes live Jun 15, 2026, 11:55 AM'],
    'a draft whose publish time has passed, with an unpublish time to come' => [false, '2026-06-15 16:55', '2027-06-30 22:00', 'Goes live Jun 15, 2026, 11:55 AM. Comes down Jun 30, 2027, 5:00 PM'],
    'a draft whose times have both passed, unpublish later' => [false, '2026-06-15 16:50', '2026-06-15 17:00', null],
    'a published entry whose times have both passed, publish later' => [true, '2026-06-15 17:00', '2026-06-15 16:50', null],
]);

it('says nothing for a stored time the blueprint has no field for', function (): void {
    /** @var Blueprint $blueprint */
    $blueprint = BlueprintFacade::makeFromFields(['title' => ['type' => 'text']]);
    $blueprint->setHandle('person');
    $blueprint->setNamespace('collections.people');
    $blueprint->save();
    Blink::flush();

    expect((new ScheduleStatus)->describe(statusEntry(false, ['publish_at' => '2027-01-05 14:00'])))->toBeNull();
});

it("shows a localization its origin's schedule", function (bool $originPublished, bool $published, array $schedule, ?string $expected): void {
    /** @var array<string, mixed> $schedule */
    $origin = statusEntry($originPublished, $schedule);

    /** @var Statamic\Entries\Collection $collection */
    $collection = $origin->collection();
    $collection->sites(['default', 'health']);
    $collection->save();

    /** @var Entry $localization */
    $localization = $origin->makeLocalization('health');
    $localization->published($published);

    expect((new ScheduleStatus)->describe($localization))->toBe($expected);
})->with([
    'published with its origin' => [false, false, ['publish_at' => '2027-01-05 14:00'], 'Goes live Jan 5, 2027, 8:00 AM'],
    'taken down with its origin' => [true, true, ['unpublish_at' => '2027-01-05 14:00'], 'Comes down Jan 5, 2027, 8:00 AM'],
    'down while its origin is live already' => [true, false, ['publish_at' => '2027-01-05 14:00'], null],
]);

it('shows the Schedule column in the entry listing, and never stores it', function (): void {
    statusEntry(false, ['publish_at' => '2027-01-05 14:00'], 'scheduled');
    $draft = statusEntry(false, [], 'draft');

    /** @var Statamic\Auth\File\User $user */
    $user = User::make();
    $user->id('super-user');
    $user->email('super@example.com');
    $user->makeSuper();
    $user->save();
    $this->actingAs($user);

    // Forget what the fixtures cached, because a site handles each request on its own
    Blink::flush();
    $listing = $this->getJson(mustBeString(cp_route('collections.entries.index', ['people']), 'the listing address').'?sort=slug&order=asc');

    $listing->assertSuccessful()
        ->assertJsonPath('data.0.schedule_status', null)
        ->assertJsonPath('data.1.schedule_status', 'Goes live Jan 5, 2027, 8:00 AM')
        ->assertJsonFragment(['field' => 'schedule_status']);

    Blink::flush();
    $this->patchJson(mustBeString($draft->updateUrl(), 'the update address'), [
        'title' => 'Draft',
        'slug' => 'draft',
        'schedule_status' => 'Typed by hand',
    ])->assertSuccessful();

    /** @var Entry $saved */
    $saved = EntryFacade::find('person-draft');

    expect($saved->get('title'))->toBe('Draft')
        ->and($saved->get('schedule_status'))->toBeNull();
});

it('adds the field beside the schedule fields', function (): void {
    /** @var Statamic\Entries\Collection $collection */
    $collection = Collection::findByHandle('people');
    app()->instance('request', Request::create('/cp/collections/people'));
    Blink::flush();

    $blueprint = mustBe(Blueprint::class, $collection->entryBlueprint(), 'the blueprint');
    $field = mustBe(Field::class, $blueprint->field(AddScheduleStatusField::FIELD), 'the Schedule field');

    expect($blueprint->hasFieldInTab(AddScheduleStatusField::FIELD, 'publishing'))->toBeTrue()
        ->and($field->config())->toMatchArray([
            'type' => 'text',
            'display' => 'Schedule',
            'instructions' => 'What the schedule will do to this entry, and when. Empty when nothing is scheduled. It updates when the entry is saved.',
            'visibility' => 'computed',
            'listable' => true,
            'localizable' => false,
        ])
        ->and($field->isVisibleOnListing())->toBeTrue();
});

it('adds the field only to a scheduled blueprint in the Control Panel', function (string $collection, string $path, ?string $route, ?string $schedule, bool $expected): void {
    $blueprint = statusBlueprint($collection, $path, $route, $schedule);

    expect($blueprint->hasField(AddScheduleStatusField::FIELD))->toBe($expected);
})->with([
    'an entry screen' => ['people', '/cp/collections/people', 'statamic.cp.collections.show', 'unpublish_at', true],
    'a blueprint with a publish time only' => ['people', '/cp/collections/people', 'statamic.cp.collections.show', 'publish_at', true],
    'the front end' => ['people', '/people/pat', null, 'unpublish_at', false],
    'the blueprint editor' => ['people', '/cp/fields/blueprints/collections/people/person/edit', 'statamic.cp.blueprints.collections.edit', 'unpublish_at', false],
    'a collection that is not registered' => ['unscheduled', '/cp/collections/unscheduled', null, 'unpublish_at', false],
    'a blueprint with no schedule field' => ['people', '/cp/collections/people', null, null, false],
]);

it('leaves an entry with no blueprint alone', function (): void {
    app()->instance('request', Request::create('/cp/collections/people'));
    $event = new EntryBlueprintFound(null);

    app(AddScheduleStatusField::class)->handle($event);

    expect($event->blueprint)->toBeNull();
});
