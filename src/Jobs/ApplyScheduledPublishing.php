<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Publishing\Jobs;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Fieldtype;
use Statamic\Stache\Query\EntryQueryBuilder;
use Throwable;
use UAMSWeb\Aether\Publishing\Listeners\RevertPublisherOnlyChanges;
use UAMSWeb\Aether\Publishing\ScheduledPublishingCollections;

/**
 * Publishes and unpublishes entries on their scheduled times, for the undated
 * collections that register with {@see ScheduledPublishingCollections}, today `people` (UAMS-Web/uams-statamic-archive#2552) and `pages` (UAMS-Web/uams-statamic-archive#2564).
 *
 * Those collections are undated, so Statamic's `date_behavior` cannot hold an entry
 * back until a go-live time. Their blueprints carry two optional fields instead,
 * `publish_at` and `unpublish_at`, and this job applies them: an entry whose
 * `publish_at` has passed is published, and one whose `unpublish_at` has passed is set
 * back to unpublished. When both have passed, the later of the two decides the outcome.
 *
 * A field is cleared once the job has applied it, so a schedule acts once. Without
 * that, an editor who unpublished an entry after its `publish_at` would see it
 * republished on the next run.
 *
 * The schedule fields are `localizable: false`, so only an origin carries them, and a
 * localization follows its origin (UAMS-Web/uams-statamic-archive#2621). Statamic stores Published
 * per localization, so this job writes it on each: a scheduled publish that publishes the origin
 * publishes its localizations too, and a scheduled unpublish takes every one of them down.
 *
 * Every transition is logged, and {@see RevertPublisherOnlyChanges} keeps only a schedule a
 * publisher set.
 *
 * Dispatched by the host's schedule.
 */
final class ApplyScheduledPublishing implements ShouldQueue
{
    use Queueable;

    /**
     * Every collection this job schedules: those registered with {@see ScheduledPublishingCollections}.
     *
     * An empty list schedules nothing and holds back no entry, so it is logged rather than left silent.
     *
     * @return list<string>
     */
    public static function collections(): array
    {
        $collections = app(ScheduledPublishingCollections::class)->all();

        // Say so when nothing is registered, because the run would otherwise look like it found nothing due
        if ($collections === []) {
            Log::warning('No collection is registered for scheduled publishing, so no schedule was applied.');
        }

        return $collections;
    }

    public function handle(): void
    {
        $now = Carbon::now();

        // Stop on an empty list, because an empty `whereIn()` matches every entry rather than none
        $collections = self::collections();
        if ($collections === []) {
            return;
        }

        // Read every entry with a schedule in the scheduled collections
        /** @var EntryQueryBuilder $query */
        $query = EntryFacade::query();
        $query->whereIn('collection', $collections);

        /** @var Collection<int, Entry> $entries */
        $entries = $query->get();

        $scheduled = $entries->filter(
            fn (Entry $entry): bool => $entry->get('publish_at') !== null || $entry->get('unpublish_at') !== null,
        );

        $published = 0;
        $unpublished = 0;

        $failed = 0;

        foreach ($scheduled as $entry) {
            // One entry whose save throws must not hold back everyone after it on every run
            try {
                $actions = $this->apply($entry, $now);
            } catch (Throwable $exception) {
                $failed++;
                Log::error('Could not apply a scheduled publishing change.', [
                    'id' => $entry->id(),
                    'collection' => $entry->collectionHandle(),
                    'exception' => $exception->getMessage(),
                ]);

                continue;
            }

            foreach ($actions as $action) {
                if ($action === 'published') {
                    $published++;
                } else {
                    $unpublished++;
                }
            }
        }

        Log::info('Applied scheduled publishing.', [
            'published' => $published,
            'unpublished' => $unpublished,
            'failed' => $failed,
            'scheduled' => $scheduled->count(),
            'now' => $now->toIso8601String(),
        ]);
    }

    /**
     * Apply one entry's due schedule to it and its localizations, saving what changed.
     *
     * @param  Entry  $entry  The scheduled entry.
     * @param  CarbonInterface  $now  The time the run treats as now.
     * @return list<'published'|'unpublished'> The transitions made, the origin's first.
     */
    private function apply(Entry $entry, CarbonInterface $now): array
    {
        $publishAt = $this->scheduledTime($entry, 'publish_at');
        $unpublishAt = $this->scheduledTime($entry, 'unpublish_at');

        $publishDue = $publishAt instanceof CarbonInterface && $publishAt->lessThanOrEqualTo($now);
        $unpublishDue = $unpublishAt instanceof CarbonInterface && $unpublishAt->lessThanOrEqualTo($now);

        if (! $publishDue && ! $unpublishDue) {
            return [];
        }

        // Consume every due field, so a schedule acts once
        if ($publishDue) {
            $entry->remove('publish_at');
        }

        if ($unpublishDue) {
            $entry->remove('unpublish_at');
        }

        // When both are due, the later one is the state the editor asked to end in; at the
        // same instant the unpublish wins, so an entry is never left live by a tie
        $shouldPublish = $publishDue && (! $unpublishDue || $publishAt->greaterThan($unpublishAt));

        $action = $shouldPublish ? $this->publish($entry) : $this->unpublish($entry);

        // An origin that was already live publishes nothing, so a localization taken down by
        // hand stays down
        $carry = ! $shouldPublish || $action !== null;

        // The localizations are written first. The origin's save is what consumes the
        // schedule, so a localization that cannot be saved is tried again on the next run
        $moved = $carry ? $this->carryToLocalizations($entry, $shouldPublish) : [];

        // A full save, so caches and the search index hear about it
        $entry->save();

        $actions = [];

        if ($action !== null) {
            $actions[] = $action;
            $this->logTransition($entry, $action, $publishAt, $unpublishAt);
        }

        // Localizations published with their origin are not counted or logged
        if (! $shouldPublish) {
            foreach ($moved as $localization) {
                $actions[] = 'unpublished';
                $this->logTransition($localization, 'unpublished', $publishAt, $unpublishAt, $entry);
            }
        }

        return $actions;
    }

