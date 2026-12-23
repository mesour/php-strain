<?php

declare(strict_types=1);

namespace Fixture\TestsDeprecationTrigger;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/deprecate.php';

/**
 * The deprecation comes from deprecate(), outside <source>, called by this test: a direct deprecation.
 * With deprecate() configured as a deprecation trigger PHPUnit skips its frame and sees an indirect one,
 * which the configuration ignores, so the test passes.
 */
final class DeprecationTriggerTest extends TestCase
{
    public function testDeprecationThroughATrigger(): void
    {
        deprecate('deprecation through a trigger');

        self::assertTrue(true);
    }
}
