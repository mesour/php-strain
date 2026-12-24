<?php

declare(strict_types=1);

// Used by tests-fallback/mutate/Hooks.php (every fallback test) and tests-warm/WarmTest.php (the test the mutation
// phase moves to the fallback run), when FIXTURE_FALLBACK_FDS names a directory.

/**
 * Writes `fds.<pid>` into FIXTURE_FALLBACK_FDS, as JSON: `mode`, the mode of the strain-worker this process descends
 * from; `report`, what that worker's descriptor 9 is (bin/strain's report descriptor in mutate); `inWorker`, the
 * worker's descriptors that are the same; `leaked`, the descriptors ("pid:fd") of the processes between the worker and
 * this one (PHPUnit's own process of a fallback run, its child for an isolated test) that are the same; `chain`, how
 * many processes that is (0: this process is the worker or a child forked from it). Needs /proc.
 */
function fixture_fallback_descriptors(): void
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
        'chain' => count($chain),
    ], JSON_THROW_ON_ERROR));
}
