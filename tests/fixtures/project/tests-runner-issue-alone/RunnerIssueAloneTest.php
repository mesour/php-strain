<?php

declare(strict_types=1);

namespace Fixture\TestsRunnerIssueAlone;

use Countable;
use Fixture\Calc;
use PHPUnit\Framework\MockObject\Rule\InvocationOrder;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Slow enough to be left out of the warm-up under a low threshold, so only its own check runs it in the mutation
 * run. Only there (argv holds "mutate") tearDownAfterClass() configures an expectation on a test stub, where PHPUnit
 * 11.5 emits a test runner deprecation. The test itself passes everywhere.
 */
final class RunnerIssueAloneTest extends TestCase
{
    private static ?Stub $stub = null;
    private static ?InvocationOrder $matcher = null;

    public function testSlowAdd(): void
    {
        usleep(250_000);
        self::$stub = $this->createStub(Countable::class);
        self::$matcher = $this->any();

        self::assertSame(5, (new Calc())->add(2, 3));
    }

    public static function tearDownAfterClass(): void
    {
        if (in_array('mutate', $_SERVER['argv'] ?? [], true)) {
            self::$stub?->expects(self::$matcher);
        }
    }
}