    /**
     * Set Published on every localization of an origin that does not already match.
     *
     * @return list<Entry> The localizations changed.
     */
    private function carryToLocalizations(Entry $origin, bool $published): array
    {
        /** @var Collection<int, Entry> $localizations */
        $localizations = $origin->descendants();
        $moved = [];

        foreach ($localizations as $localization) {
            if (($localization->published() === true) === $published) {
                continue;
            }

            $localization->published($published);
            $localization->save();
            $moved[] = $localization;
        }

        return $moved;
    }

    /**
     * Log one applied transition.
     *
     * @param  Entry  $entry  The entry whose published state changed.
     * @param  'published'|'unpublished'  $action  The transition.
     * @param  CarbonInterface|null  $publishAt  The origin's due `publish_at`, if any.
     * @param  CarbonInterface|null  $unpublishAt  The origin's due `unpublish_at`, if any.
     * @param  Entry|null  $origin  The scheduled origin, when `$entry` is one of its localizations.
     */
    private function logTransition(
        Entry $entry,
        string $action,
        ?CarbonInterface $publishAt,
        ?CarbonInterface $unpublishAt,
        ?Entry $origin = null,
    ): void {
        Log::info('Applied a scheduled '.($action === 'published' ? 'publish' : 'unpublish').'.', array_filter([
            'id' => $entry->id(),
            'collection' => $entry->collectionHandle(),
            'site' => $entry->locale(),
            'origin' => $origin?->id(),
            'title' => $entry->value('title'),
            'action' => $action,
            'publish_at' => $publishAt?->toIso8601String(),
            'unpublish_at' => $unpublishAt?->toIso8601String(),
        ], fn (mixed $value): bool => $value !== null));
    }

    /**
     * Publish an entry that is not yet live.
     *
     * @return 'published'|null The transition, or null when it was already live.
     */
    private function publish(Entry $entry): ?string
    {
        if ($entry->published()) {
            return null;
        }

        $entry->published(true);

        return 'published';
    }

    /**
     * Unpublish a live entry.
     *
     * @return 'unpublished'|null The transition, or null when it was not live.
     */
    private function unpublish(Entry $entry): ?string
    {
        if (! $entry->published()) {
            return null;
        }

        $entry->published(false);

        return 'unpublished';
    }

    /**
     * Read a schedule field as a time, through the field's own fieldtype.
     *
     * A CP save stores the Date fieldtype's formatted string and a programmatic save may
     * store a Carbon, so the value is resolved with `augment()` as
     * Statamic itself resolves a date field.
     *
     * @param  Entry  $entry  The scheduled entry.
     * @param  string  $handle  `publish_at` or `unpublish_at`.
     */
    private function scheduledTime(Entry $entry, string $handle): ?CarbonInterface
    {
        $value = $entry->get($handle);

        if ($value === null || $value === '') {
            return null;
        }

        $blueprint = $entry->blueprint();
        $field = $blueprint instanceof Blueprint ? $blueprint->field($handle) : null;

        // A stored schedule the current blueprint cannot read would otherwise never apply
        if (! $field instanceof Field) {
            Log::warning('Ignored a stored schedule whose blueprint has no field for it.', [
                'id' => $entry->id(),
                'collection' => $entry->collectionHandle(),
                'blueprint' => $blueprint instanceof Blueprint ? $blueprint->handle() : null,
                'field' => $handle,
            ]);

            return null;
        }

        $fieldtype = $field->fieldtype();

        // Equivalent: Field::fieldtype() returns a Fieldtype or throws when the type is not
        // registered, so this branch cannot run. It narrows the untyped return for augment().
        // @pest-mutate-ignore: InstanceOfToTrue
        if (! $fieldtype instanceof Fieldtype) {
            // @pest-mutate-ignore: RemoveEarlyReturn
            return null;
        }

        $time = $fieldtype->augment($value);

        return $time instanceof CarbonInterface ? $time : null;
    }
}
