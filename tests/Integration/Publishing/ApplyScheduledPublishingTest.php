<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use UAMSWeb\Aether\Publishing\Jobs\ApplyScheduledPublishing;
use UAMSWeb\Aether\Publishing\ScheduledPublishingCollections;
use UAMSWeb\Aether\Publishing\Tests\Support\PublishingEntrySubclass;

/**
 * The scheduled job that publishes and unpublishes entries on their `publish_at` and
 * `unpublish_at` times: people (UAMS-Web/uams-statamic-archive#2552) and pages (UAMS-Web/uams-statamic-archive#2564).
 *
 * Both collections are undated, so this job is what holds a scheduled entry back.
 * Most fixtures are people; the page cases show the same schedule applies to pages, and
 * one case shows it reaches no other collection. People fixtures are saved into an
 * undated `people` collection
 * in a throwaway Stache, with a blueprint whose schedule fields are `date` fieldtypes
 * holding the string a Control Panel save stores, so the job reads them through the
 * same `augment()` it uses in production.
 *
 * Mutation: no unexplained survivor on UAMSWeb\Aether\Publishing\Jobs\ApplyScheduledPublishing, without
 * --covered-only, with three equivalents annotated in the class. `array_values()` in
 * `collections()` re-indexes nothing, because the registrations hold no duplicate and
 * `array_unique()` can drop only the last item. The guard after `Field::fieldtype()` cannot
 * run, because that method returns a Fieldtype or throws: its `InstanceOfToTrue` and the
 * `RemoveEarlyReturn` inside it change nothing.
 *
 * @covers \UAMSWeb\Aether\Publishing\Jobs\ApplyScheduledPublishing
 *
 * @command  vendor/bin/pest tests/Integration/Publishing/ApplyScheduledPublishingTest.php
 */

/**
 * Persist a person fixture.
 *
 * @param  string  $slug  The person's slug.
 * @param  string  $status  The stored `status_and_visibility`.
 * @param  array<string, mixed>  $schedule  `publish_at` / `unpublish_at`, as stored strings.
 */
function scheduledPerson(string $slug, string $status, array $schedule = []): Statamic\Entries\Entry
{
    /** @var Statamic\Entries\Entry $entry */
    $entry = Entry::make();
    $entry->collection('people');
    $entry->blueprint('person');
    $entry->slug($slug);
    $entry->data(array_merge(['title' => 'Person '.$slug, 'status_and_visibility' => $status], $schedule));
    $entry->save();

    return $entry;
}

/**
 * Read an entry back from the Stache by id.
 *
 * @param  Statamic\Entries\Entry  $entry  The fixture.
 */
function reloadScheduledEntry(Statamic\Entries\Entry $entry): Statamic\Entries\Entry
{
    /** @var Statamic\Entries\Entry $found */
    $found = Entry::find($entry->id());

    return $found;
}

beforeEach(function (): void {
    // Record (don't serialize) queued EntrySaved listeners.
    Queue::fake();

    Carbon::setTestNow(Carbon::parse('2026-06-15 17:00:00', 'UTC'));

    // Register the two collections the host registers today
    app(ScheduledPublishingCollections::class)->register('people');
    app(ScheduledPublishingCollections::class)->register('pages');

    // Undated, as `content/collections/people.yaml` is since UAMS-Web/uams-statamic-archive#2552
    Collection::make('people')->save();

    /** @var Statamic\Fields\Blueprint $blueprint */
    $blueprint = Blueprint::makeFromFields([
        'title' => ['type' => 'text'],
        'status_and_visibility' => ['type' => 'select', 'localizable' => false],
        'publish_at' => ['type' => 'date', 'time_enabled' => true, 'localizable' => false],
        'unpublish_at' => ['type' => 'date', 'time_enabled' => true, 'localizable' => false],
    ]);
    $blueprint->setHandle('person');
    $blueprint->setNamespace('collections.people');
    $blueprint->save();

    // Undated, as `content/collections/pages.yaml` is since UAMS-Web/uams-statamic-archive#2564
    Collection::make('pages')->save();

    /** @var Statamic\Fields\Blueprint $pageBlueprint */
    $pageBlueprint = Blueprint::makeFromFields([
        'title' => ['type' => 'text'],
        'status_and_visibility' => ['type' => 'select', 'localizable' => false],
        'publish_at' => ['type' => 'date', 'time_enabled' => true, 'localizable' => false],
        'unpublish_at' => ['type' => 'date', 'time_enabled' => true, 'localizable' => false],
    ]);
    $pageBlueprint->setHandle('basic_page');
    $pageBlueprint->setNamespace('collections.pages');
    $pageBlueprint->save();
});

/**
 * Persist a page fixture in the undated `pages` collection.
 *
 * @param  string  $slug  The page's slug.
 * @param  string  $status  The stored `status_and_visibility`.
 * @param  array<string, mixed>  $schedule  `publish_at` / `unpublish_at`, as stored strings.
 */
