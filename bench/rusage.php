<?php

declare(strict_types=1);

// Usage: php bench/rusage.php <out.json> <command...>
//
// Runs the command with this process's standard streams and writes to <out.json> its wall time, its exit code and
// getrusage(RUSAGE_CHILDREN) after it ended: the user and system CPU seconds of every descendant that was waited for
// (by this process, or by its own parent further down the tree), and ru_maxrss, the largest RSS of any single one of
// them (KiB), not the sum of the tree. Exits with the command's exit code. A measurement aid (the bench image has no
// /usr/bin/time); see bench/README.md.

if ($argc < 3) {
    fwrite(STDERR, "Usage: php bench/rusage.php <out.json> <command...>\n");
    exit(2);
}
$outFile = $argv[1];
$command = array_slice($argv, 2);
$start = hrtime(true);
$process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
if (!is_resource($process)) {
    fwrite(STDERR, "Cannot start the command.\n");
    exit(2);
}
$code = proc_close($process);
$wall = (hrtime(true) - $start) / 1e9;
$usage = getrusage(1);
file_put_contents($outFile, json_encode([
    'wall_s' => round($wall, 3),
    'exit' => $code,
    'children_user_s' => $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6,
    'children_system_s' => $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6,
    'children_maxrss_kib' => $usage['ru_maxrss'],
], JSON_THROW_ON_ERROR) . "\n");
exit($code);
