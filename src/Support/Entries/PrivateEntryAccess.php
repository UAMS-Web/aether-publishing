<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Publishing\Support\Entries;

use Illuminate\Support\Facades\Gate;
use Statamic\Contracts\Auth\User;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Exceptions\BlueprintNotFoundException;
use Statamic\Facades\User as UserFacade;
use UAMSWeb\Aether\Publishing\Http\Middleware\MarkProtectedEntryUncacheable;
use UAMSWeb\Aether\Publishing\Http\Middleware\ProtectEntry;
use UAMSWeb\Aether\Publishing\Listeners\RevertPublisherOnlyChanges;
use UAMSWeb\Aether\Publishing\Tags\CanViewPrivateEntry;

/**
 * The single source of truth for who may view an editors-only entry (UAMS-Web/uams-statamic-archive#223, UAMS-Web/uams-statamic-archive#1152).
 *
 * An editors-only entry is live (`published`) but restricted: it must never leak to
 * the public, yet it stays reachable (and visible in the primary nav) for the
 * privileged users who can open it. {@see ProtectEntry}
 * enforces the 404 for the front-end request; {@see CanViewPrivateEntry}
 * drives the nav's per-item visibility. Both defer here so the nav can never show
 * an editors-only entry the middleware would then 404 (or hide one it would serve).
 */
class PrivateEntryAccess
{
    /**
     * Whether the entry is restricted to those who may view it.
     *
     * The one place the gate reads the access field. `value()` rather than `get()`,
     * so a localization reads its origin's value.
     *
     * @param  Entry  $entry  The entry being read
     * @return bool Whether the entry is editors-only
     */
    public function isPrivate(Entry $entry): bool
    {
        // Cast rather than compared, so a truthy value written by hand still restricts
        return (bool) $entry->value('editors_only');
    }

    /**
     * Whether the current user may view an editors-only entry.
     *
     * A super user always may; otherwise the user must be able to *publish* the
     * entry, as Statamic's own policy decides it, the capability that separates an
     * editor (who may see private content) from a lesser role such as `contributor`,
     * which holds `view`/`edit` to author drafts but must not read others'
     * editors-only entries (WordPress's `read_private_posts`). Another author's entry
     * takes `publish other authors {collection} entries`, the same answer
     * {@see RevertPublisherOnlyChanges} gives for changing it. Guests, and a missing
     * entry/collection, never may.
     *
     * @param  Entry|null  $entry  The editors-only entry in question
     * @return bool Whether the current user is permitted to view it
     */
    public function canView(?Entry $entry): bool
    {
        if (! $entry instanceof Entry) {
            return false;
        }

        $user = UserFacade::current();

        if (! $user instanceof User) {
            return false;
        }

        if ($user->isSuper()) {
            MarkProtectedEntryUncacheable::varyByVisitor();

            return true;
        }

        if (! $entry->collection() instanceof Collection) {
            return false;
        }

        // The policy reads the entry's blueprint. An entry naming one that no longer exists is
        // refused rather than letting the page that asked fail
        try {
            $mayPublish = Gate::forUser($user)->allows('publish', $entry);
        } catch (BlueprintNotFoundException $blueprintNotFoundException) {
            report($blueprintNotFoundException);

            return false;
        }

        if (! $mayPublish) {
            return false;
        }

        // Whatever asked is about to show this visitor what others may not see
        MarkProtectedEntryUncacheable::varyByVisitor();

        return true;
    }
}
