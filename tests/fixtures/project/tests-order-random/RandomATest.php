<?php

declare(strict_types=1);

namespace Fixture\TestsOrderRandom;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;

/** Tests whose order PHPUnit changes (random, by size, by duration); one depends on another. A large class. */
#[Large]
final class RandomATest extends TestCase
{
    /** @return array<string, array{int}> */
    public static function values(): array
    {
        return ['one' => [1], 'two' => [2], 'three' => [3]];
    }

    public function testFirst(): void
    {
        self::assertTrue(true);
    }

    #[DataProvider('values')]
    public function testWithData(int $value): void
    {
        self::assertGreaterThan(0, $value);
    }

    public function testThird(): void
    {
        self::assertTrue(true);
    }

    public function testFourth(): void
    {
        self::assertTrue(true);
    }

    #[Depends('testFourth')]
    public function testDependsOnTheFourth(): void
    {
        self::assertTrue(true);
    }

    public function testSixth(): void
    {
        self::assertTrue(true);
    }
}
