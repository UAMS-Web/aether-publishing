<?php

declare(strict_types=1);

use Illuminate\Container\Attributes\Singleton;
use UAMSWeb\Aether\Publishing\ScheduledPublishingCollections;

/**
 * The registry of the collections the scheduled publishing job applies.
 *
 * @command  vendor/bin/pest tests/Unit/ScheduledPublishingCollectionsTest.php
 */
it('starts empty', function (): void {
    // Expect no collection before anything registers
    expect((new ScheduledPublishingCollections)->all())->toBe([]);
});

it('lists the registered collections in registration order', function (): void {
    $registry = new ScheduledPublishingCollections;
    $registry->register('people');
    $registry->register('pages');

    expect($registry->all())->toBe(['people', 'pages']);
});

it('keeps one registration when a collection is registered twice', function (): void {
    $registry = new ScheduledPublishingCollections;
    $registry->register('pages');
    $registry->register('pages');

    expect($registry->all())->toBe(['pages']);
});

it('resolves to one shared instance from the container', function (): void {
    // The registry is a singleton, so a registration by any provider reaches the job
    $reflection = new ReflectionClass(ScheduledPublishingCollections::class);

    expect($reflection->getAttributes(Singleton::class))->toHaveCount(1);
});

it('compares handles strictly, so two handles that are loosely equal stay apart', function (): void {
    $registry = new ScheduledPublishingCollections;
    $registry->register('1');
    $registry->register('01');

    expect($registry->all())->toBe(['1', '01']);
});
