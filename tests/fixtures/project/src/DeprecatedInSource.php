<?php

declare(strict_types=1);

namespace Fixture;

/** First-party code that is deprecated. */
final class DeprecatedInSource
{
    public static function call(): void
    {
        trigger_error('deprecated in the source', E_USER_DEPRECATED);
    }
}
