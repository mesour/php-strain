<?php

declare(strict_types=1);

namespace Fixture\TestsDeprecationTrigger;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/deprecate.php';

/**
 * The test calls deprecatedLibraryFunction(), which announces its deprecation through deprecate(); both are
 * outside <source>. Without a deprecation trigger PHPUnit sees deprecate() called by third-party code: an
 * indirect deprecation. With deprecate() configured as a trigger PHPUnit 11 and 12 skip its frame and see
 * third-party code called by the test: a direct deprecation, which phpunit.deprecation-trigger.xml ignores.
 *
 * (PHPUnit 11 and 12 skip the trigger frame differently: had the test called deprecate() itself, 11 would
 * see an indirect deprecation and 12 one of the test's own, so the outcome would depend on the major.)
 */
final class DeprecationTriggerTest extends TestCase
{
    public function testDeprecationThroughATrigger(): void
    {
        deprecatedLibraryFunction();

        self::assertTrue(true);
    }
}
