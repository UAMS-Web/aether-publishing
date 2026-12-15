<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Hash;
use Statamic\Contracts\Auth\User;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\User as UserFacade;
use Statamic\Fields\Blueprint;
use UAMSWeb\Aether\Publishing\Http\Middleware\ProtectEntry;

/**
 * The request and entry doubles the access gate's test classes share.
 */

/**
 * Resolve a fresh middleware instance from the container.
 */
function protectEntryMiddleware(): ProtectEntry
{
    return app(ProtectEntry::class);
}

/**
 * Build a Mockery entry double mirroring the original `fakeEntry` helper.
 */
function protectEntryFakeEntry(bool $protected, string|int|null $id = 'entry-1', ?string $password = null, ?bool $editorsOnly = null, string $collectionHandle = 'posts', bool $selfOrigin = false): Entry
{
    $entry = Mockery::mock(Entry::class);
    // The middleware reads the gate fields via value() (origin fallback for the
    // localizable:false editors-only and password fields); PasswordVerifier reads the
    // password fields via get().
    $entry->shouldReceive('value')->with('editors_only')->andReturn($editorsOnly);
    $entry->shouldReceive('value')->with('password_protected')->andReturn($protected);
    $entry->shouldReceive('id')->andReturn($id);
    // ---
    // Store the password the way it is actually stored now. HashVisibilityPassword
    // hashes on EntrySaving (UAMS-Web/uams-statamic-archive#1862), and `wordpress-importer-archive#5` then removed the
    // plain-text comparison PasswordVerifier used to fall back to, so a plain
    // string here would be rejected, and this helper would be asserting against a
    // state no writer can produce.
    // ---
    $entry->shouldReceive('get')->with('visibility_password')
        ->andReturn($password === null ? null : Hash::make($password));
    $entry->shouldReceive('get')->with('is_password_hashed', false)->andReturn(true);
    // A root entry: passwordFieldOwner() walks the origin chain before verifying (UAMS-Web/uams-statamic-archive#1884).
    // $selfOrigin points the origin at the entry itself, as cyclic stored content can.
    $entry->shouldReceive('origin')->andReturn($selfOrigin ? $entry : null);

    $collection = Mockery::mock(Collection::class);
    $collection->shouldReceive('handle')->andReturn($collectionHandle);
    $entry->shouldReceive('collection')->andReturn($collection);
    // What Statamic's entry policy reads: a blueprint with no author field
    $entry->shouldReceive('collectionHandle')->andReturn($collectionHandle);
    $blueprint = Mockery::mock(Blueprint::class);
    $blueprint->shouldReceive('hasField')->with('author')->andReturn(false);
    $entry->shouldReceive('blueprint')->andReturn($blueprint);

    return mustBe(Entry::class, $entry, 'the entry double');
}

/**
 * Fake the current CP user (null = guest) for the private-visibility check.
 *
 * @param  array<int, string>  $permissions
 */
function protectEntryActingAs(?bool $super, array $permissions = []): void
{
    if ($super === null) {
        UserFacade::shouldReceive('current')->andReturn(null);

        return;
    }

    $user = Mockery::mock(User::class);
    $user->shouldReceive('isSuper')->andReturn($super);
    $user->shouldReceive('hasPermission')->andReturnUsing(fn (string $p): bool => in_array($p, $permissions, true));

    UserFacade::shouldReceive('current')->andReturn($user);

    // Statamic's entry policy passes the current user back through the facade
    UserFacade::shouldReceive('fromUser')->andReturnArg(0);
}

/**
 * Bind a matched route on the request whose `entry` parameter is absent,
 * mirroring the data-driven catch-all (it binds `segments` instead).
 */
function protectEntryBindRouteWithoutEntryParameter(Request $request): void
{
    $route = Mockery::mock(Route::class);
    $route->shouldReceive('parameter')->with('entry')->andReturn(null);
    $request->setRouteResolver(fn () => $route);
}

/**
 * Create a request for the given URL with a matched route that has no `entry`.
 */
function protectEntryRequestWithoutEntryParameter(string $url): Request
{
    $request = Request::create($url);
    protectEntryBindRouteWithoutEntryParameter($request);

    return $request;
}

/**
 * A password post for an entry from a fixed client address, with a matched route
 * that has no `entry` parameter.
 */
function protectEntryPasswordPost(string $url, string $password, string $ip): Request
{
    $request = Request::create($url, 'POST', ['password' => $password], [], [], ['REMOTE_ADDR' => $ip]);
    protectEntryBindRouteWithoutEntryParameter($request);

    return $request;
}
