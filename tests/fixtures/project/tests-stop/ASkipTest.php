<?php

declare(strict_types=1);

namespace Fixture\TestsStop;

use PHPUnit\Framework\TestCase;

final class ASkipTest extends TestCase
{
    // Skipped only in the mutation run's process, so with stopOnSkipped its warm-up stops PHPUnit there.
    public function testSkippedOnlyWhenMutating(): void
    {
        if (in_array('mutate', $_SERVER['argv'] ?? [], true)) {
            self::markTestSkipped('mutation run');
        }

        self::assertTrue(true);
    }
}