function scheduledPage(string $slug, string $status, array $schedule = []): Statamic\Entries\Entry
{
    /** @var Statamic\Entries\Entry $entry */
    $entry = Entry::make();
    $entry->collection('pages');
    $entry->blueprint('basic_page');
    $entry->slug($slug);
    $entry->published($status === 'published');
    $entry->data(array_merge(['title' => 'Page '.$slug, 'status_and_visibility' => $status], $schedule));
    $entry->save();

    return $entry;
}

afterEach(function (): void {
    Carbon::setTestNow();
});

it('keeps a person with a future publish_at unpublished until the time passes, then publishes it', function (): void {
    $person = scheduledPerson('future', 'draft', [
        'publish_at' => '2026-06-15 18:00',
    ]);

    (new ApplyScheduledPublishing)->handle();

    expect(reloadScheduledEntry($person)->published())->toBeFalse()
        ->and(reloadScheduledEntry($person)->get('publish_at'))->toBe('2026-06-15 18:00');

    Carbon::setTestNow(Carbon::parse('2026-06-15 18:00:00', 'UTC'));
    (new ApplyScheduledPublishing)->handle();

    $found = reloadScheduledEntry($person);

    expect($found->published())->toBeTrue()
        ->and($found->get('status_and_visibility'))->toBe('published')
        ->and($found->get('publish_at'))->toBeNull();
});

it('publishes a pending person whose publish_at has passed', function (): void {
    $person = scheduledPerson('pending', 'pending', [
        'publish_at' => '2026-06-15 16:59',
    ]);

    (new ApplyScheduledPublishing)->handle();

    expect(reloadScheduledEntry($person)->published())->toBeTrue()
        ->and(reloadScheduledEntry($person)->get('status_and_visibility'))->toBe('published');
});

it('unpublishes a person whose unpublish_at has passed, back to draft', function (): void {
    $person = scheduledPerson('expiring', 'published', [
        'unpublish_at' => '2026-06-15 16:00',
    ]);

    expect($person->published())->toBeTrue();

    (new ApplyScheduledPublishing)->handle();

    $found = reloadScheduledEntry($person);

    expect($found->published())->toBeFalse()
        ->and($found->get('status_and_visibility'))->toBe('draft')
        ->and($found->get('unpublish_at'))->toBeNull();
});

it('leaves a published person with a future unpublish_at live', function (): void {
    $person = scheduledPerson('staying', 'published', [
        'unpublish_at' => '2026-06-16 09:00',
    ]);

    (new ApplyScheduledPublishing)->handle();

    expect(reloadScheduledEntry($person)->published())->toBeTrue()
        ->and(reloadScheduledEntry($person)->get('unpublish_at'))->toBe('2026-06-16 09:00');
});

it('ends in the state of the later schedule when both have passed', function (string $publishAt, string $unpublishAt, bool $expected): void {
    $person = scheduledPerson('both-'.($expected ? 'live' : 'down'), 'draft', [
        'publish_at' => $publishAt,
        'unpublish_at' => $unpublishAt,
    ]);

    (new ApplyScheduledPublishing)->handle();

    $found = reloadScheduledEntry($person);

    expect($found->published())->toBe($expected)
        ->and($found->get('publish_at'))->toBeNull()
        ->and($found->get('unpublish_at'))->toBeNull();
})->with([
    'unpublish, then publish' => ['2026-06-15 16:00', '2026-06-15 15:00', true],
    'publish, then unpublish' => ['2026-06-15 15:00', '2026-06-15 16:00', false],
]);

it('clears a due publish_at on a person that is already live, without a transition', function (): void {
    $person = scheduledPerson('private', 'private', [
        'publish_at' => '2026-06-15 12:00',
    ]);

    (new ApplyScheduledPublishing)->handle();

    $found = reloadScheduledEntry($person);

    expect($found->get('status_and_visibility'))->toBe('private')
        ->and($found->published())->toBeTrue()
        ->and($found->get('publish_at'))->toBeNull();
});

it('does not republish a person unpublished by hand after its publish_at was applied', function (): void {
    $person = scheduledPerson('once', 'draft', [
        'publish_at' => '2026-06-15 16:00',
    ]);

    (new ApplyScheduledPublishing)->handle();

    $found = reloadScheduledEntry($person);
    $found->set('status_and_visibility', 'draft');
    $found->save();

    (new ApplyScheduledPublishing)->handle();

    expect(reloadScheduledEntry($person)->published())->toBeFalse();
});

