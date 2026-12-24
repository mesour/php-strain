<?php

declare(strict_types=1);

namespace Fixture\TestsFallbackRecord;

use Fixture\Fallback\Subject;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

// Every test of RecordTest and two of MixedTest run in a process of their own; tests-fallback/record/shared/ holds the
// same classes without process isolation.
final class MixedTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testAddAlone(): void
    {
        self::assertSame(2, (new Subject())->add(1, 1));
    }

    public function testMax(): void
    {
        self::assertSame(3, (new Subject())->max(3, 2));
    }

    // Depends on a test of a separate process, so it runs in the fallback run too.
    #[Depends('testAddAlone')]
    public function testDoubleAfterAdd(): void
    {
        self::assertSame(6, (new Subject())->double(3));
    }

    #[RunInSeparateProcess]
    #[Depends('testMax')]
    public function testDoubleAfterMax(): void
    {
        self::assertSame(8, (new Subject())->double(4));
    }
}
