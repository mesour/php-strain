<?php

declare(strict_types=1);

namespace Fixture\TestsProviderThrowsWhenMutating;

use Fixture\Calc;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Stands for a data provider that fails only in the mutation run, so the recording passes: it throws when
 * STRAIN_PROVIDER_THROWS is set. A generator, so the exception comes while PHPUnit iterates it.
 */
final class ProviderThrowsWhenMutatingTest extends TestCase
{
    public static function sums(): iterable
    {
        if (getenv('STRAIN_PROVIDER_THROWS') !== false) {
            throw new RuntimeException('the provider cannot provide');
        }

        yield [2, 3, 5];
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
