<?php

declare(strict_types=1);

namespace Fixture\TestsFallbackRecord;

use Fixture\Fallback\Subject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// The classes of tests-fallback/record/isolated/ without process isolation, so the shared process runs every test.
final class RecordTest extends TestCase
{
    public function testAdd(): void
    {
        self::assertSame(5, (new Subject())->add(2, 3));
    }

    #[DataProvider('pairs')]
    public function testMax(int $a, int $b, int $max): void
    {
        self::assertSame($max, (new Subject())->max($a, $b));
    }

    /** @return iterable<array-key, array{int, int, int}> */
    public static function pairs(): iterable
    {
        yield [3, 2, 3];
        yield 'second is larger' => [2, 3, 3];
    }

    public function testDouble(): void
    {
        self::assertSame(4, (new Subject())->double(2));
    }
}
