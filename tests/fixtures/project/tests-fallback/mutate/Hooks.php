<?php

declare(strict_types=1);

namespace Fixture\TestsFallbackMutate;

/**
 * What the tests of tests-fallback/mutate/ do besides their assertions, only with a mutant active (\Strain\Runtime\M::$id
 * not 0: a child of the mutation run or a fallback run of one), and only when FIXTURE_FALLBACK_DIR names a directory:
 *
 * - every shared test appends a line (its PID) to `shared.<mutant>`, every fallback test one to
 *   `fallback.<mutant>.<Class>::<method>` (the class without its namespace);
 * - FIXTURE_FALLBACK_KILL set: SharedTest::testAdd ends its process with SIGKILL;
 * - the test FIXTURE_FALLBACK_TEST (<Class>::<method>), for the mutants FIXTURE_FALLBACK_IDS (comma-separated), acts by
 *   FIXTURE_FALLBACK_MODE: `once` sleeps 120 s on its first run for the mutant and runs normally on the next (a shared
 *   test too); `hang`
 *   starts a background process (sleep 120), writes `session.<pid>` ({"pid", "sid", "background"}) and sleeps 120 s;
 *   `signal` sends the signal FIXTURE_FALLBACK_SIGNAL (a number) to the leader of its session, PHPUnit's own process of
 *   the fallback run, and sleeps 120 s;
 *   `sleep` sleeps 120 s.
 *
 * Every fallback test, with any mutant or none, when FIXTURE_FALLBACK_FDS names a directory, writes `fds.<pid>` there
 * (see descriptors()).
 */
final class Hooks
{
    /** @param string $method __METHOD__ of the test */
    public static function shared(string $method): void
    {
        $dir = self::dir();
        if ($dir === null) {
            return;
        }
        $method = self::short($method);
        file_put_contents(sprintf('%s/shared.%d', $dir, \Strain\Runtime\M::$id), getmypid() . "\n", FILE_APPEND | LOCK_EX);
        if ($method === 'SharedTest::testAdd' && getenv('FIXTURE_FALLBACK_KILL') !== false) {
            posix_kill(getmypid(), SIGKILL);
        }
        $once = sprintf('%s/once.%d.%s', $dir, \Strain\Runtime\M::$id, $method);
        if (getenv('FIXTURE_FALLBACK_MODE') === 'once' && $method === getenv('FIXTURE_FALLBACK_TEST')
            && in_array(\Strain\Runtime\M::$id, array_map('intval', explode(',', (string) getenv('FIXTURE_FALLBACK_IDS'))), true)
            && !file_exists($once)) {
            touch($once);
            sleep(120);
        }
    }

    /** @param string $method __METHOD__ of the test */
    public static function fallback(string $method): void
    {
        self::descriptors();
        $dir = self::dir();
        if ($dir === null) {
            return;
        }
        $method = self::short($method);
        $id = \Strain\Runtime\M::$id;
        $runs = sprintf('%s/fallback.%d.%s', $dir, $id, $method);
        $first = !file_exists($runs);
        file_put_contents($runs, getmypid() . "\n", FILE_APPEND | LOCK_EX);
        if ($method !== getenv('FIXTURE_FALLBACK_TEST')
            || !in_array($id, array_map('intval', explode(',', (string) getenv('FIXTURE_FALLBACK_IDS'))), true)) {
            return;
        }
        $mode = getenv('FIXTURE_FALLBACK_MODE');
        if ($mode === 'once' && $first) {
            sleep(120);
        } elseif ($mode === 'hang') {
            $background = [];
            exec('sleep 120 > /dev/null 2>&1 & echo $!', $background);
            file_put_contents(
                sprintf('%s/session.%d', $dir, getmypid()),
                json_encode(['pid' => getmypid(), 'sid' => posix_getsid(0), 'background' => (int) ($background[0] ?? 0)]),
            );
            sleep(120);
        } elseif ($mode === 'signal') {
            posix_kill(posix_getsid(0), (int) getenv('FIXTURE_FALLBACK_SIGNAL'));
            sleep(120);
        } elseif ($mode === 'sleep') {
            sleep(120);
        }
    }

    /**
     * Writes `fds.<pid>` into FIXTURE_FALLBACK_FDS, as JSON: `mode`, the mode of the strain-worker this process descends
     * from; `report`, what that worker's descriptor 9 is (bin/strain's report descriptor in mutate); `inWorker`, the
     * worker's descriptors that are the same; `leaked`, the descriptors ("pid:fd") of the processes between the worker and
     * this one (PHPUnit's own process of the fallback run, its child for an isolated test) that are the same. Needs /proc.
     */
    private static function descriptors(): void
    {
        $dir = (string) getenv('FIXTURE_FALLBACK_FDS');
        if ($dir === '' || !is_dir('/proc/self')) {
            return;
        }
        $chain = [];
        $worker = null;
        for ($pid = getmypid(); $pid > 1 && $worker === null;) {
            $cmdline = explode("\0", (string) @file_get_contents("/proc/$pid/cmdline"));
            $at = array_search(true, array_map(static fn (string $arg): bool => str_ends_with($arg, '/strain-worker'), $cmdline), true);
            if ($at !== false) {
                $worker = ['pid' => $pid, 'mode' => $cmdline[$at + 1] ?? null];
                break;
            }
            $chain[] = $pid;
            $pid = preg_match('/\) \S (\d+)/', (string) @file_get_contents("/proc/$pid/stat"), $m) === 1 ? (int) $m[1] : 0;
        }
        $report = $worker === null ? false : @readlink("/proc/{$worker['pid']}/fd/9");
        $same = static function (int $pid) use ($report): array {
            $fds = [];
            foreach (glob("/proc/$pid/fd/*") ?: [] as $fd) {
                if ($report !== false && @readlink($fd) === $report) {
                    $fds[] = basename($fd);
                }
            }
            sort($fds, SORT_NUMERIC);

            return $fds;
        };
        $leaked = [];
        foreach ($chain as $pid) {
            foreach ($same($pid) as $fd) {
                $leaked[] = "$pid:$fd";
            }
        }
        file_put_contents(sprintf('%s/fds.%d', $dir, getmypid()), json_encode([
            'mode' => $worker['mode'] ?? null,
            'report' => $report,
            'inWorker' => $worker === null ? [] : $same($worker['pid']),
            'leaked' => $leaked,
        ], JSON_THROW_ON_ERROR));
    }

    private static function short(string $method): string
    {
        return substr($method, strrpos($method, '\\') + 1);
    }

    private static function dir(): ?string
    {
        $dir = (string) getenv('FIXTURE_FALLBACK_DIR');

        return $dir === '' || \Strain\Runtime\M::$id === 0 ? null : $dir;
    }
}