it('logs each transition and a summary of the run', function (): void {
    /** @var list<array{message: string, context: array<string, mixed>}> $logged */
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = ['message' => $event->message, 'context' => $event->context];
    });

    scheduledPerson('logged-up', 'draft', ['publish_at' => '2026-06-15 16:00']);
    scheduledPerson('logged-down', 'published', ['unpublish_at' => '2026-06-15 16:00']);
    scheduledPerson('logged-later', 'draft', ['publish_at' => '2026-06-20 16:00']);
    scheduledPerson('unscheduled', 'draft');

    (new ApplyScheduledPublishing)->handle();

    $messages = array_column($logged, 'message');
    $summary = collect($logged)->firstWhere('message', 'Applied scheduled publishing.');

    expect(array_count_values($messages))->toMatchArray([
        'Applied a scheduled publish.' => 1,
        'Applied a scheduled unpublish.' => 1,
        'Applied scheduled publishing.' => 1,
    ])
        ->and($summary['context'] ?? null)->toMatchArray(['published' => 1, 'unpublished' => 1, 'scheduled' => 3]);
});

it('unpublishes when publish_at and unpublish_at fall at the same instant', function (): void {
    $person = scheduledPerson('tie', 'draft', [
        'publish_at' => '2026-06-15 16:00',
        'unpublish_at' => '2026-06-15 16:00',
    ]);

    (new ApplyScheduledPublishing)->handle();

    expect(reloadScheduledEntry($person)->published())->toBeFalse();
});

it('publishes a person with no stored status only when it is not already live', function (bool $publishedBefore): void {
    /** @var Statamic\Entries\Entry $entry */
    $entry = Entry::make();
    $entry->collection('people');
    $entry->blueprint('person');
    $entry->slug('no-status-'.($publishedBefore ? 'live' : 'down'));
    $entry->published($publishedBefore);
    $entry->data(['title' => 'No Status', 'publish_at' => '2026-06-15 16:00']);
    $entry->saveQuietly();

    (new ApplyScheduledPublishing)->handle();

    $found = reloadScheduledEntry($entry);

    expect($found->published())->toBeTrue()
        ->and($found->get('publish_at'))->toBeNull()
        ->and($found->get('status_and_visibility'))->toBe($publishedBefore ? null : 'published');
})->with(['already live' => [true], 'not live' => [false]]);

it('reads a schedule stored as a Carbon by a programmatic save', function (): void {
    $person = scheduledPerson('carbon', 'draft', [
        'publish_at' => Carbon::parse('2026-06-15 16:30:00', 'UTC'),
    ]);

    (new ApplyScheduledPublishing)->handle();

    expect(reloadScheduledEntry($person)->published())->toBeTrue();
});

it('keeps applying the other schedules when one person cannot be saved', function (): void {
    /** @var list<array{message: string, context: array<string, mixed>}> $logged */
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = ['message' => $event->message, 'context' => $event->context];
    });

    $broken = scheduledPerson('a-broken', 'draft', ['publish_at' => '2026-06-15 16:00']);
    $fine = scheduledPerson('b-fine', 'draft', ['publish_at' => '2026-06-15 16:00']);

    Event::listen(EntrySaving::class, function (EntrySaving $event) use ($broken): void {
        $saving = $event->entry;

        if ($saving instanceof Statamic\Entries\Entry && $saving->id() === $broken->id()) {
            throw new RuntimeException('Simulated save failure');
        }
    });

    (new ApplyScheduledPublishing)->handle();

    $summary = collect($logged)->firstWhere('message', 'Applied scheduled publishing.');

    expect(reloadScheduledEntry($fine)->published())->toBeTrue()
        ->and(reloadScheduledEntry($broken)->published())->toBeFalse()
        ->and(array_column($logged, 'message'))->toContain('Could not apply a scheduled publishing change.')
        ->and($summary['context'] ?? null)->toMatchArray(['published' => 1, 'failed' => 1]);
});

it('publishes a page whose publish_at has passed and unpublishes one whose unpublish_at has', function (): void {
    $upcoming = scheduledPage('open-enrollment', 'draft', ['publish_at' => '2026-06-15 16:00']);
    $expiring = scheduledPage('spring-event', 'published', ['unpublish_at' => '2026-06-15 16:00']);
    $later = scheduledPage('fall-event', 'draft', ['publish_at' => '2026-06-20 16:00']);

    (new ApplyScheduledPublishing)->handle();

    $opened = reloadScheduledEntry($upcoming);
    $closed = reloadScheduledEntry($expiring);

    expect($opened->published())->toBeTrue()
        ->and($opened->get('status_and_visibility'))->toBe('published')
        ->and($opened->get('publish_at'))->toBeNull()
        ->and($closed->published())->toBeFalse()
        ->and($closed->get('status_and_visibility'))->toBe('draft')
        ->and($closed->get('unpublish_at'))->toBeNull()
        // Not yet due, so untouched
        ->and(reloadScheduledEntry($later)->published())->toBeFalse()
        ->and(reloadScheduledEntry($later)->get('publish_at'))->toBe('2026-06-20 16:00');
});

