<?php

declare(strict_types=1);

namespace Fixture\TestsFallbackPhpt;

use Fixture\Fallback\Subject;
use PHPUnit\Framework\TestCase;

// The PHPUnit test next to the PHPT test of phpunit.fallback-phpt.xml.
final class AddTest extends TestCase
{
    public function testAdd(): void
    {
        self::assertSame(5, (new Subject())->add(2, 3));
    }
}
