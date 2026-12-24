<?php

declare(strict_types=1);

namespace Fixture\TestsFallbackRisky;

use Fixture\Fallback\Subject;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

// Tests in processes of their own that pass with an issue: one performs no assertion (risky), one triggers a warning.
final class RiskyTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testAssertsNothing(): void
    {
        (new Subject())->add(2, 3);
    }

    #[RunInSeparateProcess]
    public function testWarns(): void
    {
        trigger_error('a warning of the test', E_USER_WARNING);
        self::assertSame(5, (new Subject())->add(2, 3));
    }

    public function testPasses(): void
    {
        self::assertSame(5, (new Subject())->add(2, 3));
    }
}
