<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Publishing\Support\Entries;

use Illuminate\Contracts\Container\Container;
use Statamic\Contracts\Auth\User;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\User as UserFacade;
use Statamic\Query\Builder;
use UAMSWeb\Aether\Publishing\Contracts\SuppliesEntryRestrictions;
use UAMSWeb\Aether\Publishing\Http\Middleware\MarkProtectedEntryUncacheable;

/**
 * Whether the current visitor may read an entry: its Editors Only switch and the
 * restrictions other packages supply, in one answer.
 *
 * Those who may publish the entry's collection may always read it
 * ({@see PrivateEntryAccess::canView()}). Anything that lists or links entries
 * asks here, so it agrees with what the access gate serves.
 */
class EntryAccess
{
    /**
     * The tagged suppliers, resolved once: a listing asks about every restricted entry.
     *
     * @var list<SuppliesEntryRestrictions>|null
     */
    private ?array $suppliers = null;

    /**
     * Create the access rule.
     */
    public function __construct(
        private readonly PrivateEntryAccess $privateEntryAccess,
        private readonly Container $container
    ) {}

    /**
     * Whether the entry is kept from the public, by that switch or by a restriction.
     *
     * A sitemap or a feed, which every visitor reads, leaves these out.
     *
     * @param  Entry  $entry  The entry being read
     * @return bool Whether some visitor is refused it
     */
    public function isRestricted(Entry $entry): bool
    {
        return $this->privateEntryAccess->isPrivate($entry) || $this->restrictions($entry) !== [];
    }

    /**
     * Whether the current visitor may read the entry.
     *
     * @param  Entry  $entry  The entry being read
     * @return bool Whether they may
     */
    public function canView(Entry $entry): bool
    {
        if ($this->privateEntryAccess->isPrivate($entry) && ! $this->privateEntryAccess->canView($entry)) {
            return false;
        }

        return ! $this->refusal($entry) instanceof Restriction;
    }

    /**
     * The first restriction that refuses the current visitor, or null when none does.
     *
     * @param  Entry  $entry  The entry being read
     * @return Restriction|null The restriction whose message the visitor is shown
     */
    public function refusal(Entry $entry): ?Restriction
    {
        $restrictions = $this->restrictions($entry);

        if ($restrictions === [] || $this->privateEntryAccess->canView($entry)) {
            return null;
        }

        $user = UserFacade::current();

        $refusal = array_find(
            $restrictions,
            fn (Restriction $restriction): bool => ! $user instanceof User || ! $restriction->admits($user)
        );

        if (! $refusal instanceof Restriction) {
            MarkProtectedEntryUncacheable::varyByVisitor();
        }

        return $refusal;
    }

    /**
     * The ids of every restricted or editors-only entry the current visitor may not read.
     *
     * @return list<string>
     */
    public function hiddenEntryIds(): array
    {
        // `value()` lookups resolve a localization's inherited switch
        $candidates = [];

        /** @var Builder $query */
        $query = EntryFacade::query();
        // Narrows what is read. Every candidate is checked again below, so without it only the time differs.
        // @pest-mutate-ignore: RemoveMethodCall
        $query->whereNotNull('editors_only');
        // A hand-written `'true'` or `'yes'` restricts too, so this excludes `false` alone
        // @pest-mutate-ignore: RemoveMethodCall
        $query->where('editors_only', '!=', false);

        /** @var iterable<Entry> $private */
        $private = $query->get();

        foreach ($private as $entry) {
            $id = $entry->id();

            // Some entry drivers number their entries
            if (is_scalar($id)) {
                $candidates[] = (string) $id;
            }
        }

        foreach ($this->suppliers() as $supplier) {
            foreach ($supplier->restrictedEntryIds() as $id) {
                $candidates[] = $id;
            }
        }

        $hidden = [];

        foreach (array_unique($candidates) as $id) {
            $entry = EntryFacade::find($id);

            if ($entry instanceof Entry && ! $this->canView($entry)) {
                $hidden[] = $id;
            }
        }

        return $hidden;
    }

    /**
     * Every restriction supplied for the entry.
     *
     * @return list<Restriction>
     */
    private function restrictions(Entry $entry): array
    {
        $restrictions = [];

        foreach ($this->suppliers() as $supplier) {
            $restriction = $supplier->restrictionFor($entry);

            if ($restriction instanceof Restriction) {
                $restrictions[] = $restriction;
            }
        }

        return $restrictions;
    }

    /**
     * The suppliers other packages tagged.
     *
     * @return list<SuppliesEntryRestrictions>
     */
    private function suppliers(): array
    {
        if ($this->suppliers !== null) {
            return $this->suppliers;
        }

        $suppliers = [];

        foreach ($this->container->tagged(SuppliesEntryRestrictions::TAG) as $supplier) {
            // A tagged class that is not a supplier is a wiring mistake, which must not
            // quietly leave its entries open
            if (! $supplier instanceof SuppliesEntryRestrictions) {
                throw new \LogicException(get_debug_type($supplier).' is tagged '.SuppliesEntryRestrictions::TAG.' and does not implement '.SuppliesEntryRestrictions::class);
            }

            $suppliers[] = $supplier;
        }

        return $this->suppliers = $suppliers;
    }
}
