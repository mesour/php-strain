<?php

declare(strict_types=1);

namespace Fixture\TestsFallbackProbe;

use Fixture\Fallback\ProbeSubject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

// The data provider reaches later() outside of any test; every test runs in a process of its own.
#[RunTestsInSeparateProcesses]
final class AllIsolatedTest extends TestCase
{
    /** @return iterable<array-key, array{int}> */
    public static function values(): iterable
    {
        yield [(new ProbeSubject())->later(1)];
    }

    #[DataProvider('values')]
    public function testValue(int $value): void
    {
        self::assertSame(8, $value);
    }
}
