<?php

declare(strict_types=1);

namespace Strain\Tests\Support;

use PHPUnit\Framework\TestCase;

final class MatrixVerdictTest extends TestCase
{
    private const HEAD = "PHPUnit 11.5.58 by Sebastian Bergmann and contributors.\n\nRuntime:       PHP 8.4.29\nConfiguration: /app/phpunit.xml\n\n";

    public function testOkWithTestsPasses(): void
    {
        self::assertSame(
            [true, 'OK (179 tests, 1701 assertions)'],
            MatrixVerdict::of(0, self::HEAD . "...  3 / 3 (100%)\n\nTime: 00:01.000, Memory: 12.00 MB\n\nOK (179 tests, 1701 assertions)\n"),
        );
    }

    public function testOkButWithIssuesPasses(): void
    {
        self::assertSame(
            [true, 'OK (Tests: 3, Assertions: 2, Skipped: 1.)'],
            MatrixVerdict::of(0, self::HEAD . "..S  3 / 3 (100%)\n\nOK, but some tests were skipped!\nTests: 3, Assertions: 2, Skipped: 1.\n"),
        );
    }

    public function testFailuresFail(): void
    {
        self::assertSame(
            [false, 'FAILED (Tests: 179, Assertions: 681, Errors: 7, Failures: 104.)'],
            MatrixVerdict::of(1, self::HEAD . "FFE\n\nFAILURES!\nTests: 179, Assertions: 681, Errors: 7, Failures: 104.\n"),
        );
    }

    public function testNoTestsExecutedFailsAlthoughPhpunitExits0(): void
    {
        self::assertSame(
            [false, 'FAILED (no tests executed, exit 0: No tests executed!)'],
            MatrixVerdict::of(0, self::HEAD . "\n\nTime: 00:00.010, Memory: 10.00 MB\n\nNo tests executed!\n"),
        );
    }

    public function testCrashFails(): void
    {
        self::assertSame(
            [false, 'FAILED (no test summary, exit 255: thrown in /app/vendor/phpunit/phpunit/src/TextUI/Application.php on line 12)'],
            MatrixVerdict::of(255, "PHP Fatal error:  Uncaught Error: Class \"X\" not found\nthrown in /app/vendor/phpunit/phpunit/src/TextUI/Application.php on line 12\n"),
        );
    }

    public function testEmptyOutputFailsAlthoughTheExitCodeIs0(): void
    {
        self::assertSame([false, 'FAILED (no output, exit 0)'], MatrixVerdict::of(0, "\n  \n"));
    }

    public function testATestCountOfZeroInASummaryFails(): void
    {
        self::assertSame([false, 'FAILED (no tests executed, exit 0: OK (0 tests, 0 assertions))'], MatrixVerdict::of(0, "OK (0 tests, 0 assertions)\n"));
    }
}
