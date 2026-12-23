<?php

declare(strict_types=1);

namespace Fixture\TestsRunnerDeprecationAtRun;

use Countable;
use Fixture\StubUse;
use PHPUnit\Framework\MockObject\Rule\InvocationOrder;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Configures an expectation on a test stub after its test, in tearDownAfterClass(), where no test is on the call
 * stack: PHPUnit 11.5 then emits a test runner deprecation (MockObjectApi::expects()) while the tests run.
 * The test calls StubUse only so that its mutants are covered; it asserts nothing about it.
 */
final class StubExpectationAlwaysTest extends TestCase
{
    private static ?Stub $stub = null;
    private static ?InvocationOrder $matcher = null;

    public function testCreatesAStub(): void
    {
        self::$stub = $this->createStub(Countable::class);
        self::$matcher = $this->any();
        StubUse::configuresExpectation(1);

        self::assertTrue(true);
    }

    public static function tearDownAfterClass(): void
    {
        self::$stub?->expects(self::$matcher);
    }
}
