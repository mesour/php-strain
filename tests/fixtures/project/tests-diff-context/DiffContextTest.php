<?php

declare(strict_types=1);

namespace Fixture\TestsDiffContext;

use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;

/**
 * Passes only when a failed comparison's diff shows one line of context around the change, as diffContext="1"
 * (PHPUnit 13) configures; with the default of 3 lines the diff also shows "b", and the test fails.
 */
final class DiffContextTest extends TestCase
{
    public function testDiffShowsOneLineOfContext(): void
    {
        try {
            self::assertEquals(['a', 'b', 'c', 'd', 'e', 'f', 'g'], ['a', 'b', 'c', 'X', 'e', 'f', 'g']);
        } catch (ExpectationFailedException $e) {
            $diff = (string) $e->getComparisonFailure()?->getDiff();
            self::assertStringContainsString("'c'", $diff);
            self::assertStringNotContainsString("'b'", $diff);

            return;
        }
        self::fail('the strings compared equal');
    }
}