it('leaves a due schedule alone in a collection it does not schedule', function (): void {
    Collection::make('posts')->save();

    /** @var Statamic\Fields\Blueprint $postBlueprint */
    $postBlueprint = Blueprint::makeFromFields([
        'title' => ['type' => 'text'],
        'publish_at' => ['type' => 'date', 'time_enabled' => true],
    ]);
    $postBlueprint->setHandle('post');
    $postBlueprint->setNamespace('collections.posts');
    $postBlueprint->save();

    /** @var Statamic\Entries\Entry $post */
    $post = Entry::make();
    $post->collection('posts');
    $post->blueprint('post');
    $post->slug('not-scheduled-here');
    $post->published(false);
    $post->data(['title' => 'Post', 'publish_at' => '2026-06-15 16:00']);
    $post->saveQuietly();

    (new ApplyScheduledPublishing)->handle();

    $found = reloadScheduledEntry($post);

    expect(ApplyScheduledPublishing::collections())->toBe(['people', 'pages'])
        ->and($found->published())->toBeFalse()
        ->and($found->get('publish_at'))->toBe('2026-06-15 16:00');
});

/**
 * Give a scheduled origin a `health` localization with its own `published` flag.
 *
 * The origin's collection is opened to `health` first. The schedule and
 * `status_and_visibility` are `localizable: false`, so the localization stores neither.
 *
 * @param  Statamic\Entries\Entry  $origin  The scheduled origin.
 * @param  bool  $published  The localization's own `published` flag.
 */
function scheduledLocalization(Statamic\Entries\Entry $origin, bool $published): Statamic\Entries\Entry
{
    /** @var Statamic\Entries\Collection $collection */
    $collection = $origin->collection();
    $collection->sites(['default', 'health']);
    $collection->save();

    /** @var Statamic\Entries\Entry $localization */
    $localization = $origin->makeLocalization('health');
    $localization->published($published);
    $localization->saveQuietly();

    return $localization;
}

it("unpublishes each live localization when its origin's unpublish_at passes", function (): void {
    $origin = scheduledPage('localized-down', 'published', ['unpublish_at' => '2026-06-15 16:00']);
    $localization = scheduledLocalization($origin, true);

    (new ApplyScheduledPublishing)->handle();

    expect(reloadScheduledEntry($origin)->published())->toBeFalse()
        ->and(reloadScheduledEntry($localization)->published())->toBeFalse();
});

// Carried by the origin's save re-saving its localizations, not by the job itself; this pins the outcome
it("publishes each localization that is not yet live when its origin's publish_at passes", function (): void {
    $origin = scheduledPage('localized-up', 'draft', ['publish_at' => '2026-06-15 16:00']);
    $localization = scheduledLocalization($origin, false);

    (new ApplyScheduledPublishing)->handle();

    expect(reloadScheduledEntry($origin)->published())->toBeTrue()
        ->and(reloadScheduledEntry($localization)->published())->toBeTrue();
});

it('counts only the localizations a schedule moved', function (): void {
    /** @var list<array{message: string, context: array<string, mixed>}> $logged */
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = ['message' => $event->message, 'context' => $event->context];
    });

    // One live localization is taken down with its origin; one an editor had already drafted is not moved
    $origin = scheduledPage('localized-counted', 'published', ['unpublish_at' => '2026-06-15 16:00']);
    scheduledLocalization($origin, true);
    $drafted = scheduledPage('localized-drafted', 'published', ['unpublish_at' => '2026-06-15 16:00']);
    scheduledLocalization($drafted, false);

    (new ApplyScheduledPublishing)->handle();

    $summary = collect($logged)->firstWhere('message', 'Applied scheduled publishing.');
    $localized = collect($logged)->where('message', 'Applied a scheduled unpublish.')->filter(
        fn (array $line): bool => isset($line['context']['origin']),
    );

    expect($summary['context'] ?? null)->toMatchArray(['published' => 0, 'unpublished' => 3])
        ->and($localized->pluck('context.origin')->all())->toBe([$origin->id()])
        ->and($localized->pluck('context.site')->all())->toBe(['health']);
});

// A collection's own entry class has its own origin cache key, as `people` does in the site
it('never saves a drafted localization as published, whatever its entry class', /** @param class-string<Statamic\Entries\Entry> $class */ function (string $class): void {
    app()->bind(Statamic\Contracts\Entries\Entry::class, fn (): object => new $class);

    $origin = scheduledPage('localized-held', 'published', ['unpublish_at' => '2026-06-15 16:00']);
    $localization = scheduledLocalization($origin, false);

    expect($localization::class)->toBe($class);

    // Registered after the publishing listener, so it sees what each save is about to write
    $written = [];
    Event::listen(EntrySaving::class, function (EntrySaving $event) use (&$written, $localization): void {
        if ($event->entry instanceof Statamic\Entries\Entry && $event->entry->id() === $localization->id()) {
            $written[] = $event->entry->published();
        }
    });

    (new ApplyScheduledPublishing)->handle();

    expect($written)->not->toBeEmpty()->each->toBeFalse()
        ->and(reloadScheduledEntry($localization)->published())->toBeFalse();
})->with([
    'the stock class' => [Statamic\Entries\Entry::class],
    'a subclass' => [PublishingEntrySubclass::class],
]);

