<?php

declare(strict_types=1);

namespace Fixture\TestsExtensionBuild;

use PHPUnit\Framework\TestCase;

/** Declared only by the extension's bootstrap, see phpunit.extension-build.xml. */
abstract class ProvidedTestCase extends TestCase
{
}
