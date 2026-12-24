<?php

declare(strict_types=1);

namespace Fixture\TestsFallbackFails;

use Fixture\Fallback\Subject;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

// A test in a process of its own that fails with no mutant, and one in PHPUnit's process that passes.
final class FailsTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testFailsAlone(): void
    {
        self::assertSame(6, (new Subject())->add(2, 3));
    }

    public function testPasses(): void
    {
        self::assertSame(5, (new Subject())->add(2, 3));
    }
}