it('warns about a stored schedule whose blueprint has no field for it', function (): void {
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> $logged */
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = ['level' => $event->level, 'message' => $event->message, 'context' => $event->context];
    });

    /** @var Statamic\Fields\Blueprint $bare */
    $bare = Blueprint::makeFromFields(['title' => ['type' => 'text']]);
    $bare->setHandle('bare_page');
    $bare->setNamespace('collections.pages');
    $bare->save();

    /** @var Statamic\Entries\Entry $page */
    $page = Entry::make();
    $page->collection('pages');
    $page->blueprint('bare_page');
    $page->slug('schedule-without-field');
    $page->published(false);
    $page->data(['title' => 'Stranded', 'publish_at' => '2026-06-15 16:00']);
    $page->saveQuietly();

    (new ApplyScheduledPublishing)->handle();

    $warning = collect($logged)->firstWhere('message', 'Ignored a stored schedule whose blueprint has no field for it.');

    expect($warning['level'] ?? null)->toBe('warning')
        ->and($warning['context'] ?? null)->toMatchArray(['id' => $page->id(), 'blueprint' => 'bare_page', 'field' => 'publish_at'])
        ->and(reloadScheduledEntry($page)->published())->toBeFalse();
});

/**
 * Record every log line the run writes.
 *
 * @return ArrayObject<int, array{level: string, message: string, context: array<mixed>}>
 */
function scheduledLogLines(): ArrayObject
{
    /** @var ArrayObject<int, array{level: string, message: string, context: array<mixed>}> $lines */
    $lines = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $event) use ($lines): void {
        $lines->append(['level' => $event->level, 'message' => $event->message, 'context' => $event->context]);
    });

    return $lines;
}

/**
 * The log lines with the given message.
 *
 * @param  ArrayObject<int, array{level: string, message: string, context: array<mixed>}>  $lines
 * @return list<array{level: string, message: string, context: array<mixed>}>
 */
function scheduledLogLinesFor(ArrayObject $lines, string $message): array
{
    return array_values(array_filter($lines->getArrayCopy(), fn (array $line): bool => $line['message'] === $message));
}

it('writes both the status and the published flag itself, without the status listener', function (): void {
    $up = scheduledPerson('self-up', 'draft', ['publish_at' => '2026-06-15 16:00']);
    $down = scheduledPerson('self-down', 'published', ['unpublish_at' => '2026-06-15 16:00']);

    // With SyncEntryPublishedStatus silenced, each of the two writes is the only one
    Event::fake([EntrySaving::class]);

    (new ApplyScheduledPublishing)->handle();

    expect(reloadScheduledEntry($up)->published())->toBeTrue()
        ->and(reloadScheduledEntry($up)->get('status_and_visibility'))->toBe('published')
        ->and(reloadScheduledEntry($down)->published())->toBeFalse()
        ->and(reloadScheduledEntry($down)->get('status_and_visibility'))->toBe('draft');
});

it('logs each transition and the run with their whole context', function (): void {
    $lines = scheduledLogLines();
    $person = scheduledPerson('logged-context', 'draft', ['publish_at' => '2026-06-15 16:00', 'unpublish_at' => '2026-06-15 15:00']);
    $untouched = scheduledPerson('logged-not-yet', 'draft', ['publish_at' => '2026-06-20 16:00']);

    (new ApplyScheduledPublishing)->handle();

    $transition = scheduledLogLinesFor($lines, 'Applied a scheduled publish.');
    $summary = scheduledLogLinesFor($lines, 'Applied scheduled publishing.');
    $context = $transition[0]['context'] ?? [];

    // The origin has no origin, so no `origin` key at all
    expect(array_keys($context))->toBe(['id', 'collection', 'site', 'title', 'action', 'publish_at', 'unpublish_at'])
        ->and(array_intersect_key($context, array_flip(['id', 'collection', 'site', 'title', 'action'])))->toBe([
            'id' => $person->id(),
            'collection' => 'people',
            'site' => 'default',
            'title' => 'Person logged-context',
            'action' => 'published',
        ])
        ->and($context['publish_at'] ?? null)->toStartWith('2026-06-15T')
        ->and($context['unpublish_at'] ?? null)->toStartWith('2026-06-15T')
        ->and($summary[0]['context'] ?? null)->toBe([
            'published' => 1,
            'unpublished' => 0,
            'failed' => 0,
            'scheduled' => 2,
            'now' => '2026-06-15T17:00:00+00:00',
        ])
        ->and(reloadScheduledEntry($untouched)->published())->toBeFalse();
});

