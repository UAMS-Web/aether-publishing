<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Statamic\Entries\Entry;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use Statamic\Query\Builder;

/**
 * A user without `publish {collection} entries` cannot turn Published on through the
 * Control Panel, now that no listener here enforces it: Statamic's own controllers do.
 *
 * @command  vendor/bin/pest tests/Integration/Publishing/PublishPermissionCpRoutesTest.php
 */
/**
 * A Control Panel route's address.
 *
 * @param  array<int, string>  $parameters
 */
function cpUrl(string $name, array $parameters): string
{
    return mustBeString(cp_route($name, $parameters), 'the route');
}

beforeEach(function (): void {
    Queue::fake();
    config(['statamic.users.repositories.file.paths.roles' => $this->fakeStacheDirectory.'/roles.yaml']);

    Collection::make('cp_probe')->save();

    /** @var Statamic\Fields\Blueprint $blueprint */
    $blueprint = Blueprint::makeFromFields([
        'title' => ['type' => 'text'],
        'slug' => ['type' => 'slug'],
        'editors_only' => ['type' => 'toggle'],
    ]);
    $blueprint->setHandle('cp_probe');
    $blueprint->setNamespace('collections.cp_probe');
    $blueprint->save();

    /** @var Statamic\Auth\File\Role $role */
    $role = Role::make('contributor');
    $role->permissions([
        'access cp', 'view cp_probe entries', 'edit cp_probe entries', 'create cp_probe entries',
    ]);
    $role->save();

    /** @var Statamic\Auth\File\User $user */
    $user = User::make();
    $user->id('contributor-user');
    $user->email('contributor@example.com');
    $user->assignRole('contributor');
    $user->save();
    $this->actingAs($user);
});

it('saves a new entry unpublished, whatever the switch says', function (): void {
    $response = $this->postJson(cpUrl('collections.entries.store', ['cp_probe', 'default']), [
        'title' => 'Mine',
        'slug' => 'mine',
        'published' => true,
    ]);

    $response->assertSuccessful();

    /** @var Builder $query */
    $query = EntryFacade::query();
    $query->where('slug', 'mine');

    $entry = mustBe(Entry::class, $query->first(), 'the saved entry');

    expect($entry->published())->toBeFalse();
});

it('leaves the switch of an existing entry as it was', function (bool $stored): void {
    /** @var Entry $entry */
    $entry = EntryFacade::make();
    $entry->collection('cp_probe');
    $entry->id('existing');
    $entry->slug('existing');
    $entry->published($stored);
    $entry->data(['title' => 'Before']);
    $entry->saveQuietly();

    $response = $this->patchJson(mustBeString($entry->updateUrl(), 'the update address'), [
        'title' => 'After',
        'slug' => 'existing',
        'published' => ! $stored,
    ]);

    $response->assertSuccessful();

    /** @var Entry $found */
    $found = EntryFacade::find('existing');

    expect($found->get('title'))->toBe('After')
        ->and($found->published())->toBe($stored);
})->with(['unpublished' => false, 'published' => true]);

it('keeps a published editors-only entry restricted', function (): void {
    /** @var Entry $entry */
    $entry = EntryFacade::make();
    $entry->collection('cp_probe');
    $entry->id('internal');
    $entry->slug('internal');
    $entry->published(true);
    $entry->data(['title' => 'Internal', 'editors_only' => true]);
    $entry->saveQuietly();

    $this->patchJson(mustBeString($entry->updateUrl(), 'the update address'), [
        'title' => 'Internal',
        'slug' => 'internal',
        'editors_only' => false,
    ])->assertSuccessful();

    /** @var Entry $found */
    $found = EntryFacade::find('internal');

    expect($found->get('editors_only'))->toBeTrue();
});
