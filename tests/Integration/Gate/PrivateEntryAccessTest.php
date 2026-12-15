<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Statamic\Contracts\Auth\User;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Exceptions\BlueprintNotFoundException;
use Statamic\Facades\User as UserFacade;
use Statamic\Fields\Blueprint;
use UAMSWeb\Aether\Publishing\Support\Entries\PrivateEntryAccess;

uses(MockeryPHPUnitIntegration::class);

covers(PrivateEntryAccess::class);

/**
 * Who may view a `private` entry, per UAMSWeb\Aether\Publishing\Support\Entries\PrivateEntryAccess.
 *
 * The user and entry are doubles, so these never touch the Stache.
 *
 * @command  vendor/bin/pest tests/Integration/Gate/PrivateEntryAccessTest.php
 */

/**
 * Make `$user` the current user.
 */
function privateEntryUser(mixed $user): void
{
    UserFacade::shouldReceive('current')->andReturn($user);

    // Statamic's entry policy passes the current user back through the facade
    UserFacade::shouldReceive('fromUser')->andReturnArg(0);
}

/**
 * A user double that is or is not a super user, holding only `$permissions`.
 *
 * @param  list<string>  $permissions
 */
function privateEntryViewer(bool $super, array $permissions = []): User
{
    /** @var User&MockInterface $user */
    $user = Mockery::mock(User::class);
    $user->shouldReceive('isSuper')->andReturn($super);
    $user->shouldReceive('id')->andReturn('viewer');
    $user->shouldReceive('hasPermission')->andReturnUsing(
        fn (string $permission): bool => in_array($permission, $permissions, true)
    );

    return $user;
}

/**
 * An entry double in a collection with the given handle, or in no collection. A list of
 * author ids gives its blueprint an author field holding them.
 *
 * @param  ?list<string>  $authors
 */
function privateEntryIn(mixed $handle, ?array $authors = null): Entry
{
    /** @var Entry&MockInterface $entry */
    $entry = Mockery::mock(Entry::class);

    if ($handle === false) {
        $entry->shouldReceive('collection')->andReturnNull();

        return $entry;
    }

    $collection = Mockery::mock(Collection::class);
    $collection->shouldReceive('handle')->andReturn($handle);
    $entry->shouldReceive('collection')->andReturn($collection);
    // What Statamic's entry policy reads
    $entry->shouldReceive('collectionHandle')->andReturn($handle);
    $blueprint = Mockery::mock(Blueprint::class);
    $blueprint->shouldReceive('hasField')->with('author')->andReturn($authors !== null);
    $entry->shouldReceive('blueprint')->andReturn($blueprint);
    $entry->shouldReceive('authors')->andReturn(collect($authors));

    return $entry;
}

it('denies a missing entry without looking up the user', function (): void {
    UserFacade::shouldReceive('current')->never();

    expect((new PrivateEntryAccess)->canView(null))->toBeFalse();
});

it('denies a guest', function (): void {
    privateEntryUser(null);

    expect((new PrivateEntryAccess)->canView(privateEntryIn('news')))->toBeFalse();
});

it('allows a super user whatever the collection', function (): void {
    privateEntryUser(privateEntryViewer(true));

    expect((new PrivateEntryAccess)->canView(privateEntryIn(false)))->toBeTrue();
});

it('allows a user who may publish the entry collection', function (): void {
    privateEntryUser(privateEntryViewer(false, ['publish news entries']));

    expect((new PrivateEntryAccess)->canView(privateEntryIn('news')))->toBeTrue();
});

it('denies a user who may only view or edit the collection, or publish another', function (): void {
    privateEntryUser(privateEntryViewer(false, ['view news entries', 'edit news entries', 'publish pages entries']));

    expect((new PrivateEntryAccess)->canView(privateEntryIn('news')))->toBeFalse();
});

it('denies a non-super user when the entry has no collection', function (): void {
    privateEntryUser(privateEntryViewer(false, ['publish news entries']));

    expect((new PrivateEntryAccess)->canView(privateEntryIn(false)))->toBeFalse();
});

it("denies another author's entry to someone who may publish only their own", function (): void {
    privateEntryUser(privateEntryViewer(false, ['publish news entries']));

    expect((new PrivateEntryAccess)->canView(privateEntryIn('news', ['someone-else'])))->toBeFalse();
});

it("allows another author's entry to someone who may publish other authors' entries", function (): void {
    privateEntryUser(privateEntryViewer(false, ['publish other authors news entries']));

    expect((new PrivateEntryAccess)->canView(privateEntryIn('news', ['someone-else'])))->toBeTrue();
});

it('allows an author who may publish their own entries', function (): void {
    privateEntryUser(privateEntryViewer(false, ['publish news entries']));

    expect((new PrivateEntryAccess)->canView(privateEntryIn('news', ['someone-else', 'viewer'])))->toBeTrue();
});

it('allows a user who may configure collections, as the Control Panel does', function (): void {
    privateEntryUser(privateEntryViewer(false, ['configure collections']));

    expect((new PrivateEntryAccess)->canView(privateEntryIn('news', ['someone-else'])))->toBeTrue();
});

it('refuses an entry that names a missing blueprint, and reports it', function (): void {
    Exceptions::fake();
    privateEntryUser(privateEntryViewer(false, ['publish news entries']));
    $entry = Mockery::mock(Entry::class);
    $entry->shouldReceive('collection')->andReturn(Mockery::mock(Collection::class));
    $entry->shouldReceive('blueprint')->andThrow(new BlueprintNotFoundException('gone', 'collections/news'));

    expect((new PrivateEntryAccess)->canView(mustBe(Entry::class, $entry, 'the entry double')))->toBeFalse();
    Exceptions::assertReported(BlueprintNotFoundException::class);
});