it('logs a failed entry with its id, collection and the exception', function (): void {
    $lines = scheduledLogLines();
    $broken = scheduledPerson('failing-context', 'draft', ['publish_at' => '2026-06-15 16:00']);

    Event::listen(EntrySaving::class, function (EntrySaving $event) use ($broken): void {
        if ($event->entry instanceof Statamic\Entries\Entry && $event->entry->id() === $broken->id()) {
            throw new RuntimeException('Simulated save failure');
        }
    });

    (new ApplyScheduledPublishing)->handle();

    expect(scheduledLogLinesFor($lines, 'Could not apply a scheduled publishing change.')[0]['context'] ?? null)->toBe([
        'id' => $broken->id(),
        'collection' => 'people',
        'exception' => 'Simulated save failure',
    ]);
});

it('takes down a live localization after one that was not live', function (string $live): void {
    $origin = scheduledPage('localized-order-'.$live, 'published', ['unpublish_at' => '2026-06-15 16:00']);

    /** @var Statamic\Entries\Collection $collection */
    $collection = $origin->collection();
    $collection->sites(['default', 'health', 'health_nicu']);
    $collection->save();

    $localizations = [];
    foreach (['health', 'health_nicu'] as $site) {
        /** @var Statamic\Entries\Entry $localization */
        $localization = $origin->makeLocalization($site);
        $localization->published($site === $live);
        $localization->saveQuietly();
        $localizations[$site] = $localization;
    }

    (new ApplyScheduledPublishing)->handle();

    expect(reloadScheduledEntry($localizations['health'])->published())->toBeFalse()
        ->and(reloadScheduledEntry($localizations['health_nicu'])->published())->toBeFalse();
})->with([
    'the second one live' => ['health_nicu'],
    'the first one live' => ['health'],
]);

it('publishes only from a status that is exactly draft or pending', function (): void {
    $lines = scheduledLogLines();
    $person = scheduledPerson('status-not-a-string', 'draft', ['publish_at' => '2026-06-15 16:00']);
    // A stored status that only compares loosely to one of them
    $person->set('status_and_visibility', true);
    $person->saveQuietly();

    (new ApplyScheduledPublishing)->handle();

    expect(scheduledLogLinesFor($lines, 'Applied a scheduled publish.'))->toBe([])
        ->and(reloadScheduledEntry($person)->get('publish_at'))->toBeNull();
});

it('leaves an entry that is not live alone when its unpublish_at passes', function (): void {
    $lines = scheduledLogLines();
    $person = scheduledPerson('already-down', 'pending', ['unpublish_at' => '2026-06-15 16:00']);

    (new ApplyScheduledPublishing)->handle();

    expect(reloadScheduledEntry($person)->get('status_and_visibility'))->toBe('pending')
        ->and(scheduledLogLinesFor($lines, 'Applied a scheduled unpublish.'))->toBe([])
        ->and(scheduledLogLinesFor($lines, 'Applied scheduled publishing.')[0]['context']['unpublished'] ?? null)->toBe(0);
});

it('reads only the schedule fields that hold a value, so a blueprint without one is not warned about', function (array $schedule): void {
    $lines = scheduledLogLines();

    /** @var Statamic\Fields\Blueprint $publishOnly */
    $publishOnly = Blueprint::makeFromFields([
        'title' => ['type' => 'text'],
        'status_and_visibility' => ['type' => 'select', 'localizable' => false],
        'publish_at' => ['type' => 'date', 'time_enabled' => true, 'localizable' => false],
    ]);
    $publishOnly->setHandle('publish_only_page');
    $publishOnly->setNamespace('collections.pages');
    $publishOnly->save();

    /** @var Statamic\Entries\Entry $page */
    $page = Entry::make();
    $page->collection('pages');
    $page->blueprint('publish_only_page');
    $page->slug('publish-only');
    $page->published(false);
    $page->data(array_merge(['title' => 'Publish only', 'status_and_visibility' => 'draft', 'publish_at' => '2026-06-15 16:00'], $schedule));
    $page->saveQuietly();

    (new ApplyScheduledPublishing)->handle();

    expect(scheduledLogLinesFor($lines, 'Ignored a stored schedule whose blueprint has no field for it.'))->toBe([])
        ->and(reloadScheduledEntry($page)->published())->toBeTrue();
})->with([
    'no unpublish_at' => [[]],
    'an empty unpublish_at' => [['unpublish_at' => '']],
]);

