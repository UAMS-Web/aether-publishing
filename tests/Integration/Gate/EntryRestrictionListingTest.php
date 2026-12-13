<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Contracts\Search\Result;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Scope as ScopeFacade;
use Statamic\Facades\Search;
use Statamic\Query\Builder;
use Statamic\Query\Scopes\Scope;
use Statamic\Search\Index;
use Statamic\Search\PlainResult;
use Statamic\Search\QueryBuilder;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use UAMSWeb\Aether\Publishing\Http\Middleware\MarkProtectedEntryUncacheable;
use UAMSWeb\Aether\Publishing\Support\Entries\EntryAccess;
use UAMSWeb\Aether\Publishing\Support\Entries\Restriction;
use UAMSWeb\Aether\Publishing\Tags\CanViewEntry;

/**
 * Restricted and editors-only entries in listings and templates: what is dropped, and what
 * stays out of the static cache.
 *
 * @command  vendor/bin/pest tests/Integration/Gate/EntryRestrictionListingTest.php
 */
uses(MockeryPHPUnitIntegration::class);

beforeEach(function (): void {
    restrictedCollections();
});

it('reports what is kept from the public', function (): void {
    $open = restrictedProbe('open');
    $private = restrictedProbe('private', ['editors_only' => true]);
    $limited = restrictedProbe('limited');
    supplyRestrictions(['limited' => new Restriction]);

    $access = app(EntryAccess::class);

    expect($access->isRestricted($open))->toBeFalse()
        ->and($access->isRestricted($private))->toBeTrue()
        ->and($access->isRestricted($limited))->toBeTrue();
});

/**
 * Four probes: one open, one the reader `ann` is on the list of, one they are not, and one private.
 */
function restrictedListing(): void
{
    restrictedProbe('open');
    restrictedProbe('mine');
    restrictedProbe('theirs');
    restrictedProbe('private', ['editors_only' => true]);
    supplyRestrictions([
        'mine' => new Restriction(users: ['ann']),
        'theirs' => new Restriction(users: ['bob']),
        'deleted' => new Restriction,
    ]);
    restrictionActingAs('ann');
}

/**
 * A query over the probe collection.
 */
function restrictedQuery(): Builder
{
    /** @var Builder $query */
    $query = EntryFacade::query();
    $query->where('collection', 'restricted_probe');

    return $query;
}

/**
 * The ids in a listing's results, sorted, whether entries or search results.
 *
 * @return list<string>
 */
function restrictedIds(mixed $results): array
{
    $ids = [];

    foreach (mustBe(Illuminate\Support\Collection::class, $results, 'the results') as $result) {
        if ($result instanceof PlainResult) {
            $ids[] = str_replace('entry::', '', mustBeString($result->getQueryableValue('reference'), 'its reference'));

            continue;
        }

        $item = $result instanceof Result ? $result->getSearchable() : $result;
        $ids[] = mustBeString(mustBe(Entry::class, $item, 'a listed entry')->id(), 'its id');
    }

    sort($ids);

    return $ids;
}

/**
 * The `hide_unreadable_entries` scope, as a listing resolves it by handle.
 */
function hideUnreadableScope(): Scope
{
    return mustBe(Scope::class, ScopeFacade::find('hide_unreadable_entries'), 'the scope');
}

it('drops unreadable entries from a listing', function (): void {
    restrictedListing();

    $query = restrictedQuery();
    hideUnreadableScope()->apply($query, []);

    expect(restrictedIds($query->get()))->toBe(['mine', 'open']);
});

it('drops unreadable entries from search results', function (bool $supplemented): void {
    restrictedListing();
    config([
        'statamic.search.drivers.local.path' => $this->fakeStacheDirectory.'/search',
        'statamic.search.indexes.probe' => ['driver' => 'local', 'searchables' => ['collection:restricted_probe'], 'fields' => ['title']],
    ]);
    $index = mustBe(Index::class, Search::index('probe'), 'the index');
    $index->update();

    $query = mustBe(QueryBuilder::class, $index->search('Probe'), 'the search query');
    $query->withData($supplemented);

    hideUnreadableScope()->apply($query, []);

    expect(restrictedIds($query->get()))->toBe(['mine', 'open']);
})->with(['with entry data' => true, 'without entry data' => false]);

