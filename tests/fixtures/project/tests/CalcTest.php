<?php

declare(strict_types=1);

namespace Fixture\Tests;

use Fixture\Calc;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CalcTest extends TestCase
{
    public function testAdd(): void
    {
        self::assertSame(5, (new Calc())->add(2, 3));
    }

    /** @return array<string, array{int, int, int}> */
    public static function sums(): array
    {
        return [
            'zeros' => [0, (new Calc())->add(0, 0), 0],
            'positive' => [1, 2, 3],
            'negative' => [-1, (new Calc())->double(-1), -3],
        ];
    }

    #[DataProvider('sums')]
    public function testAddWithProvider(int $a, int $b, int $expected): void
    {
        self::assertSame($expected, (new Calc())->add($a, $b));
    }

    // Deliberately lacks the equal case, so a `>` to `>=` mutant escapes.
    public function testMax(): void
    {
        self::assertSame(3, (new Calc())->max(3, 1));
        self::assertSame(4, (new Calc())->max(2, 4));
    }

    // Only the short-circuited case: `$b` is never evaluated.
    public function testBothIsFalseWhenFirstIsFalse(): void
    {
        self::assertFalse((new Calc())->both(false, true));
    }

    public function testEchoingTest(): void
    {
        echo 'output from a test';

        self::assertSame(2, (new Calc())->add(1, 1));
    }
}
