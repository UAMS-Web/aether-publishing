<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Publishing\Scopes;

use Statamic\Query\Scopes\Scope;
use Statamic\Search\QueryBuilder as SearchQueryBuilder;
use UAMSWeb\Aether\Publishing\Support\Entries\EntryAccess;

/**
 * The `hide_unreadable_entries` query scope: drop the editors-only and restricted
 * entries the current visitor may not read, before the listing paginates.
 */
class HideUnreadableEntries extends Scope
{
    /**
     * The handle a listing passes as `query_scope`.
     *
     * @var string
     */
    protected static $handle = 'hide_unreadable_entries';

    /**
     * Create the scope.
     */
    public function __construct(private readonly EntryAccess $entryAccess) {}

    /**
     * Drop the hidden entries from the query.
     *
     * @param  mixed  $query  The entry or search query builder
     * @param  mixed  $values  The tag parameters, unused
     */
    public function apply($query, $values): void
    {
        // Every entry and search builder has it, the database driver's included
        if (! \is_object($query) || ! method_exists($query, 'whereNotIn')) {
            return;
        }

        $hidden = $this->entryAccess->hiddenEntryIds();

        $query->whereNotIn('id', $hidden);

        // A search run with `supplement_data="false"` has results with a reference and no id.
        // On the file driver an entry query has no `reference`, so filtering it there changes nothing.
        // @pest-mutate-ignore: InstanceOfToTrue
        if ($query instanceof SearchQueryBuilder) {
            $query->whereNotIn('reference', array_map(fn (string $id): string => 'entry::'.$id, $hidden));
        }
    }
}
