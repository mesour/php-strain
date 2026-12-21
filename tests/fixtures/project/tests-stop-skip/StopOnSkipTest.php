<?php

declare(strict_types=1);

namespace Fixture\TestsStopSkip;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

final class StopOnSkipTest extends TestCase
{
    // A mutant that breaks both() makes this test skip, so with stopOnSkipped PHPUnit never runs the next one.
    public function testSkippedWhenBothIsWrong(): void
    {
        if (!(new Calc())->both(true, true)) {
            self::markTestSkipped('both() is wrong');
        }

        self::assertTrue(true);
    }

    public function testBoth(): void
    {
        self::assertTrue((new Calc())->both(true, true));
    }
}
