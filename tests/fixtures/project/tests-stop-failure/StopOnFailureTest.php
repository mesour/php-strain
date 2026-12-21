<?php

declare(strict_types=1);

namespace Fixture\TestsStopFailure;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

final class StopOnFailureTest extends TestCase
{
    // A mutant that breaks both() fails this test, so with stopOnFailure PHPUnit never runs the next one.
    public function testBoth(): void
    {
        self::assertTrue((new Calc())->both(true, true));
    }

    public function testBothAgain(): void
    {
        self::assertFalse((new Calc())->both(true, false));
    }
}
