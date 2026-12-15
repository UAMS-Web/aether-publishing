<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Publishing\Listeners;

use Illuminate\Support\Facades\Gate;
use Statamic\Contracts\Auth\User;
use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaving;
use Statamic\Facades\User as UserFacade;
use UAMSWeb\Aether\Publishing\Jobs\ApplyScheduledPublishing;

/**
 * Puts back a change only someone who may publish the entry can make:
 * a `publish_at` / `unpublish_at` change (UAMS-Web/uams-statamic-archive#2552), and
 * turning `editors_only` off.
 *
 * Statamic itself stops anyone else from turning the Published switch on, but lets them
 * save every other field. A scheduled publish is a deferred publish, applied by
 * {@see ApplyScheduledPublishing} with no user, and turning `editors_only` off makes a
 * published entry public at once.
 */
class RevertPublisherOnlyChanges
{
    /**
     * Restore what this save changed and the user may not.
     */
    public function handle(EntrySaving $event): void
    {
        /** @var Entry $entry */
        $entry = $event->entry;

        $this->revertSchedule($entry);
        $this->revertLiftedRestriction($entry);
    }

    /**
     * Put back `editors_only` where this save turns it off for someone who may not publish.
     */
    private function revertLiftedRestriction(Entry $entry): void
    {
        // A localization that stored no value of its own was reading its origin's
        $original = $entry->getOriginal('editors_only');
        $origin = $entry->origin();
        $was = $original ?? ($origin instanceof Entry ? $origin->value('editors_only') : null);

        if (! $was || $entry->value('editors_only') || $this->canPublish($entry)) {
            return;
        }

        if ($original === null) {
            $entry->remove('editors_only');
        } else {
            $entry->set('editors_only', $original);
        }
    }

    /**
     * Put back the schedule fields this save changed, when the user may not publish.
     */
    private function revertSchedule(Entry $entry): void
    {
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
     * Whether the current actor may publish this entry, as Statamic's own policy decides it.
     *
     * A user-less save (CLI / import / programmatic) always may. Otherwise the answer is
     * Statamic's `publish` ability, so another author's entry takes
     * `publish other authors {collection} entries`, and a super user or a holder of
     * `configure collections` may.
     */
    private function canPublish(Entry $entry): bool
    {
        $user = UserFacade::current();

        if (! $user instanceof User || ! $entry->collection() instanceof Collection) {
            return true;
        }

        return Gate::forUser($user)->allows('publish', $this->withStoredAuthor($entry));
    }

    /**
     * The entry with the author it was stored with, so a save cannot take another author's
     * entry by naming the actor in the same request. A new entry has no stored author and is
     * judged as it is.
     */
    private function withStoredAuthor(Entry $entry): Entry
    {
        if ($entry->getOriginal() === []) {
            return $entry;
        }

        $stored = clone $entry;

        // A localization that stored no author of its own goes on reading its origin's, and one
        // that stored an empty author has none, so the key's presence decides, not its value
        if (array_key_exists('author', (array) $entry->getOriginal())) {
            $stored->set('author', $entry->getOriginal('author'));
        } else {
            $stored->remove('author');
        }

        return $stored;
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
