<?php

declare(strict_types=1);

// A project error handler as frameworks install one: it turns the warnings it is meant for (those that hold
// "strain-marker") into exceptions and leaves every other error to PHP (returns false).
require __DIR__ . '/bootstrap.php';

set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
    if (str_contains($message, 'strain-marker')) {
        throw new ErrorException($message, 0, $level, $file, $line);
    }

    return false;
});

// With FIXTURE_PHP_OUTPUT_SHUTDOWN (phpunit.php-output.xml), a shutdown function of the project's, registered before
// PHPUnit registers any: it appends "ran" to that file and, in the worker that FIXTURE_PHP_OUTPUT_END_IN names (default:
// mutate), the one the test ends, with FIXTURE_PHP_OUTPUT_SHUTDOWN_FALLBACK_MUTANTS writes that text over the worker's
// <cacheDir>/fallback-mutants.json (its fourth argument is the cache directory) and with
// FIXTURE_PHP_OUTPUT_SHUTDOWN_EXIT calls exit() with that code, or with `fatal` ends the process with a fatal error
// (memory exhausted) after PHP printed a line of its own on stdout.
if (getenv('FIXTURE_PHP_OUTPUT_SHUTDOWN') !== false) {
    $pid = getmypid();
    register_shutdown_function(static function () use ($pid): void {
        if (getmypid() !== $pid) {
            return;
        }
        file_put_contents((string) getenv('FIXTURE_PHP_OUTPUT_SHUTDOWN'), "ran\n", FILE_APPEND);
        if (($_SERVER['argv'][1] ?? null) !== (getenv('FIXTURE_PHP_OUTPUT_END_IN') ?: 'mutate')) {
            return;
        }
        if (getenv('FIXTURE_PHP_OUTPUT_SHUTDOWN_FALLBACK_MUTANTS') !== false) {
            file_put_contents($_SERVER['argv'][4] . '/fallback-mutants.json', (string) getenv('FIXTURE_PHP_OUTPUT_SHUTDOWN_FALLBACK_MUTANTS'));
        }
        if (getenv('FIXTURE_PHP_OUTPUT_SHUTDOWN_EXIT') === 'fatal') {
            echo "fixture: the last line before the fatal error\n";
            ini_set('memory_limit', '32M');
            str_repeat('x', 64 * 1024 * 1024);
        }
        if (getenv('FIXTURE_PHP_OUTPUT_SHUTDOWN_EXIT') !== false) {
            exit((int) getenv('FIXTURE_PHP_OUTPUT_SHUTDOWN_EXIT'));
        }
    });
    unset($pid);
}
