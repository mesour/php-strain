<?php

declare(strict_types=1);

namespace Fixture\TestsIsolation;

use Fixture\Isolation;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/IniLog.php';

// One test in a process of its own (#[RunInSeparateProcess]), one in PHPUnit's process.
final class MethodIsolationTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testAddInItsOwnProcess(): void
    {
        IniLog::write();
        self::assertSame(5, (new Isolation())->add(2, 3));
    }

    public function testMax(): void
    {
        self::assertSame(3, (new Isolation())->max(3, 2));
    }
}
