<?php

declare(strict_types=1);

namespace Fixture\TestsFallbackMutate;

use Fixture\Fallback\MixedSubject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Runs in the shared process; see Hooks for what it does besides its assertions.
final class SharedTest extends TestCase
{
    public function testAdd(): void
    {
        Hooks::shared(__METHOD__);
        self::assertSame(3, (new MixedSubject())->add(1, 2));
    }

    public function testIsNegative(): void
    {
        Hooks::shared(__METHOD__);
        self::assertTrue((new MixedSubject())->isNegative(-5));
        self::assertFalse((new MixedSubject())->isNegative(5));
    }

    public function testTwice(): void
    {
        Hooks::shared(__METHOD__);
        self::assertSame(0, (new MixedSubject())->twice(0));
    }

    public function testCountdown(): void
    {
        Hooks::shared(__METHOD__);
        self::assertSame(0, (new MixedSubject())->countdown(3));
    }

    /** @return iterable<array-key, array{int}> */
    public static function seeds(): iterable
    {
        yield [(new MixedSubject())->seed(1)];
    }

    #[DataProvider('seeds')]
    public function testSeeded(int $seed): void
    {
        Hooks::shared(__METHOD__);
        self::assertSame(101, $seed);
    }
}
