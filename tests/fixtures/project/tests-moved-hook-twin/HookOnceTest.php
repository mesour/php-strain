<?php

declare(strict_types=1);

namespace Fixture\TestsMovedHookTwin;

use Fixture\Calc;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * setUpBeforeClass() calls into the source (Calc::double(), which no test reaches) and errors when it runs a second
 * time in a process, as a hook registering something global would. The check after the warm-up reports the hook, so the
 * mutation phase moves both tests to the fallback run (phpunit.moved-hook.xml). Here each test runs in a process of its
 * own (phpunit.moved-hook-twin.xml).
 */
#[RunTestsInSeparateProcesses]
final class HookOnceTest extends TestCase
{
    private static int $prepared = 0;

    public static function setUpBeforeClass(): void
    {
        if (++self::$prepared > 1) {
            throw new \LogicException('prepared already in this process');
        }
        if ((new Calc())->double(4) !== 8) {
            throw new \LogicException('cannot prepare');
        }
    }

    public function testAdd(): void
    {
        self::assertSame(5, (new Calc())->add(2, 3));
    }

    // No equal case: a `>` to `>=` mutant of max() escapes.
    public function testMax(): void
    {
        self::assertSame(3, (new Calc())->max(3, 1));
        self::assertSame(4, (new Calc())->max(1, 4));
    }
}
