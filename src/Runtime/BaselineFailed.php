<?php

declare(strict_types=1);

namespace Strain\Runtime;

/** The unmutated test suite is not green, so a mutation run would be meaningless. */
final class BaselineFailed extends \RuntimeException
{
    /** @param list<string> $failures test ids and classes that failed, or PHPUnit test runner warnings that fail every run; one human-readable line each */
    public function __construct(public readonly array $failures)
    {
        parent::__construct('Baseline tests failed: ' . implode('; ', $failures));
    }
}
