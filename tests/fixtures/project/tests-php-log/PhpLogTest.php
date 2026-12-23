<?php

declare(strict_types=1);

namespace Fixture\TestsPhpLog;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

// Raised while PHPUnit loads the test file, before any test runs (see phpunit.php-log.xml).
trigger_error('fixture: notice while the test file is loaded', E_USER_NOTICE);
error_log('fixture: error_log() while the test file is loaded');

final class PhpLogTest extends TestCase
{
    public function testAdd(): void
    {
        trigger_error('fixture: notice in a test', E_USER_NOTICE);
        error_log('fixture: error_log() in a test');
        if (getenv('FIXTURE_PHP_LOG_FATAL') === '1') {
            ini_set('memory_limit', '32M');
            str_repeat('x', 64 * 1024 * 1024);
        }

        self::assertSame(5, (new Calc())->add(2, 3));
    }
}
