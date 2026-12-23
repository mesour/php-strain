<?php

declare(strict_types=1);

namespace Fixture\TestsDeprecationKinds;

/** Third-party code (outside <source>) that is deprecated. */
function deprecatedLibraryFunction(string $message): void
{
    trigger_error($message, E_USER_DEPRECATED);
}

/** Third-party code that calls deprecated third-party code. */
function libraryFunctionUsingADeprecatedOne(): void
{
    deprecatedLibraryFunction('deprecated library function called by the library');
}
