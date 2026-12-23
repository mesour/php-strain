<?php

declare(strict_types=1);

namespace Fixture\TestsExtensionBuild;

use Fixture\Calc;

/** See phpunit.extension-build.xml. */
final class NeedsExtensionTest extends ProvidedTestCase
{
    public function testAdd(): void
    {
        self::assertSame(5, (new Calc())->add(2, 3));
    }
}
