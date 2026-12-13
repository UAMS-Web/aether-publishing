<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Publishing\Tags;

use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Tags\Parameters;
use Statamic\Tags\Tags;
use UAMSWeb\Aether\Publishing\Support\Entries\EntryAccess;

/**
 * The {{ can_view_entry }} tag: whether the current visitor may read the entry
 * with the given id, whether it is editors-only, restricted or neither.
 *
 * Navigation and listings guard their items with it, so they offer nothing the
 * access gate would refuse.
 */
class CanViewEntry extends Tags
{
    /**
     * The {{ can_view_entry :id="..." }} tag.
     *
     * An absent or unknown id yields false, so an item is shown only for an entry
     * that is known to be readable.
     */
    public function index(): bool
    {
        /** @var Parameters $params */
        $params = $this->params;
        $id = $params->get('id');

        if (! \is_string($id) && ! \is_int($id)) {
            return false;
        }

        $entry = EntryFacade::find((string) $id);

        return $entry instanceof Entry && app(EntryAccess::class)->canView($entry);
    }
}
