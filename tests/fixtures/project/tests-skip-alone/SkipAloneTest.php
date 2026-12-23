<?php

declare(strict_types=1);

namespace Fixture\TestsSkipAlone;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

/**
 * Both tests are slow enough to be left out of the warm-up under a low threshold. The second needs what the
 * first built, does not declare it and skips itself when it is missing, so on its own it is skipped, not failed.
 */
final class SkipAloneTest extends TestCase
{
    private static ?Calc $calc = null;

    public function testBuild(): void
    {
        usleep(250_000);
        self::$calc = new Calc();

        self::assertSame(5, self::$calc->add(2, 3));
    }

    public function testUse(): void
    {
        usleep(250_000);
        if (self::$calc === null) {
            self::markTestSkipped('the shared calculator was not built');
        }

        self::assertSame(3, self::$calc->max(3, 1));
        self::assertSame(4, self::$calc->max(1, 4));
    }
}
