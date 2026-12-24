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
        $ends = ($_SERVER['argv'][1] ?? null) === (getenv('FIXTURE_PHP_OUTPUT_END_IN') ?: 'mutate');
        if ($ends && getenv('FIXTURE_PHP_OUTPUT_END_PARTIAL') !== false) {
            fwrite(STDERR, (string) getenv('FIXTURE_PHP_OUTPUT_END_PARTIAL'));
        }
        if ($ends && getenv('FIXTURE_PHP_OUTPUT_END') === 'fatal') {
            ini_set('memory_limit', '32M');
            str_repeat('x', 64 * 1024 * 1024);
        }
        if ($ends && getenv('FIXTURE_PHP_OUTPUT_END') === 'exit') {
            exit(3);
        }
        if ($ends && getenv('FIXTURE_PHP_OUTPUT_END') === 'kill') {
            posix_kill(getmypid(), SIGKILL);
        }
        if ($ends && getenv('FIXTURE_PHP_OUTPUT_END') === 'exhaust') {
            // Every descriptor in use from here on: the run cannot go on, and nothing more can be opened.
            $hard = posix_getrlimit()['hard openfiles'];
            posix_setrlimit(POSIX_RLIMIT_NOFILE, 64, $hard === 'unlimited' ? -1 : (int) $hard);
            $GLOBALS['fixtureDescriptors'] = [];
            while (($handle = @fopen('/dev/null', 'r')) !== false) {
                $GLOBALS['fixtureDescriptors'][] = $handle;
            }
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
