<?php

declare(strict_types=1);

use Statamic\Contracts\Auth\User;
use Statamic\Entries\Entry;
use Statamic\Facades\User as UserFacade;
use UAMSWeb\Aether\Publishing\Contracts\SuppliesEntryRestrictions;
use UAMSWeb\Aether\Publishing\Support\Entries\Restriction;

/**
 * A restriction supplier standing in for another package's, keyed by entry id.
 */
final class FakeEntryRestrictions implements SuppliesEntryRestrictions
{
    /**
     * @param  array<string, Restriction>  $restrictions  The restriction of each restricted entry, by id
     */
    public function __construct(private readonly array $restrictions) {}

    public function restrictionFor(Entry $entry): ?Restriction
    {
        $id = $entry->id();

        return is_string($id) ? ($this->restrictions[$id] ?? null) : null;
    }

    public function restrictedEntryIds(): iterable
    {
        return array_keys($this->restrictions);
    }
}

/**
 * Tag a supplier in the container under a name of its own.
 *
 * @param  array<string, Restriction>  $restrictions
 */
function supplyRestrictions(array $restrictions, string $name = 'test.restrictions'): void
{
    app()->instance($name, new FakeEntryRestrictions($restrictions));
    app()->tag([$name], SuppliesEntryRestrictions::TAG);
}

/**
 * Fake the signed-in user (null = guest) with an id, roles, groups and permissions.
 *
 * @param  list<string>  $roles
 * @param  list<string>  $groups
 * @param  list<string>  $permissions
 */
function restrictionActingAs(?string $id, array $roles = [], array $groups = [], array $permissions = [], bool $super = false): void
{
    if ($id === null) {
        UserFacade::shouldReceive('current')->andReturn(null);

        return;
    }

    UserFacade::shouldReceive('current')->andReturn(restrictionUser($id, $roles, $groups, $permissions, $super));
}

/**
 * A user double.
 *
 * @param  list<string>  $roles
 * @param  list<string>  $groups
 * @param  list<string>  $permissions
 */
function restrictionUser(string|int $id, array $roles = [], array $groups = [], array $permissions = [], bool $super = false): User
{
    $user = Mockery::mock(User::class);
    $user->shouldReceive('getAuthIdentifier')->andReturn($id);
    $user->shouldReceive('isSuper')->andReturn($super);
    $user->shouldReceive('isInGroup')->andReturnUsing(fn (string $group): bool => in_array($group, $groups, true));
    $user->shouldReceive('roles')->andReturn(collect($roles)->flip());
    $user->shouldReceive('hasPermission')->andReturnUsing(fn (string $p): bool => in_array($p, $permissions, true));

    return mustBe(User::class, $user, 'the user double');
}
