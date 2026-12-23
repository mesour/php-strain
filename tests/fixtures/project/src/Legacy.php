<?php

declare(strict_types=1);

namespace Fixture;

/** Deprecated code: every call triggers a deprecation, which its tests ignore or have in a baseline. */
final class Legacy
{
    public static function capped(int $n): int
    {
        trigger_error('Legacy::capped() is deprecated', E_USER_DEPRECATED);

        if ($n > 100) {
            return 100;
        }

        return $n + $n;
    }
}
