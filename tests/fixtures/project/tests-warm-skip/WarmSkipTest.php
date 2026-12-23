<?php

declare(strict_types=1);

namespace Fixture\TestsWarmSkip;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

final class WarmSkipTest extends TestCase
{
    private static bool $ran = false;

    // Runs only the first time in a process and skips itself after that, as a test guarding a one-time set-up would.
    public function testAddOnce(): void
    {
        if (self::$ran) {
            self::markTestSkipped('already ran in this process');
        }
        self::$ran = true;

        self::assertSame(5, (new Calc())->add(2, 3));
    }
}
