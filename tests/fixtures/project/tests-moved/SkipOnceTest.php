<?php

declare(strict_types=1);

namespace Fixture\TestsMoved;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

/**
 * Runs only the first time in a process and skips itself after that, as a test guarding a one-time set-up would.
 * Moved to the fallback run when the mutation phase checks it after the warm-up (phpunit.moved.xml).
 */
final class SkipOnceTest extends TestCase
{
    private static bool $ran = false;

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
