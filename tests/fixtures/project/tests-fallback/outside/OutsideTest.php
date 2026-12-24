<?php

declare(strict_types=1);

namespace Fixture\TestsFallbackOutside;

use Fixture\Fallback\Subject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

// The bootstrap and the data provider reach the source outside of any test; one test runs in a process of its own.
final class OutsideTest extends TestCase
{
    /** @return iterable<array-key, array{int}> */
    public static function values(): iterable
    {
        yield [(new Subject())->provide(1)];
    }

    #[DataProvider('values')]
    #[RunInSeparateProcess]
    public function testIsolated(int $value): void
    {
        self::assertSame($value + 1, (new Subject())->add($value, 1));
    }

    public function testShared(): void
    {
        self::assertSame(3, (new Subject())->max(3, 2));
    }
}
