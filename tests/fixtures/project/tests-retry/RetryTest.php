<?php

declare(strict_types=1);

namespace Fixture\TestsRetry;

use PHPUnit\Framework\Attributes\Retry;
use PHPUnit\Framework\TestCase;

/**
 * #[Retry] is new in PHPUnit 13: the test fails on its first attempt and passes on the second. Older majors ignore
 * the unknown attribute, run the test once and it fails.
 */
final class RetryTest extends TestCase
{
    private static int $attempts = 0;

    #[Retry(3)]
    public function testPassesOnTheSecondAttempt(): void
    {
        self::assertGreaterThan(1, ++self::$attempts);
    }
}
