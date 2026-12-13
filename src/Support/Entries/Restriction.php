<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Publishing\Support\Entries;

use Statamic\Contracts\Auth\User;

/**
 * Who may read one restricted entry, and what everyone else is told.
 *
 * A user matching any of the three lists is admitted. With all three empty, the
 * restriction admits nobody; those who may publish the entry's collection are let
 * through by {@see EntryAccess}, not by the restriction.
 */
final readonly class Restriction
{
    /**
     * Create a restriction.
     *
     * @param  list<string>  $users  The ids of the users admitted
     * @param  list<string>  $roles  The handles of the roles admitted, held directly or through a group
     * @param  list<string>  $groups  The handles of the user groups admitted
     * @param  string  $message  What a refused visitor is shown; empty for the default text
     */
    public function __construct(
        public array $users = [],
        public array $roles = [],
        public array $groups = [],
        public string $message = '',
    ) {}

    /**
     * Whether a user is on any of the three lists.
     *
     * @param  User  $user  The signed-in user
     * @return bool Whether the restriction admits them
     */
    public function admits(User $user): bool
    {
        $id = $user->getAuthIdentifier();

        if (is_scalar($id) && \in_array((string) $id, $this->users, true)) {
            return true;
        }

        if (array_any($this->groups, fn (string $group): bool => (bool) $user->isInGroup($group))) {
            return true;
        }

        // roles() includes the roles a user holds through a group, which hasRole() leaves out
        return $user->roles()->keys()->intersect($this->roles)->isNotEmpty();
    }
}
