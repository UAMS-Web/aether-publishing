<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Publishing\Support\Entries;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Statamic\Entries\Entry;
use Statamic\Fields\Value;
use Statamic\Statamic;
use UAMSWeb\Aether\Publishing\Jobs\ApplyScheduledPublishing;

/**
 * Says in words what the schedule will do to an entry, so that an editor can tell a scheduled
 * draft from an ordinary one (UAMS-Web/uams-statamic#68).
 *
 * It follows {@see ApplyScheduledPublishing}: only an origin's times count, a time that would change
 * nothing is left out, the later of two times that have both passed decides, and an unpublish wins a tie.
 */
final class ScheduleStatus
{
    /**
     * Describe the changes the schedule will make to an entry, in the order they will happen.
     *
     * @param  Entry  $entry  The entry, or a localization of it.
     * @return string|null The description, or null when the schedule will change nothing.
     */
    public function describe(Entry $entry): ?string
    {
        // Read the times from the origin, the only entry that carries them
        /** @var Entry $origin */
        $origin = $entry->root();
        $publishAt = $this->time($origin, 'publish_at');
        $unpublishAt = $this->time($origin, 'unpublish_at');

        if ($publishAt instanceof CarbonInterface && $unpublishAt instanceof CarbonInterface) {
            [$publishAt, $unpublishAt] = $this->settle($publishAt, $unpublishAt);
        }

        $live = $entry->published() === true;
        $originLive = $origin->published() === true;
        $publishes = $publishAt instanceof CarbonInterface && ! $live && ! $originLive;

        // An unpublish that comes first leaves the entry down for the publish to bring back
        if ($unpublishAt instanceof CarbonInterface && $publishAt instanceof CarbonInterface && $unpublishAt->lessThan($publishAt)) {
            return $live
                ? $this->phrase('Comes down', $unpublishAt).'. '.$this->phrase('Goes live', $publishAt)
                : $this->phrase('Goes live', $publishAt);
        }

        $parts = [];

        if ($publishes) {
            $parts[] = $this->phrase('Goes live', $publishAt);
        }

        // An unpublish does nothing to an entry that is down and is not going live first
        if ($unpublishAt instanceof CarbonInterface && ($live || $publishes)) {
            $parts[] = $this->phrase('Comes down', $unpublishAt);
        }

        return $parts === [] ? null : implode('. ', $parts);
    }

    /**
     * Drop the time the job would ignore.
     *
     * @param  CarbonInterface  $publishAt  When the entry is to be published.
     * @param  CarbonInterface  $unpublishAt  When the entry is to be unpublished.
     * @return array{CarbonInterface|null, CarbonInterface|null} The publish and unpublish times that count.
     */
    private function settle(CarbonInterface $publishAt, CarbonInterface $unpublishAt): array
    {
        // At the same instant the unpublish wins
        if ($publishAt->equalTo($unpublishAt)) {
            return [null, $unpublishAt];
        }

        // Once both have passed, one run applies only the later
        $now = Carbon::now();
        if ($publishAt->lessThanOrEqualTo($now) && $unpublishAt->lessThanOrEqualTo($now)) {
            return $publishAt->greaterThan($unpublishAt) ? [$publishAt, null] : [null, $unpublishAt];
        }

        return [$publishAt, $unpublishAt];
    }

    /**
     * Read a schedule field as a time, through the field's own fieldtype.
     *
     * @param  Entry  $origin  The entry that carries the schedule.
     * @param  string  $handle  `publish_at` or `unpublish_at`.
     * @return CarbonInterface|null The time, or null when there is none or the blueprint has no such field.
     */
    private function time(Entry $origin, string $handle): ?CarbonInterface
    {
        // Skip the blueprint for an entry with no schedule, which is most of a listing
        if (\in_array($origin->get($handle), [null, ''], true)) {
            return null;
        }

        $value = $origin->augmentedValue($handle);
        $time = $value instanceof Value ? $value->value() : $value;

        return $time instanceof CarbonInterface ? $time : null;
    }

    /**
     * One change and its time, in the zone the Control Panel shows the schedule fields in.
     *
     * @param  string  $change  What happens to the entry.
     * @param  CarbonInterface  $time  When it happens.
     * @return string Such as `Goes live Jan 5, 2027, 8:00 AM`.
     */
    private function phrase(string $change, CarbonInterface $time): string
    {
        return $change.' '.$time->copy()->setTimezone(Statamic::displayTimezone())->format('M j, Y, g:i A');
    }
}
