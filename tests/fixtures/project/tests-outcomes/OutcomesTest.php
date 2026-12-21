<?php

declare(strict_types=1);

namespace Fixture\TestsOutcomes;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

final class OutcomesTest extends TestCase
{
    public function testPasses(): void
    {
        self::assertSame(2, (new Calc())->add(1, 1));
    }

    public function testFails(): void
    {
        self::assertSame(3, (new Calc())->add(1, 1));
    }

    public function testThrows(): void
    {
        throw new \RuntimeException('boom');
    }

    public function testTriggersWarning(): void
    {
        $values = [];
        $missing = $values['missing'];

        self::assertNull($missing);
    }

    public function testIsSkipped(): void
    {
        self::markTestSkipped('not today');
    }
}
