<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Publishing\Listeners;

use Illuminate\Support\Collection;
use Statamic\Events\EntryBlueprintFound;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Tab;
use Statamic\Statamic;
use UAMSWeb\Aether\Publishing\ScheduledPublishingCollections;
use UAMSWeb\Aether\Publishing\Support\Entries\ScheduleStatus;

/**
 * Adds a read-only Schedule field to the entries of a scheduled collection, in the Control Panel
 * (UAMS-Web/uams-statamic#68).
 *
 * The field is a column of the entry listing and a line on the edit form. Its value is computed by
 * {@see ScheduleStatus} and never stored. A site has nothing to add to its blueprints.
 */
final readonly class AddScheduleStatusField
{
    /**
     * The handle of the field.
     */
    public const string FIELD = 'schedule_status';

    public function __construct(private ScheduledPublishingCollections $collections) {}

    /**
     * Add the field beside the schedule fields, where the blueprint has one.
     *
     * @param  EntryBlueprintFound  $event  The event Statamic dispatches for an entry's blueprint.
     */
    public function handle(EntryBlueprintFound $event): void
    {
        $blueprint = $event->blueprint;

        // Leave the front end alone, and the blueprint editor, whose save would write the field to the file
        if (! $blueprint instanceof Blueprint || ! Statamic::isCpRoute() || request()->routeIs('statamic.cp.blueprints.*')) {
            return;
        }

        $scheduled = array_map(fn (string $collection): string => 'collections.'.$collection, $this->collections->all());
        if (! \in_array($blueprint->namespace(), $scheduled, true)) {
            return;
        }

        /** @var Collection<string, Tab> $tabs */
        $tabs = $blueprint->tabs();

        foreach (['publish_at', 'unpublish_at'] as $handle) {
            foreach ($tabs->keys() as $tab) {
                if ($blueprint->hasFieldInTab($handle, $tab)) {
                    $this->add($blueprint, $tab);

                    return;
                }
            }
        }
    }

    /**
     * Add the field at the end of a tab's first section.
     *
     * @param  Blueprint  $blueprint  The blueprint.
     * @param  string  $tab  The handle of the tab that holds the schedule fields.
     */
    private function add(Blueprint $blueprint, string $tab): void
    {
        $blueprint->ensureField(self::FIELD, [
            'type' => 'text',
            'display' => 'Schedule',
            'instructions' => 'What the schedule will do to this entry, and when. Empty when nothing is scheduled. It updates when the entry is saved.',
            'visibility' => 'computed',
            'listable' => true,
            'localizable' => false,
        ], $tab);
    }
}
