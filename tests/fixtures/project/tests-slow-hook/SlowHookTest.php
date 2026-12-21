<?php

declare(strict_types=1);

namespace Fixture\TestsSlowHook;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

final class SlowHookTest extends TestCase
{
    // Longer than the 1 s reserve of a mutant's timeout, also once the alarm rounds it up to whole seconds.
    public static function setUpBeforeClass(): void
    {
        usleep(2_200_000);
    }

    // Weak on purpose: no mutant of add() can fail it, so they all escape unless the hook is timed out.
    public function testAddGivesAnInt(): void
    {
        self::assertIsInt((new Calc())->add(2, 3));
    }
}
