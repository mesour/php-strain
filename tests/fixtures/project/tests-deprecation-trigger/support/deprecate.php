<?php

declare(strict_types=1);

namespace Fixture\TestsDeprecationTrigger;

/** A deprecation helper outside <source>, like one of a third-party library. */
function deprecate(string $message): void
{
    trigger_error($message, E_USER_DEPRECATED);
}
