<?php

declare(strict_types=1);

namespace Fixture\TestsLegacyIgnored;

use Fixture\Legacy;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;

/** Covers deprecated code and ignores its deprecation: the assertion alone decides. */
final class LegacyIgnoredTest extends TestCase
{
    #[IgnoreDeprecations]
    public function testCapped(): void
    {
        self::assertSame(6, Legacy::capped(3));
    }
}
