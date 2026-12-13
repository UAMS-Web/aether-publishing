<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Publishing\Contracts;

use Statamic\Entries\Entry;
use UAMSWeb\Aether\Publishing\Support\Entries\Restriction;

/**
 * Supplies who may read the entries another package restricts.
 *
 * An implementation is tagged in the container with {@see self::TAG}, in the
 * package's service provider. Every tagged supplier is asked, and a visitor must
 * be allowed by each restriction returned for an entry.
 */
interface SuppliesEntryRestrictions
{
    /**
     * The container tag a supplier is registered under.
     */
    public const string TAG = 'aether-publishing.entry-restrictions';

    /**
     * The restriction on an entry, or null when this supplier does not restrict it.
     *
     * The entry may be a localization, so read its fields with `value()`, which falls
     * back to the origin.
     *
     * @param  Entry  $entry  The entry being read
     * @return Restriction|null Who may read it
     */
    public function restrictionFor(Entry $entry): ?Restriction;

    /**
     * The ids of every entry, in every site, that {@see self::restrictionFor()} restricts.
     *
     * Listings drop the ones a visitor cannot read before they paginate, so an id
     * left out here leaves that entry's title and excerpt in search results.
     *
     * @return iterable<string> The restricted entry ids
     */
    public function restrictedEntryIds(): iterable;
}
