<?php

declare(strict_types=1);

namespace Fixture\TestsLateFatal;

use Fixture\Calc;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** See phpunit.late-fatal.xml. */
final class LateFatalTest extends TestCase
{
    /** @return iterable<string, array{int, int, int}> */
    public static function sums(): iterable
    {
        yield "not UTF-8 \xff" => [2, 3, 5];
    }

    #[DataProvider('sums')]
    public function testAdd(int $a, int $b, int $sum): void
    {
        self::assertSame($sum, (new Calc())->add($a, $b));
    }
}
