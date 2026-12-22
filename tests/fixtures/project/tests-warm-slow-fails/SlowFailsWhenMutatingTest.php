<?php

declare(strict_types=1);

namespace Fixture\TestsWarmSlowFails;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

final class SlowFailsWhenMutatingTest extends TestCase
{
    // Slow enough to be left out of the warm-up under a low threshold, and fails only in the mutation run.
    public function testSlowAdd(): void
    {
        usleep(250_000);
        self::assertNotContains('mutate', $_SERVER['argv'] ?? []);
        self::assertSame(5, (new Calc())->add(2, 3));
    }
}
