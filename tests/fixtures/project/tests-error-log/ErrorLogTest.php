<?php

declare(strict_types=1);

namespace Fixture\TestsErrorLog;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

/** See phpunit.error-log.xml. */
final class ErrorLogTest extends TestCase
{
    private static string $errorLog = '';

    public static function setUpBeforeClass(): void
    {
        self::$errorLog = (string) ini_get('error_log');
    }

    public function testAdd(): void
    {
        self::assertSame(self::started(), self::$errorLog);

        self::assertSame(5, (new Calc())->add(2, 3));
    }

    // Lacks the equal case, so a `>` to `>=` mutant escapes.
    public function testMax(): void
    {
        self::assertSame(self::started(), self::$errorLog);

        self::assertSame(3, (new Calc())->max(3, 1));
    }

    /** error_log as PHP was started with it (php.ini, -d; '' when not set), which ini_set() does not change. */
    private static function started(): string
    {
        return (string) get_cfg_var('error_log');
    }
}
