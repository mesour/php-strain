<?php

declare(strict_types=1);

namespace Fixture\TestsWarmSlowOnce;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

final class OnceSlowTest extends TestCase
{
    private static bool $registered = false;

    // Slow, and passes only the first time in a process, as a test registering something global would.
    public function testSlowRegistersOnce(): void
    {
        if (self::$registered) {
            throw new \LogicException('already registered');
        }
        self::$registered = true;
        usleep(250_000);

        // Weak on purpose: no mutant of add() can fail it.
        self::assertIsInt((new Calc())->add(2, 3));
    }
}
