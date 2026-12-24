<?php

declare(strict_types=1);

namespace Fixture\TestsMovedTwin;

use Fixture\Calc;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Runs only the first time in a process and skips itself after that, as a test guarding a one-time set-up would.
 * With process isolation, the twin of Fixture\TestsMoved\SkipOnceTest (phpunit.moved-twin.xml).
 */
final class SkipOnceTest extends TestCase
{
    private static bool $ran = false;

    #[RunInSeparateProcess]
    public function testBothOnce(): void
    {
        if (self::$ran) {
            self::markTestSkipped('ran already in this process');
        }
        self::$ran = true;

        self::assertTrue((new Calc())->both(true, true));
        self::assertFalse((new Calc())->both(true, false));
    }
}
