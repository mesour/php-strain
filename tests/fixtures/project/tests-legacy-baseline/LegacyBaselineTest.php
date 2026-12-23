<?php

declare(strict_types=1);

namespace Fixture\TestsLegacyBaseline;

use Fixture\Legacy;
use PHPUnit\Framework\TestCase;

/** Covers deprecated code whose deprecation is in the baseline (legacy-baseline.xml): the assertion alone decides. */
final class LegacyBaselineTest extends TestCase
{
    public function testCapped(): void
    {
        self::assertSame(6, Legacy::capped(3));
    }
}
