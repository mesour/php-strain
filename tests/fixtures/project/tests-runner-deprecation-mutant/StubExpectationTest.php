<?php

declare(strict_types=1);

namespace Fixture\TestsRunnerDeprecationMutant;

use Countable;
use Fixture\StubUse;
use PHPUnit\Framework\MockObject\Rule\InvocationOrder;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * As StubExpectationAlwaysTest, but the expectation is configured (and PHPUnit 11.5's test runner deprecation
 * emitted) only when StubUse says so, which it does only under a mutant of its comparison.
 */
final class StubExpectationTest extends TestCase
{
    private static ?Stub $stub = null;
    private static ?InvocationOrder $matcher = null;
    private static bool $configure = false;

    public function testCreatesAStub(): void
    {
        self::$stub = $this->createStub(Countable::class);
        self::$matcher = $this->any();
        self::$configure = StubUse::configuresExpectation(1);

        self::assertTrue(true);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$configure) {
            self::$stub?->expects(self::$matcher);
        }
    }
}