it('leaves a listing with nothing hidden as it was', function (): void {
    restrictedProbe('open');
    restrictionActingAs(null);

    $query = restrictedQuery();
    hideUnreadableScope()->apply($query, []);

    expect($query->count())->toBe(1);
});

it('ignores a value that is not a query', function (): void {
    // Through reflection, because the declared type rules out what a template could pass
    $apply = new ReflectionMethod(hideUnreadableScope(), 'apply');

    expect(fn (): mixed => $apply->invoke(hideUnreadableScope(), null, []))->not->toThrow(Throwable::class);
});

it('tells a template whether the visitor may read an entry', function (mixed $id, bool $answer): void {
    restrictedListing();

    $tag = new CanViewEntry;
    $tag->setContext([]);
    $tag->setParameters(['id' => $id]);

    expect($tag->index())->toBe($answer);
})->with([
    'an entry on the list' => ['mine', true],
    'an open entry' => ['open', true],
    "another person's entry" => ['theirs', false],
    'a private entry' => ['private', false],
    'no such entry' => ['missing', false],
    'no id' => [null, false],
]);

/**
 * The headers on a page rendered by a callback, as the static cache sees them.
 */
function restrictedPageHeaders(Closure $render): ResponseHeaderBag
{
    $request = Request::create('http://localhost/listing');
    app()->instance('request', $request);

    return (new MarkProtectedEntryUncacheable)->handle($request, function () use ($render): Response {
        $render();

        return response('LISTING');
    })->headers;
}

it('keeps a listing that shows a restricted entry to someone out of the static cache', function (string $id, array $permissions, bool $super): void {
    /** @var list<string> $permissions */
    restrictedProbe('mine');
    restrictedProbe('private', ['editors_only' => true]);
    supplyRestrictions(['mine' => new Restriction(users: ['ann'])]);
    restrictionActingAs('ann', permissions: $permissions, super: $super);

    $headers = restrictedPageHeaders(fn () => app(EntryAccess::class)->canView(mustBe(Entry::class, EntryFacade::find($id), 'the entry')));

    expect($headers->get('X-Statamic-Uncacheable'))->toBe('true');
})->with([
    'a restriction admits them' => ['mine', [], false],
    'a publisher and a private entry' => ['private', ['publish restricted_probe entries'], false],
    'a super user and a private entry' => ['private', [], true],
]);

it("leaves a guest's listing, and an open entry's, to the static cache", function (?string $user, string $id): void {
    restrictedProbe('open');
    restrictedProbe('mine');
    supplyRestrictions(['mine' => new Restriction(users: ['ann'])]);
    restrictionActingAs($user);

    $headers = restrictedPageHeaders(fn () => app(EntryAccess::class)->canView(mustBe(Entry::class, EntryFacade::find($id), 'the entry')));

    expect($headers->has('X-Statamic-Uncacheable'))->toBeFalse();
})->with([
    'a guest and a restricted entry' => [null, 'mine'],
    'a member and an open entry' => ['ann', 'open'],
]);

it('lists each hidden entry once, under a text id', function (): void {
    restrictedProbe('both', ['editors_only' => true]);
    // Numbered, as some entry drivers number theirs
    /** @var Entry $numbered */
    $numbered = EntryFacade::make();
    $numbered->collection('restricted_probe');
    $numbered->id(42);
    $numbered->slug('numbered');
    $numbered->locale('default');
    $numbered->data(['title' => 'Numbered', 'editors_only' => true]);
    $numbered->saveQuietly();
    supplyRestrictions(['both' => new Restriction]);
    restrictionActingAs(null);

    expect(app(EntryAccess::class)->hiddenEntryIds())->toEqualCanonicalizing(['both', '42'])
        ->each->toBeString();
});

it('keeps an editors-only value written by hand out of listings too', function (mixed $stored): void {
    restrictedProbe('open', ['editors_only' => false]);
    restrictedProbe('closed', ['editors_only' => $stored]);
    restrictionActingAs(null);

    expect(app(EntryAccess::class)->hiddenEntryIds())->toBe(['closed']);
})->with(['the toggle' => true, 'the text true' => 'true', 'the text yes' => 'yes', 'one' => 1]);
