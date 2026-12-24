<?php

declare(strict_types=1);

namespace Fixture\TestsIsolation;

use Fixture\Isolation;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/IniLog.php';

// No attribute: phpunit.isolation-suite.xml has processIsolation="true".
final class SuiteIsolationTest extends TestCase
{
    public function testAdd(): void
    {
        IniLog::write();
        self::assertSame(5, (new Isolation())->add(2, 3));
    }

    public function testMax(): void
    {
        self::assertSame(3, (new Isolation())->max(3, 2));
    }
}
