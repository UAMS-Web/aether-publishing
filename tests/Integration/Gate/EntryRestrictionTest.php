<?php

declare(strict_types=1);

use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\View;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Contracts\Auth\User;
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
use UAMSWeb\Aether\Publishing\Contracts\SuppliesEntryRestrictions;
use UAMSWeb\Aether\Publishing\Http\Middleware\MarkProtectedEntryUncacheable;
use UAMSWeb\Aether\Publishing\Http\Middleware\ProtectEntry;
use UAMSWeb\Aether\Publishing\Support\Entries\EntryAccess;
use UAMSWeb\Aether\Publishing\Support\Entries\Restriction;
use UAMSWeb\Aether\Publishing\Tags\CanViewEntry;

/**
 * Entries another package restricts to chosen users, roles and groups: what the
 * gate serves, what listings drop, and what the tag answers.
 *
 * @command  vendor/bin/pest tests/Integration/Gate/EntryRestrictionTest.php
 */
uses(MockeryPHPUnitIntegration::class);

beforeEach(function (): void {
    foreach (['pages', 'posts', 'people', 'knowledge_bases'] as $handle) {
        Collection::make($handle)->save();
    }

    /** @var Statamic\Entries\Collection $collection */
    $collection = Collection::make('restricted_probe');
    $collection->sites(['default']);
    $collection->routes('{slug}');
    $collection->save();
});

/**
 * Persist a published entry whose id and slug are the given name.
 *
 * @param  array<string, mixed>  $data
 */
function restrictedProbe(string $name, array $data = []): Entry
{
    /** @var Entry $entry */
    $entry = EntryFacade::make();
    $entry->collection('restricted_probe');
    $entry->id($name);
    $entry->slug($name);
    $entry->locale('default');
    $entry->published(true);
    $entry->data($data + ['title' => 'Probe '.$name]);
    $entry->saveQuietly();

    return $entry;
}

/**
 * Run the gate on a request bound to the entry.
 */
function restrictedGate(Entry $entry, ?Request $request = null): Symfony\Component\HttpFoundation\Response
{
    $request ??= Request::create('http://localhost/probe');
    $route = Mockery::mock(Route::class);
    $route->shouldReceive('parameter')->with('entry')->andReturn($entry);
    $request->setRouteResolver(fn () => $route);

    return app(ProtectEntry::class)->handle($request, fn (): ResponseFactory|Response => response('ENTRY BODY'));
}

it('admits a visitor matching a selected category and refuses another', function (Restriction $restriction, array $match, array $miss): void {
    /** @var array{string|int, 1?: list<string>, 2?: list<string>} $match */
    /** @var array{string|int, 1?: list<string>, 2?: list<string>} $miss */
    expect($restriction->admits(restrictionUser(...$match)))->toBeTrue()
        ->and($restriction->admits(restrictionUser(...$miss)))->toBeFalse();
})->with([
    'users' => [new Restriction(users: ['ann']), ['ann'], ['bob']],
    'users with a numeric id' => [new Restriction(users: ['7']), [7], [8]],
    'roles' => [new Restriction(roles: ['nurse']), ['ann', ['nurse']], ['bob', ['porter']]],
    'groups' => [new Restriction(groups: ['cardiology']), ['ann', [], ['cardiology']], ['bob', [], ['oncology']]],
    'an id that only compares equal as a number' => [new Restriction(users: ['10']), ['10'], ['10.0']],
    'any one of several' => [new Restriction(['ann'], ['nurse'], ['cardiology']), ['cy', [], ['cardiology']], ['bob']],
]);

it('refuses a signed-in visitor when every list is empty', function (): void {
    $entry = restrictedProbe('closed');
    supplyRestrictions(['closed' => new Restriction]);
    restrictionActingAs('ann', ['nurse'], ['cardiology']);

    $response = restrictedGate($entry);

    expect($response->getStatusCode())->toBe(403);
});

it('answers a refused visitor with the message and nothing of the entry', function (): void {
    restrictedProbe('staff-only', ['content' => 'SECRET CONTENT']);
    supplyRestrictions(['staff-only' => new Restriction(users: ['ann'], message: 'Staff <only>.')]);
    restrictionActingAs(null);

    $response = $this->get('/staff-only');

    $response->assertForbidden();
    $response->assertHeader('X-Statamic-Private', 'true');
    $response->assertSee('Staff &lt;only&gt;.', false);
    $response->assertDontSee('SECRET CONTENT');
    $response->assertDontSee('Probe staff-only');
});

it('falls back to a default message', function (): void {
    $entry = restrictedProbe('quiet');
    supplyRestrictions(['quiet' => new Restriction]);
    restrictionActingAs(null);

    expect(restrictedGate($entry)->getContent())->toContain('This content is restricted.');
});

it("shows the host's refusal view when the host has one", function (): void {
    $entry = restrictedProbe('branded');
    supplyRestrictions(['branded' => new Restriction(message: 'No entry.')]);
    restrictionActingAs(null);
    View::addLocation(dirname(__DIR__, 2).'/Support/views');

    expect(restrictedGate($entry)->getContent())->toContain('HOST REFUSAL branded No entry.');
});

