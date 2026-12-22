<?php

declare(strict_types=1);

namespace Fixture\Tests;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

final class ClassHooksTest extends TestCase
{
    public static int $setUpBeforeClassCalls = 0;
    public static int $tearDownAfterClassCalls = 0;
    private static ?Calc $calc = null;

    public static function setUpBeforeClass(): void
    {
        self::$setUpBeforeClassCalls++;
        self::$calc = new Calc();
    }

    public static function tearDownAfterClass(): void
    {
        self::$tearDownAfterClassCalls++;
        // Reaches max() outside any test after the provider reached double(), which comes later in Calc.
        self::$calc?->max(1, 2);
        self::$calc = null;
    }

    public function testFirstUsesSharedFixture(): void
    {
        self::assertNotNull(self::$calc);
        self::assertSame(7, self::$calc->add(3, 4));
    }

    public function testSecondUsesSharedFixture(): void
    {
        self::assertNotNull(self::$calc);
        self::assertTrue(self::$calc->both(true, true));
    }
}
