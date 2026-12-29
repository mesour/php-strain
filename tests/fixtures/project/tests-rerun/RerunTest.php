<?php

declare(strict_types=1);

namespace Fixture\TestsRerun;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

/**
 * Does nothing special unless FIXTURE_RERUN_DIR is set. Then, in a child of the worker (its parent is not
 * FIXTURE_HARNESS_PID), each run of a mutant appends its pid as a line to `runs.<mutant id>` when its first
 * test begins; a run that finds the file already there is a re-run and leaves `rerun.<pid>`. A re-run looks for
 * other children of the worker for 300 ms and leaves `overlap.<pid>` when it sees one; any other child leaves
 * `overlap.<pid>` when it starts while a re-run is alive.
 *
 * The mutants listed in FIXTURE_RERUN_IDS act by FIXTURE_RERUN_MODE:
 * - once: loop until killed on their first run, run normally on a re-run;
 * - always: loop until killed on every run;
 * - busy: as always, but the loop keeps the processor busy (the others sleep in theirs);
 * - partly-busy: as always, but the first 1.3 s of CPU time keep the processor busy;
 * - fail-rerun: loop on their first run; a re-run reports a failure of the tool itself over the verdict socket;
 * - check-fail: loop on their first run. Each run with no mutant active waits (at most 20 s, then passes) until
 *   FIXTURE_RERUN_MUTANTS mutants have counted a run and been reaped by the worker, then fails.
 * - check-fail-shared: as check-fail, but a run with no mutant active fails only in the worker's own children, not in a
 *   fallback run (STRAIN_FALLBACK_JOB set), where it passes.
 */
final class RerunTest extends TestCase
{
    private static bool $counted = false;

    public function testAdd(): void
    {
        self::inChild();

        self::assertSame(5, (new Calc())->add(2, 3));
    }

    public function testMax(): void
    {
        self::inChild();

        self::assertSame(4, (new Calc())->max(4, 3));
    }

    public function testBoth(): void
    {
        self::inChild();

        self::assertTrue((new Calc())->both(true, true));
    }

    private static function inChild(): void
    {
        $dir = (string) getenv('FIXTURE_RERUN_DIR');
        if ($dir === '' || posix_getppid() === (int) getenv('FIXTURE_HARNESS_PID')) {
            return;
        }
        $mode = (string) getenv('FIXTURE_RERUN_MODE');
        $id = \Strain\Runtime\M::$id;
        if ($id === 0) {
            self::check($dir, $mode);

            return;
        }
        if (self::$counted) {
            return;
        }
        self::$counted = true;

        $runs = sprintf('%s/runs.%d', $dir, $id);
        $rerun = file_exists($runs);
        file_put_contents($runs, getmypid() . "\n", FILE_APPEND | LOCK_EX);
        if ($rerun) {
            touch(sprintf('%s/rerun.%d', $dir, getmypid()));
            self::watchSiblings($dir);
        } else {
            self::watchReruns($dir);
        }

        if (!in_array($id, array_map('intval', explode(',', (string) getenv('FIXTURE_RERUN_IDS'))), true)) {
            return;
        }
        if ($rerun && $mode === 'fail-rerun') {
            // What the runner's child writes when the tool itself fails, then it ends as the runner's child does.
            foreach (get_resources('stream') as $stream) {
                if (stream_get_meta_data($stream)['stream_type'] === 'generic_socket') {
                    fwrite($stream, 'xthe tool failed in a re-run');
                }
            }
            posix_kill(getmypid(), SIGKILL);
        }
        if ($mode === 'partly-busy') {
            $cpu = static fn (): float => array_sum(array_map(static fn (string $of): float => getrusage()["ru_$of.tv_sec"] + getrusage()["ru_$of.tv_usec"] / 1e6, ['utime', 'stime']));
            while ($cpu() < 1.3) {
            }
        }
        if (!$rerun || in_array($mode, ['always', 'busy', 'partly-busy'], true)) {
            while (true) {
                if ($mode !== 'busy') {
                    usleep(10_000);
                }
            }
        }
    }

    private static function check(string $dir, string $mode): void
    {
        self::watchReruns($dir);
        if ($mode !== 'check-fail' && ($mode !== 'check-fail-shared' || getenv('STRAIN_FALLBACK_JOB') !== false)) {
            return;
        }
        $expected = (int) getenv('FIXTURE_RERUN_MUTANTS');
        $until = microtime(true) + 20.0;
        while (self::reapedMutants($dir) < $expected) {
            if (microtime(true) > $until) {
                return;
            }
            usleep(10_000);
        }

        throw new \RuntimeException('fails after the mutants finished');
    }

    /** Leaves `overlap.<pid>` when another child of the worker exists at any time in the next 300 ms. */
    private static function watchSiblings(string $dir): void
    {
        $until = microtime(true) + 0.3;
        do {
            foreach (glob('/proc/[0-9]*/stat') ?: [] as $file) {
                $stat = @file_get_contents($file);
                $pid = (int) basename(dirname($file));
                // The command name in parentheses may contain spaces, so parse after its closing one.
                if ($stat !== false && $pid !== getmypid() && preg_match('/\) \S (\d+)/', $stat, $m) === 1 && (int) $m[1] === posix_getppid()) {
                    touch(sprintf('%s/overlap.%d', $dir, getmypid()));
                }
            }
            usleep(10_000);
        } while (microtime(true) < $until);
    }

    /** Leaves `overlap.<pid>` when a re-run is alive now. */
    private static function watchReruns(string $dir): void
    {
        foreach (glob($dir . '/rerun.*') ?: [] as $marker) {
            if (posix_kill((int) substr((string) strrchr($marker, '.'), 1), 0)) {
                touch(sprintf('%s/overlap.%d', $dir, getmypid()));
            }
        }
    }

    /** Mutants whose runs are all gone: a child the worker has not reaped yet still exists. */
    private static function reapedMutants(string $dir): int
    {
        $gone = 0;
        foreach (glob($dir . '/runs.*') ?: [] as $runs) {
            $pids = array_map('intval', file($runs, FILE_IGNORE_NEW_LINES) ?: []);
            if ($pids !== [] && array_filter($pids, static fn (int $pid): bool => posix_kill($pid, 0)) === []) {
                $gone++;
            }
        }

        return $gone;
    }
}
