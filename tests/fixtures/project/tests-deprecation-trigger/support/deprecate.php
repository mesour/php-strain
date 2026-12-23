<?php

declare(strict_types=1);

namespace Fixture\TestsDeprecationTrigger;

/** A deprecation helper outside <source>, like one of a third-party library. */
function deprecate(string $message): void
{
    trigger_error($message, E_USER_DEPRECATED);
}

/** Third-party code that is deprecated, announced through the helper. */
function deprecatedLibraryFunction(): void
{
    deprecate('deprecation through a trigger');
}
