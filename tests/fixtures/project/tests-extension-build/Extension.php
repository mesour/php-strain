<?php

declare(strict_types=1);

namespace Fixture\TestsExtensionBuild;

use PHPUnit\Runner\Extension\Extension as PhpunitExtension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

require dirname(__DIR__) . '/bootstrap.php';

/** See phpunit.extension-build.xml. */
final class Extension implements PhpunitExtension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        require __DIR__ . '/ProvidedTestCase.inc';
    }
}
