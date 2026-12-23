<?php

declare(strict_types=1);

namespace Fixture\TestsProviderThrows;

use Fixture\Calc;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** A data provider that throws while PHPUnit builds the suite; the other test is fine. */
final class ProviderThrowsTest extends TestCase
{
    public static function sums(): iterable
    {
        throw new RuntimeException('the provider cannot provide');
    }

    #[DataProvider('sums')]
    public function testAddsFromTheProvider(int $a, int $b, int $sum): void
    {
        self::assertSame($sum, (new Calc())->add($a, $b));
    }

    public function testAdds(): void
    {
        self::assertSame(5, (new Calc())->add(2, 3));
    }
}
