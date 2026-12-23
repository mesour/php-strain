<?php

declare(strict_types=1);

namespace Fixture\TestsRunnerIssueWarm;

use Countable;
use Fixture\Calc;
use PHPUnit\Framework\MockObject\Rule\InvocationOrder;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Stands for a mutation variant that misbehaves with no mutant active: only in the mutation run (argv holds "mutate")
 * it configures an expectation on a test stub in tearDownAfterClass(), where PHPUnit 11.5 emits a test runner
 * deprecation. The test itself passes everywhere.
 */
final class RunnerIssueInWarmUpTest extends TestCase
{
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
        if (in_array('mutate', $_SERVER['argv'] ?? [], true)) {
            self::$stub?->expects(self::$matcher);
        }
    }
}
