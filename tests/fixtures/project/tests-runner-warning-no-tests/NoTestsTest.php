<?php

declare(strict_types=1);

namespace Fixture\TestsRunnerWarningNoTests;

use PHPUnit\Framework\TestCase;

/** A test class without a single test, which PHPUnit warns about when it builds the suite. */
final class NoTestsTest extends TestCase
{
    public function helper(): bool
    {
        return true;
    }
}
