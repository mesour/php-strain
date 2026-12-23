<?php

declare(strict_types=1);

namespace Fixture\TestsErrorHandler;

use ErrorException;
use PHPUnit\Framework\TestCase;

/** Runs under bootstrap-error-handler.php, whose error handler PHPUnit finds installed. */
final class ErrorHandlerTest extends TestCase
{
    public function testMarkedWarningBecomesAnException(): void
    {
        $this->expectException(ErrorException::class);

        trigger_error('strain-marker: converted by the project handler', E_USER_WARNING);
    }

    public function testOtherWarningIsLeftToPhp(): void
    {
        trigger_error('a warning the project handler leaves alone', E_USER_WARNING);

        self::assertTrue(true);
    }
}
