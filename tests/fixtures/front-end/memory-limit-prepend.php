<?php

declare(strict_types=1);

// A prepend file for every PHP process of a run (RunCommandTest): with STRAIN_TEST_MEMORY_LIMIT, bin/strain and its
// workers (not their children, nor the compile step or other processes) append "<script> <memory_limit>" to that file
// as they end.

if (getenv('STRAIN_TEST_MEMORY_LIMIT') !== false && in_array(basename($_SERVER['argv'][0] ?? ''), ['strain', 'strain-worker'], true)) {
    $strainTestPid = getmypid();
    register_shutdown_function(static function () use ($strainTestPid): void {
        if (getmypid() === $strainTestPid) {
            file_put_contents((string) getenv('STRAIN_TEST_MEMORY_LIMIT'), basename($_SERVER['argv'][0]) . ' ' . ini_get('memory_limit') . "\n", FILE_APPEND);
        }
    });
    unset($strainTestPid);
}
