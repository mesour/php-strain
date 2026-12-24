<?php

declare(strict_types=1);

namespace Fixture\TestsNullCheck;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

/**
 * Does nothing special unless FIXTURE_NULL_DIR is set. Then, in a child of the worker (its parent is not
 * FIXTURE_HARNESS_PID), a mutant leaves `m.<pid>` in that directory, holding how many runs with no mutant
 * active had started when its first test began, and each run with no mutant active leaves `null.<pid>` and acts by FIXTURE_NULL_MODE:
 * - wait / wait-fail / wait-hang: waits (at most 20 s, then fails) until FIXTURE_NULL_MUTANTS mutants left
 *   their marker and were reaped by the worker, writes `seen`, then passes, fails or sleeps until killed;
 * - lock: holds the lock file for 300 ms.
 * In the lock mode every child takes `lock` without blocking and leaves `overlap.<pid>` when it is held.
 */
final class NullCheckTest extends TestCase
{
    /** @var resource|null held until the child ends */
    private static $lock = null;

    public function testAdd(): void
    {
        self::inChild();

        self::assertSame(5, (new Calc())->add(2, 3));
    }

    public function testMaxAndBoth(): void
    {
        self::inChild();

        self::assertSame(4, (new Calc())->max(4, 3));
        self::assertTrue((new Calc())->both(true, true));
    }

    private static function inChild(): void
    {
        $dir = (string) getenv('FIXTURE_NULL_DIR');
        if ($dir === '' || posix_getppid() === (int) getenv('FIXTURE_HARNESS_PID')) {
            return;
        }
        $mode = (string) getenv('FIXTURE_NULL_MODE');
        if ($mode === 'lock' && self::$lock === null) {
            self::$lock = fopen($dir . '/lock', 'c');
            if (!flock(self::$lock, LOCK_EX | LOCK_NB)) {
                touch(sprintf('%s/overlap.%d', $dir, getmypid()));
            }
        }

        if (\Strain\Runtime\M::$id !== 0) {
            $marker = sprintf('%s/m.%d', $dir, getmypid());
            if (!file_exists($marker)) {
                file_put_contents($marker, (string) count(glob($dir . '/null.*') ?: []));
            }

            return;
        }

        touch(sprintf('%s/null.%d', $dir, getmypid()));
        if ($mode === 'lock') {
            usleep(300_000);

            return;
        }
        $expected = (int) getenv('FIXTURE_NULL_MUTANTS');
        $until = microtime(true) + 20.0;
        while (self::reapedMutants($dir) < $expected) {
            if (microtime(true) > $until) {
                throw new \RuntimeException('the mutants did not finish while the null mutant ran');
            }
            usleep(10_000);
        }
        // Written whole or not at all: a second check may be killed right here, when the first one's failure ends the run.
        $partial = sprintf('%s/seen.%d', $dir, getmypid());
        file_put_contents($partial, (string) $expected);
        rename($partial, $dir . '/seen');
        if ($mode === 'wait-fail') {
            throw new \RuntimeException('fails after the mutants finished');
        }
        if ($mode === 'wait-hang') {
            while (true) {
                usleep(100_000);
            }
        }
    }

    /** Mutants that left a marker and are gone: a child the worker has not reaped yet still exists. */
    private static function reapedMutants(string $dir): int
    {
        $gone = 0;
        foreach (glob($dir . '/m.*') ?: [] as $marker) {
            $pid = (int) substr((string) strrchr($marker, '.'), 1);
            if (!posix_kill($pid, 0)) {
                $gone++;
            }
        }

        return $gone;
    }
}
