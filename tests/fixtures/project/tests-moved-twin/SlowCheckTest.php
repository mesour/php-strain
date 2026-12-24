<?php

declare(strict_types=1);

namespace Fixture\TestsMovedTwin;

use Fixture\Calc;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * testSlowAdd runs first and passes only when testRegister has not run before it in its process.
 * With process isolation of testSlowAdd, the twin of Fixture\TestsMoved\SlowCheckTest (phpunit.moved-twin.xml).
 */
final class SlowCheckTest extends TestCase
{
    private static bool $registered = false;

    #[RunInSeparateProcess]
    public function testSlowAdd(): void
    {
        usleep(250_000);
        self::assertFalse(self::$registered, 'registered already in this process');
        // Weak on purpose: no mutant of add() can fail it.
        self::assertIsInt((new Calc())->add(2, 3));
    }

    public function testRegister(): void
    {
        self::$registered = true;

        self::assertSame(1, (new Calc())->head([1, 2]));
    }
}
