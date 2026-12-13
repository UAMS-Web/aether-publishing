<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Publishing\Listeners;

use Statamic\Contracts\Auth\User;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaving;
use Statamic\Facades\User as UserFacade;
use UAMSWeb\Aether\Publishing\Jobs\ApplyScheduledPublishing;

/**
 * Puts back a `publish_at` / `unpublish_at` change made by a user who cannot publish
 * the entry's collection (UAMS-Web/uams-statamic-archive#2552).
 *
 * Statamic itself stops such a user from turning the Published switch on. A scheduled
 * publish is a deferred publish, and {@see ApplyScheduledPublishing} applies it with no
 * user, so the stored schedule has to be one a publisher set.
 */
class RevertScheduleFromNonPublisher
{
    /**
     * Restore the schedule fields this save changed, when the user may not publish.
     */
    public function handle(EntrySaving $event): void
    {
        /** @var Entry $entry */
        $entry = $event->entry;

        // Collect the schedule fields this save changed. Compared directly rather than with
        // `isDirty()`, which reads a removed data key as unchanged (null against null).
        // An unchanged field put back is set to the value it already holds, and the keys
        // are only looped over, so neither the filter nor the reindex decides anything.
        // @pest-mutate-ignore: UnwrapArrayFilter, UnwrapArrayValues
        $changed = array_values(array_filter(
            self::scheduleFields(),
            fn (string $field): bool => $entry->get($field) !== $entry->getOriginal($field),
        ));

        if ($changed === [] || $this->canPublish($entry)) {
            return;
        }

        // Restore each to its stored value, removing one that was not stored before. Clearing
        // a `publish_at` withdraws a publish rather than making one, so it is allowed.
        foreach ($changed as $field) {
            if ($field === 'publish_at' && $entry->get($field) === null) {
                continue;
            }

            $original = $entry->getOriginal($field);

            if ($original === null) {
                $entry->remove($field);
            } else {
                $entry->set($field, $original);
            }
        }
    }

    /**
     * Whether the current actor may publish the entry's collection.
     *
     * A user-less save (CLI / import / programmatic) and a super user always may;
     * otherwise the user must hold `publish {collection} entries`.
     */
    private function canPublish(Entry $entry): bool
    {
        $user = UserFacade::current();

        if (! $user instanceof User) {
            return true;
        }

        if ($user->isSuper()) {
            return true;
        }

        $collection = $entry->collection();

        if (! $collection instanceof Collection) {
            return true;
        }

        $handle = $collection->handle();

        return ! \is_string($handle) || $user->hasPermission('publish '.$handle.' entries');
    }

    /**
     * Fields that schedule a later publish or unpublish, applied by
     * {@see ApplyScheduledPublishing} (UAMS-Web/uams-statamic-archive#2552, UAMS-Web/uams-statamic-archive#2564).
     *
     * A method rather than a constant, so the mutation runner tests each item.
     *
     * @return list<string>
     */
    private static function scheduleFields(): array
    {
        return ['publish_at', 'unpublish_at'];
    }
}
