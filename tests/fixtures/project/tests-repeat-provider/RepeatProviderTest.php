<?php

declare(strict_types=1);

namespace Fixture\TestsRepeatProvider;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Repeat;
use PHPUnit\Framework\Attributes\Retry;
use PHPUnit\Framework\TestCase;

/** #[Repeat] and #[Retry] (PHPUnit 13) on tests with a data provider; older majors ignore the unknown attributes. */
final class RepeatProviderTest extends TestCase
{
    public static function values(): iterable
    {
        yield 'one' => [1];
        yield 'two' => [2];
    }

    #[DataProvider('values')]
    #[Repeat(2)]
    public function testRepeated(int $value): void
    {
        self::assertGreaterThan(0, $value);
    }

    #[DataProvider('values')]
    #[Retry(2)]
    public function testRetried(int $value): void
    {
        self::assertGreaterThan(0, $value);
    }
}
