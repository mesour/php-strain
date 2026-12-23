<?php

declare(strict_types=1);

namespace Fixture;

/** Decides whether a test configures an expectation on a test stub; for a count of 1 it does not. */
final class StubUse
{
    public static function configuresExpectation(int $count): bool
    {
        return $count > 1 && $count < 100;
    }
}
