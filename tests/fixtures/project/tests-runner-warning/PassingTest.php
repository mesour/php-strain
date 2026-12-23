<?php

declare(strict_types=1);

namespace Fixture\TestsRunnerWarning;

use Fixture\StubUse;
use PHPUnit\Framework\TestCase;

/**
 * A passing test, so that only what PHPUnit says about the configuration or the suite can fail the run. It covers
 * StubUse, so that a mutation run over it has mutants to run.
 */
final class PassingTest extends TestCase
{
    public function testPasses(): void
    {
        self::assertFalse(StubUse::configuresExpectation(1));
    }
}
