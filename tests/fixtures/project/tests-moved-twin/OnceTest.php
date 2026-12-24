<?php

declare(strict_types=1);

namespace Fixture\TestsMovedTwin;

use Fixture\Calc;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * testMaxOnce passes only the first time it runs in a process, as a test registering something global would;
 * testAfterMaxOnce depends on it.
 * With process isolation, the twin of Fixture\TestsMoved\OnceTest (phpunit.moved-twin.xml).
 */
final class OnceTest extends TestCase
{
    private static int $runs = 0;

    #[RunInSeparateProcess]
    public function testMaxOnce(): void
    {
        self::assertSame(1, ++self::$runs, 'ran already in this process');
        // No equal case: a `>` to `>=` mutant of max() escapes.
        self::assertSame(3, (new Calc())->max(3, 1));
        self::assertSame(4, (new Calc())->max(1, 4));
    }

    #[Depends('testMaxOnce')]
    public function testAfterMaxOnce(): void
    {
        self::assertSame(1, (new Calc())->head([1]));
    }
}
