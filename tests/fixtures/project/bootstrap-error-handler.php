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
// PHPUnit registers any: it appends "ran" to that file and, with FIXTURE_PHP_OUTPUT_SHUTDOWN_EXIT, calls exit() with it
// in the worker that FIXTURE_PHP_OUTPUT_END_IN names (default: mutate), the one the test ends.
if (getenv('FIXTURE_PHP_OUTPUT_SHUTDOWN') !== false) {
    $pid = getmypid();
    register_shutdown_function(static function () use ($pid): void {
        if (getmypid() !== $pid) {
            return;
        }
        file_put_contents((string) getenv('FIXTURE_PHP_OUTPUT_SHUTDOWN'), "ran\n", FILE_APPEND);
        if (getenv('FIXTURE_PHP_OUTPUT_SHUTDOWN_EXIT') !== false
            && ($_SERVER['argv'][1] ?? null) === (getenv('FIXTURE_PHP_OUTPUT_END_IN') ?: 'mutate')) {
            exit((int) getenv('FIXTURE_PHP_OUTPUT_SHUTDOWN_EXIT'));
        }
    });
    unset($pid);
}