it('serves an admitted visitor and keeps the page out of the static cache', function (): void {
    $entry = restrictedProbe('members');
    supplyRestrictions(['members' => new Restriction(groups: ['cardiology'])]);
    restrictionActingAs('ann', groups: ['cardiology']);
    $request = Request::create('http://localhost/probe');

    $response = restrictedGate($entry, $request);

    expect($response->getContent())->toBe('ENTRY BODY')
        ->and($response->headers->get('X-Statamic-Private'))->toBe('true')
        ->and($request->attributes->get(ProtectEntry::PRIVATE_ATTRIBUTE))->toBeTrue();
});

it('serves those who may publish the collection', function (array $permissions, bool $super): void {
    /** @var list<string> $permissions */
    $entry = restrictedProbe('editors');
    supplyRestrictions(['editors' => new Restriction]);
    restrictionActingAs('ed', permissions: $permissions, super: $super);

    expect(restrictedGate($entry)->getContent())->toBe('ENTRY BODY');
})->with([
    'a publisher' => [['publish restricted_probe entries'], false],
    'a super user' => [[], true],
]);

it('leaves an unrestricted entry public and cacheable', function (): void {
    $entry = restrictedProbe('open');
    supplyRestrictions(['other' => new Restriction]);
    restrictionActingAs(null);

    $response = restrictedGate($entry);

    expect($response->getContent())->toBe('ENTRY BODY')
        ->and($response->headers->has('X-Statamic-Private'))->toBeFalse();
});

it('refuses before asking for a password', function (): void {
    $entry = restrictedProbe('both', ['password_protected' => true]);
    supplyRestrictions(['both' => new Restriction(message: 'Members only.')]);
    restrictionActingAs(null);

    $response = restrictedGate($entry);

    expect($response->getStatusCode())->toBe(403)
        ->and($response->getContent())->not->toContain('Password Required')
        ->and($response->headers->has('X-Statamic-Protected'))->toBeFalse();
});

it('requires every supplier that restricts an entry to admit the visitor', function (): void {
    $entry = restrictedProbe('twice');
    supplyRestrictions(['twice' => new Restriction(users: ['ann'], message: 'First.')]);
    supplyRestrictions(['twice' => new Restriction(users: ['bob'], message: 'Second.')], 'test.more-restrictions');
    restrictionActingAs('ann');

    expect(restrictedGate($entry)->getContent())->toContain('Second.');
});

it('fails loudly when a tagged class is not a supplier', function (): void {
    $entry = restrictedProbe('wrongly-tagged');
    app()->instance('test.wrong', new stdClass);
    app()->tag(['test.wrong'], SuppliesEntryRestrictions::TAG);
    restrictionActingAs(null);

    expect(fn () => app(EntryAccess::class)->canView($entry))
        ->toThrow(
            LogicException::class,
            'stdClass is tagged aether-publishing.entry-restrictions and does not implement '.SuppliesEntryRestrictions::class
        );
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

it('asks for its suppliers once per request', function (): void {
    $entry = restrictedProbe('open');
    $resolved = 0;
    app()->bind('test.counted', function () use (&$resolved): SuppliesEntryRestrictions {
        $resolved++;

        return new FakeEntryRestrictions([]);
    });
    app()->tag(['test.counted'], SuppliesEntryRestrictions::TAG);

    // Asked for twice, as a menu calling the tag for each of its items does
    app(EntryAccess::class)->isRestricted($entry);
    app(EntryAccess::class)->isRestricted($entry);

    expect($resolved)->toBe(1);
});

it('takes a group answer that is only truthy', function (): void {
    $user = Mockery::mock(User::class);
    $user->shouldReceive('getAuthIdentifier')->andReturn('ann');
    $user->shouldReceive('isInGroup')->andReturn(1);

    expect(new Restriction(groups: ['cardiology'])->admits(mustBe(User::class, $user, 'the user double')))->toBeTrue();
});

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

it('looks a numbered entry up by its id as text', function (): void {
    $entry = Mockery::mock(Entry::class);
    EntryFacade::shouldReceive('find')->withArgs(fn (mixed $id): bool => $id === '42')->once()->andReturn($entry);
    app()->instance(EntryAccess::class, Mockery::mock(EntryAccess::class)->shouldReceive('canView')->andReturn(true)->getMock());

    $tag = new CanViewEntry;
    $tag->setContext([]);
    $tag->setParameters(['id' => 42]);

    expect($tag->index())->toBeTrue();
});

it('answers no for an id that is not a single value', function (): void {
    $tag = new CanViewEntry;
    $tag->setContext([]);
    $tag->setParameters(['id' => ['mine']]);

    expect($tag->index())->toBeFalse();
});

it('leaves a page with no entry behind it alone', function (): void {
    $route = Mockery::mock(Route::class);
    $route->shouldReceive('parameter')->with('entry')->andReturn(null);
    $request = Request::create('http://localhost/probe');
    $request->setRouteResolver(fn () => $route);

    $response = app(ProtectEntry::class)->handle($request, fn (): Response => response('PAGE'));

    expect($response->getContent())->toBe('PAGE')
        ->and($response->headers->has('X-Statamic-Private'))->toBeFalse()
        ->and($request->attributes->get(ProtectEntry::PRIVATE_ATTRIBUTE))->not->toBeTrue();
});

it('keeps an editors-only value written by hand out of listings too', function (mixed $stored): void {
    restrictedProbe('open', ['editors_only' => false]);
    restrictedProbe('closed', ['editors_only' => $stored]);
    restrictionActingAs(null);

    expect(app(EntryAccess::class)->hiddenEntryIds())->toBe(['closed']);
})->with(['the toggle' => true, 'the text true' => 'true', 'the text yes' => 'yes', 'one' => 1]);
