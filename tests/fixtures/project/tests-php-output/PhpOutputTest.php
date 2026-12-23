<?php

declare(strict_types=1);

namespace Fixture\TestsPhpOutput;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

/** See phpunit.php-output.xml. */
final class PhpOutputTest extends TestCase
{
    public static function printOnTheirOwn(string $where): void
    {
        if (getenv('FIXTURE_PHP_OUTPUT') !== '1') {
            return;
        }
        trigger_error("fixture: notice $where", E_USER_NOTICE);
        error_log("fixture: error_log() $where");
        fwrite(STDERR, "fixture: STDERR $where\n");
        system('echo "fixture: stderr of a subprocess ' . $where . '" >&2');
    }

    public function testAdd(): void
    {
        self::printOnTheirOwn('in a test');
        if (($_SERVER['argv'][1] ?? null) === 'mutate' && getenv('FIXTURE_PHP_OUTPUT_END') === 'fatal') {
            ini_set('memory_limit', '32M');
            str_repeat('x', 64 * 1024 * 1024);
        }
        if (($_SERVER['argv'][1] ?? null) === 'mutate' && getenv('FIXTURE_PHP_OUTPUT_END') === 'exit') {
            exit(3);
        }

        self::assertSame(5, (new Calc())->add(2, 3));
    }

    // Lacks the equal case, so a `>` to `>=` mutant escapes.
    public function testMax(): void
    {
        self::assertSame(3, (new Calc())->max(3, 1));
    }
}

PhpOutputTest::printOnTheirOwn('while the test file is loaded');