it('warns about a schedule on an entry with no blueprint, and fails nothing', function (): void {
    $lines = scheduledLogLines();

    $entry = Mockery::mock(Statamic\Entries\Entry::class);
    $entry->shouldReceive('get')->with('publish_at')->andReturn('2026-06-15 16:00');
    $entry->shouldReceive('get')->with('unpublish_at')->andReturn(null);
    $entry->shouldReceive('blueprint')->andReturn(null);
    $entry->shouldReceive('id')->andReturn('no-blueprint');
    $entry->shouldReceive('collectionHandle')->andReturn('pages');
    $entry->shouldNotReceive('save');

    $query = Mockery::mock();
    $query->shouldReceive('whereIn')->andReturnSelf();
    $query->shouldReceive('get')->andReturn(collect([$entry]));
    Entry::shouldReceive('query')->andReturn($query);

    (new ApplyScheduledPublishing)->handle();

    expect(scheduledLogLinesFor($lines, 'Ignored a stored schedule whose blueprint has no field for it.')[0]['context'] ?? null)->toBe([
        'id' => 'no-blueprint',
        'collection' => 'pages',
        'blueprint' => null,
        'field' => 'publish_at',
    ])
        ->and(scheduledLogLinesFor($lines, 'Could not apply a scheduled publishing change.'))->toBe([])
        ->and(scheduledLogLinesFor($lines, 'Applied scheduled publishing.')[0]['context']['failed'] ?? null)->toBe(0);
});

it('ignores a schedule field that does not hold a date', function (): void {
    $lines = scheduledLogLines();

    /** @var Statamic\Fields\Blueprint $textSchedule */
    $textSchedule = Blueprint::makeFromFields([
        'title' => ['type' => 'text'],
        'status_and_visibility' => ['type' => 'select', 'localizable' => false],
        'publish_at' => ['type' => 'text', 'localizable' => false],
    ]);
    $textSchedule->setHandle('text_schedule_page');
    $textSchedule->setNamespace('collections.pages');
    $textSchedule->save();

    /** @var Statamic\Entries\Entry $page */
    $page = Entry::make();
    $page->collection('pages');
    $page->blueprint('text_schedule_page');
    $page->slug('text-schedule');
    $page->published(false);
    $page->data(['title' => 'Text schedule', 'status_and_visibility' => 'draft', 'publish_at' => '2026-06-15 16:00']);
    $page->saveQuietly();

    (new ApplyScheduledPublishing)->handle();

    expect(reloadScheduledEntry($page)->published())->toBeFalse()
        ->and(scheduledLogLinesFor($lines, 'Applied scheduled publishing.')[0]['context']['failed'] ?? null)->toBe(0);
});

it('warns, and applies nothing, when no collection is registered', function (): void {
    // Replace the registry with an empty one
    app()->instance(ScheduledPublishingCollections::class, new ScheduledPublishingCollections);

    $person = scheduledPerson('unregistered', 'draft', ['publish_at' => '2026-06-15 16:00']);

    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = ['level' => $event->level, 'message' => $event->message];
    });

    (new ApplyScheduledPublishing)->handle();

    expect(ApplyScheduledPublishing::collections())->toBe([])
        ->and($logged)->toContain(['level' => 'warning', 'message' => 'No collection is registered for scheduled publishing, so no schedule was applied.'])
        // A due schedule that was applied would have been cleared
        ->and(reloadScheduledEntry($person)->get('publish_at'))->toBe('2026-06-15 16:00');
});

it('schedules exactly the registered collections, once each', function (): void {
    app()->instance(ScheduledPublishingCollections::class, new ScheduledPublishingCollections);
    app(ScheduledPublishingCollections::class)->register('pages');
    app(ScheduledPublishingCollections::class)->register('pages');

    expect(ApplyScheduledPublishing::collections())->toBe(['pages']);
});

it('publishes a localization again when its origin is published after a scheduled unpublish', function (): void {
    $origin = scheduledPage('down-then-up', 'published', ['unpublish_at' => '2026-06-15 16:00']);
    $localization = scheduledLocalization($origin, true);

    (new ApplyScheduledPublishing)->handle();

    $down = reloadScheduledEntry($localization);

    expect($down->published())->toBeFalse()
        ->and($down->get('status_and_visibility'))->toBeNull();

    $due = reloadScheduledEntry($origin);
    $due->set('publish_at', '2026-06-15 16:00');
    $due->save();

    (new ApplyScheduledPublishing)->handle();

    $up = reloadScheduledEntry($localization);

    expect($up->published())->toBeTrue()
        ->and($up->get('status_and_visibility'))->toBeNull();
});

it('takes down the localizations of a published origin set to draft by hand', function (): void {
    $origin = scheduledPage('drafted-by-hand', 'published');
    $localization = scheduledLocalization($origin, true);

    $edited = reloadScheduledEntry($origin);
    $edited->set('status_and_visibility', 'draft');
    $edited->save();

    $down = reloadScheduledEntry($localization);

    expect($down->published())->toBeFalse()
        ->and($down->get('status_and_visibility'))->toBeNull();
});

