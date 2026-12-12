<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Publishing\Tests\Support;

use Statamic\Entries\Entry;

/**
 * Stands in for a collection's own entry class, which core keys separately in its caches.
 */
final class PublishingEntrySubclass extends Entry {}
