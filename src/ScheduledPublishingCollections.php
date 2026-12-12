<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Publishing;

use Illuminate\Container\Attributes\Singleton;

/**
 * The collections whose entries `ApplyScheduledPublishing` schedules.
 *
 * Each collection's own add-on registers its handle from its service provider while providers
 * register, and a host registers any collection no add-on owns (UAMS-Web/aether-publishing#17).
 * The container resolves one shared instance (`#[Singleton]`), so a registration made by any
 * provider reaches the job.
 */
#[Singleton]
final class ScheduledPublishingCollections
{
    /**
     * The registered collection handles, in registration order.
     *
     * @var list<string>
     */
    private array $collections = [];

    /**
     * Schedule a collection's entries.
     *
     * Registering a handle twice leaves one registration, so a provider and a host may both name it.
     *
     * @param  string  $collection  The collection handle.
     */
    public function register(string $collection): void
    {
        if (! \in_array($collection, $this->collections, true)) {
            $this->collections[] = $collection;
        }
    }

    /**
     * The registered collection handles.
     *
     * @return list<string>
     */
    public function all(): array
    {
        return $this->collections;
    }
}
