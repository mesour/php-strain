<?php

declare(strict_types=1);

namespace Fixture\TestsFallbackMutate;

use Fixture\Fallback\MixedSubject;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

// Two tests run in a process of their own, one in the shared process; see Hooks for what they do besides their assertions.
final class IsolatedMethodTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testIsNegativeAtZero(): void
    {
        Hooks::fallback(__METHOD__);
        self::assertFalse((new MixedSubject())->isNegative(0));
    }

    #[RunInSeparateProcess]
    public function testTwice(): void
    {
        Hooks::fallback(__METHOD__);
        self::assertSame(0, (new MixedSubject())->twice(0));
    }

    public function testAddZero(): void
    {
        Hooks::shared(__METHOD__);
        self::assertSame(0, (new MixedSubject())->add(0, 0));
    }
}
