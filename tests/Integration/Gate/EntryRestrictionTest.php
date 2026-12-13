<?php

declare(strict_types=1);

use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\View;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Contracts\Auth\User;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use UAMSWeb\Aether\Publishing\Contracts\SuppliesEntryRestrictions;
use UAMSWeb\Aether\Publishing\Http\Middleware\ProtectEntry;
use UAMSWeb\Aether\Publishing\Support\Entries\EntryAccess;
use UAMSWeb\Aether\Publishing\Support\Entries\Restriction;
use UAMSWeb\Aether\Publishing\Tags\CanViewEntry;

/**
 * Entries another package restricts to chosen users, roles and groups: what the gate serves.
 *
 * @command  vendor/bin/pest tests/Integration/Gate/EntryRestrictionTest.php
 */
uses(MockeryPHPUnitIntegration::class);

beforeEach(function (): void {
    restrictedCollections();
});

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
