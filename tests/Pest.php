<?php

/**
 * Pest configuration for the add-on.
 *
 * Integration tests boot a minimal Statamic through Orchestra Testbench via
 * `Tests\TestCase`; Unit tests stay on PHPUnit's own base class and boot
 * nothing. Shared helpers and custom expectations go here when the suite
 * grows them.
 */

declare(strict_types=1);

use UAMSWeb\Aether\Publishing\Tests\StacheIsolatedTestCase;

// Shared throwableFrom() helper, which asserts an operation completed cleanly in one invocation
require_once __DIR__.'/Support/Throwables.php';

// mustBe() and mustBeString(), which fail by name when a value is not what a test needs
require_once __DIR__.'/Support/TypeNarrowing.php';

// The doubles the access gate's test classes share
require_once __DIR__.'/Support/ProtectEntryDoubles.php';

// A restriction supplier and the users it admits or refuses
require_once __DIR__.'/Support/FakeEntryRestrictions.php';

pest()->extend(StacheIsolatedTestCase::class)->in('Integration');