it('takes down a localization that stores a live status of its own when its origin is unpublished', function (): void {
    $origin = scheduledPage('own-status', 'published', ['unpublish_at' => '2026-06-15 16:00']);
    $localization = scheduledLocalization($origin, true);
    $localization->set('status_and_visibility', 'published');
    $localization->saveQuietly();

    (new ApplyScheduledPublishing)->handle();

    expect(reloadScheduledEntry($localization)->published())->toBeFalse();
});

it('keeps a legacy localization live when its unpublished legacy origin is edited', function (): void {
    // Neither entry stores a status, and only the localization is published
    $origin = scheduledPage('legacy-origin', 'draft');
    $origin->remove('status_and_visibility');
    $origin->saveQuietly();

    $localization = scheduledLocalization($origin, true);

    // An unrelated edit, with the field's default filled in as the Control Panel does
    $edited = reloadScheduledEntry($origin);
    $edited->set('title', 'Fixed typo');
    $edited->set('status_and_visibility', 'draft');
    $edited->save();

    expect(reloadScheduledEntry($localization)->published())->toBeTrue();

    // And it stays live when it is saved by itself afterwards
    reloadScheduledEntry($localization)->save();

    expect(reloadScheduledEntry($localization)->published())->toBeTrue();
});

it('takes down a localization the unpublishing save of its origin would publish', function (): void {
    $origin = scheduledPage('publishes-on-cascade', 'published', ['unpublish_at' => '2026-06-15 16:00']);
    $localization = scheduledLocalization($origin, false);
    $localization->set('status_and_visibility', 'published');
    $localization->saveQuietly();

    (new ApplyScheduledPublishing)->handle();

    expect(reloadScheduledEntry($localization)->published())->toBeFalse();
});

it('counts a live localization that follows one that was not live', function (string $live): void {
    /** @var list<array{message: string, context: array<string, mixed>}> $logged */
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = ['message' => $event->message, 'context' => $event->context];
    });

    $origin = scheduledPage('counted-order-'.$live, 'published', ['unpublish_at' => '2026-06-15 16:00']);

    /** @var Statamic\Entries\Collection $collection */
    $collection = $origin->collection();
    $collection->sites(['default', 'health', 'health_nicu']);
    $collection->save();

    foreach (['health', 'health_nicu'] as $site) {
        /** @var Statamic\Entries\Entry $localization */
        $localization = $origin->makeLocalization($site);
        $localization->published($site === $live);
        $localization->saveQuietly();
    }

    (new ApplyScheduledPublishing)->handle();

    $summary = collect($logged)->firstWhere('message', 'Applied scheduled publishing.');

    expect($summary['context'] ?? null)->toMatchArray(['unpublished' => 2]);
})->with([
    'the second one live' => ['health_nicu'],
    'the first one live' => ['health'],
]);

it('leaves an unpublished legacy entry unpublished when the draft default is filled in', function (): void {
    $legacy = scheduledPage('legacy-draft', 'draft');
    $legacy->remove('status_and_visibility');
    $legacy->saveQuietly();

    $edited = reloadScheduledEntry($legacy);
    $edited->set('status_and_visibility', 'draft');
    $edited->save();

    expect(reloadScheduledEntry($legacy)->published())->toBeFalse();
});

it('keeps a legacy localization live when its unpublished origin stores an empty status', function (): void {
    $origin = scheduledPage('empty-status', 'draft');
    $origin->set('status_and_visibility', '');
    $origin->saveQuietly();

    $localization = scheduledLocalization($origin, true);

    $edited = reloadScheduledEntry($origin);
    $edited->set('status_and_visibility', 'draft');
    $edited->save();

    expect(reloadScheduledEntry($localization)->published())->toBeTrue();
});

it('takes down a live localization when its unpublished origin already stores draft', function (): void {
    $origin = scheduledPage('stored-draft', 'draft');
    $localization = scheduledLocalization($origin, true);

    $edited = reloadScheduledEntry($origin);
    $edited->set('title', 'Edited');
    $edited->save();

    expect(reloadScheduledEntry($localization)->published())->toBeFalse();
});

it('forgets that an origin was legacy once a later save of it finds a stored status', function (): void {
    $origin = scheduledPage('no-longer-legacy', 'draft');
    $origin->remove('status_and_visibility');
    $origin->saveQuietly();

    $localization = scheduledLocalization($origin, true);

    $first = reloadScheduledEntry($origin);
    $first->set('status_and_visibility', 'draft');
    $first->save();

    // Take back the status the first save left on the localization, so it follows the origin again
    $following = reloadScheduledEntry($localization);
    $following->remove('status_and_visibility');
    $following->published(true);
    $following->saveQuietly();

    $second = reloadScheduledEntry($origin);
    $second->set('title', 'Edited again');
    $second->save();

    expect(reloadScheduledEntry($localization)->published())->toBeFalse();
});
