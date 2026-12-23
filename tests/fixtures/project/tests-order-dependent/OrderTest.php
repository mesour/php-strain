<?php

declare(strict_types=1);

namespace Fixture\TestsOrderDependent;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

/**
 * Both tests are slow enough to be left out of the warm-up under a low threshold. The second uses what the
 * first built without declaring it, so it passes only when the first ran before it in the same process.
 */
final class OrderTest extends TestCase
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
        self::assertNotNull(self::$calc);

        // Weak on purpose: `>` to `>=` in max() cannot fail it.
        self::assertSame(3, self::$calc->max(3, 1));
        self::assertSame(4, self::$calc->max(1, 4));
    }
}
