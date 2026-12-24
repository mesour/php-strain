<?php

declare(strict_types=1);

namespace Fixture\TestsFallbackMutate;

use Fixture\Fallback\MixedSubject;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

// Every test runs in a process of its own; see Hooks for what they do besides their assertions.
#[RunTestsInSeparateProcesses]
final class IsolatedClassTest extends TestCase
{
    public function testAdd(): void
    {
        Hooks::fallback(__METHOD__);
        self::assertSame(4, (new MixedSubject())->add(2, 2));
    }

    public function testIsNegative(): void
    {
        Hooks::fallback(__METHOD__);
        self::assertTrue((new MixedSubject())->isNegative(-1));
    }

    public function testTwice(): void
    {
        Hooks::fallback(__METHOD__);
        self::assertSame(0, (new MixedSubject())->twice(0));
    }

    public function testCountdown(): void
    {
        Hooks::fallback(__METHOD__);
        self::assertSame(0, (new MixedSubject())->countdown(1));
    }

    public function testPrevious(): void
    {
        Hooks::fallback(__METHOD__);
        self::assertSame(4, (new MixedSubject())->previous(5));
    }
}
