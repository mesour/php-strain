<?php

declare(strict_types=1);

namespace Fixture\TestsFallbackPhptTwin;

use Fixture\Fallback\Subject;
use PHPUnit\Framework\TestCase;

// tests-fallback/phpt/triple.phpt as a PHPUnit test.
final class TripleTest extends TestCase
{
    public function testTriple(): void
    {
        self::assertSame('6', (string) (new Subject())->triple(2));
    }
}
