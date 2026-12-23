<?php

declare(strict_types=1);

namespace Fixture;

/** Code whose mutants raise warnings and change nothing else a test sees. */
final class WarningSource
{
    /** Raises a warning the project's error handler turns into an exception (bootstrap-error-handler.php). */
    public static function check(int $count): void
    {
        if ($count > 1) {
            trigger_error('strain-marker: count above one', E_USER_WARNING);
        }
    }

    /** Index 1 (the IncrementInteger mutant) is not set for one value: PHP's "Undefined array key" warning. */
    public static function first(array $values): void
    {
        $values[0];
    }
}
