<?php

declare(strict_types=1);

namespace Fixture\TestsRand;

use Fixture\Calc;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RandTest extends TestCase
{
    /** @return iterable<string, array{int, int}> the data set's name differs in every process */
    public static function cases(): iterable
    {
        yield 'case ' . getmypid() => [2, 3];
    }

    #[DataProvider('cases')]
    public function testAdd(int $a, int $b): void
    {
        self::assertSame(5, (new Calc())->add($a, $b));
    }
}
