<?php

declare(strict_types=1);

namespace Fixture\TestsProviderMissing;

use Fixture\Calc;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A data provider method that does not exist; the other test is fine. */
final class ProviderMissingTest extends TestCase
{
    #[DataProvider('missingProvider')]
    public function testAddsFromTheProvider(int $a, int $b, int $sum): void
    {
        self::assertSame($sum, (new Calc())->add($a, $b));
    }

    public function testAdds(): void
    {
        self::assertSame(5, (new Calc())->add(2, 3));
    }
}
