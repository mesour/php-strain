<?php

declare(strict_types=1);

namespace Fixture\TestsIsolation;

use Fixture\Isolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/IniLog.php';

// Every test in a process of its own (#[RunTestsInSeparateProcesses]), one of them with data sets.
#[RunTestsInSeparateProcesses]
final class ClassIsolationTest extends TestCase
{
    public function testAdd(): void
    {
        IniLog::write();
        self::assertSame(5, (new Isolation())->add(2, 3));
    }

    #[DataProvider('pairs')]
    public function testMax(int $a, int $b, int $max): void
    {
        self::assertSame($max, (new Isolation())->max($a, $b));
    }

    /** @return iterable<array-key, array{int, int, int}> */
    public static function pairs(): iterable
    {
        yield [3, 2, 3];
        yield 'second is larger' => [2, 3, 3];
    }
}
