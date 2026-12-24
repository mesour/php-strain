<?php

declare(strict_types=1);

namespace Fixture\TestsExtension;

use Fixture\Calc;
use Fixture\Extension\StartedGate;
use PHPUnit\Framework\TestCase;

/**
 * Passes only after the extension StartedGate saw TestRunner\Started, see phpunit.extension-gate.xml. testMax lacks
 * the equal case, so a `>` to `>=` mutant of Calc::max() escapes; a mutant of Calc::add() is killed.
 */
final class GateTest extends TestCase
{
    public function testTheRunHasStarted(): void
    {
        self::assertTrue(StartedGate::$started, 'the extension did not see TestRunner\Started before the test');
    }

    public function testAdd(): void
    {
        self::assertTrue(StartedGate::$started);
        self::assertSame(5, (new Calc())->add(2, 3));
    }

    public function testMax(): void
    {
        self::assertTrue(StartedGate::$started);
        self::assertSame(3, (new Calc())->max(3, 1));
        self::assertSame(4, (new Calc())->max(2, 4));
    }
}
