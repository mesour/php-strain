<?php

declare(strict_types=1);

namespace Fixture\TestsDeprecationFilter;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../tests-deprecation-kinds/support/library.php';

/** Direct deprecations; KnownDeprecationFilter (bootstrap-deprecation-filter.php) ignores the first one's. */
final class DeprecationFilterTest extends TestCase
{
    public function testKnownDeprecation(): void
    {
        \Fixture\TestsDeprecationKinds\deprecatedLibraryFunction('a known deprecation');

        self::assertTrue(true);
    }

    public function testOtherDeprecation(): void
    {
        \Fixture\TestsDeprecationKinds\deprecatedLibraryFunction('another deprecation');

        self::assertTrue(true);
    }
}
