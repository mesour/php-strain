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
