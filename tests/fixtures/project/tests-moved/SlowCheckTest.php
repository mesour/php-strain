<?php

declare(strict_types=1);

namespace Fixture\TestsMoved;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

/**
 * testSlowAdd runs first and passes only when testRegister has not run before it in its process.
 * Under a low threshold the warm-up leaves testSlowAdd out and runs testRegister, so testSlowAdd fails its own check
 * and is moved to the fallback run (phpunit.moved.xml).
 *
 * With FIXTURE_MOVED_DIR set, in the mutation phase's own processes (not in a fallback run): each mutant's child leaves
 * `m.<pid>` in that directory before the test fails, and its check (no mutant active) waits, at most 20 s, until
 * FIXTURE_MOVED_MUTANTS mutants left their marker and were reaped by the worker, so that they were all decided by this
 * test before its check failed.
 */
final class SlowCheckTest extends TestCase
{
    private static bool $registered = false;

    public function testSlowAdd(): void
    {
        self::waitForTheMutants();
        usleep(250_000);
        self::assertFalse(self::$registered, 'registered already in this process');
        // Weak on purpose: no mutant of add() can fail it.
        self::assertIsInt((new Calc())->add(2, 3));
    }

    public function testRegister(): void
    {
        self::$registered = true;

        self::assertSame(1, (new Calc())->head([1, 2]));
    }

    private static function waitForTheMutants(): void
    {
        $dir = (string) getenv('FIXTURE_MOVED_DIR');
        if ($dir === '' || getenv('STRAIN_FALLBACK_JOB') !== false || !in_array('mutate', $_SERVER['argv'] ?? [], true)) {
            return;
        }
        if (\Strain\Runtime\M::$id !== 0) {
            touch(sprintf('%s/m.%d', $dir, getmypid()));

            return;
        }
        $until = microtime(true) + 20.0;
        do {
            $gone = array_filter(
                glob($dir . '/m.*') ?: [],
                static fn (string $marker): bool => !posix_kill((int) substr((string) strrchr($marker, '.'), 1), 0),
            );
            usleep(10_000);
        } while (count($gone) < (int) getenv('FIXTURE_MOVED_MUTANTS') && microtime(true) < $until);
    }
}
