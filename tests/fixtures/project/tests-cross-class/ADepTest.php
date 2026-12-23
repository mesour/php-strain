<?php

declare(strict_types=1);

namespace Fixture\TestsCrossClass;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

/** Slow enough to be left out of the warm-up under a low threshold; BUseTest depends on it. */
final class ADepTest extends TestCase
{
    public function testSlow(): void
    {
        usleep(300_000);

        self::assertSame(5, (new Calc())->add(2, 3));
    }
}
