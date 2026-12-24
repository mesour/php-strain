<?php

declare(strict_types=1);

namespace Fixture\TestsFallbackProbe;

use Fixture\Fallback\ProbeSubject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

// The data provider runs the line of pick() but not its comparison, outside of any test, and setUpBeforeClass() that of
// hooked(); one test runs in a process of its own.
final class ProbeTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        (new ProbeSubject())->hooked(true, 0);
    }

    /** @return iterable<array-key, array{bool}> */
    public static function values(): iterable
    {
        yield [(new ProbeSubject())->pick(false, 0)];
    }

    #[DataProvider('values')]
    #[RunInSeparateProcess]
    public function testIsolated(bool $value): void
    {
        self::assertFalse($value);
        self::assertSame(3, (new ProbeSubject())->add(1, 2));
    }

    public function testShared(): void
    {
        self::assertSame(5, (new ProbeSubject())->add(2, 3));
    }
}
