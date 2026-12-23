<?php

declare(strict_types=1);

namespace Fixture\TestsRunnerIssueAfterWarm;

use Countable;
use Fixture\Calc;
use PHPUnit\Framework\MockObject\Rule\InvocationOrder;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * State the warm-up leaves behind: the second time the class runs in a process (the check with no mutant active,
 * after the warm-up) tearDownAfterClass() configures an expectation on a test stub, where PHPUnit 11.5 emits a test
 * runner deprecation. The test itself passes every time.
 */
final class RunnerIssueAfterWarmUpTest extends TestCase
{
    private static int $runs = 0;
    private static ?Stub $stub = null;
    private static ?InvocationOrder $matcher = null;

    public function testAdd(): void
    {
        self::$stub = $this->createStub(Countable::class);
        self::$matcher = $this->any();

        self::assertSame(5, (new Calc())->add(2, 3));
    }

    public static function tearDownAfterClass(): void
    {
        if (++self::$runs === 2) {
            self::$stub?->expects(self::$matcher);
        }
    }
}
